<?php

namespace Platform\Mcp\Tools;

use Closure;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Platform\Identity\Models\User;
use Platform\Mcp\McpScopes;
use Platform\Realtime\Actions\NotifyChange;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Herramienta MCP que reutiliza un endpoint de la API: mismo controlador, misma validación,
 * mismo filtrado por propietario y mismas respuestas. Así el servidor MCP no duplica reglas
 * de negocio y no puede divergir de la API que usa el frontend.
 *
 * Los parámetros de ruta (identificadores y fechas) se validan aquí con el mismo formato que
 * imponen las rutas (`whereUuid`, fechas AAAA-MM-DD) y se pasan al controlador por nombre.
 */
class ApiTool extends Tool
{
    /**
     * @param  array{0: class-string, 1: string}  $action  Controlador y método.
     * @param  array<string, callable(JsonSchema): Type>  $properties  Argumentos y su esquema.
     * @param  array<string, 'uuid'|'date'|'string'>  $routeParameters  Argumentos que van en la ruta.
     * @param  array<string, mixed>  $fixed  Argumentos fijos que la herramienta añade siempre (por ejemplo kind = transfer).
     * @param  bool|null  $readOnly  Fuerza si es de lectura; por defecto lo es solo con GET (un POST que solo calcula es de lectura).
     * @param  (Closure(array<string, mixed>): array<string, mixed>)|null  $prepare  Adapta los argumentos antes de llamar al endpoint
     *                                                                               (por ejemplo, listas que la API espera como objetos JSON).
     */
    public function __construct(
        string $name,
        string $description,
        private string $application,
        private array $action,
        private string $method = 'GET',
        private array $properties = [],
        private array $routeParameters = [],
        private bool $destructive = false,
        private array $fixed = [],
        private ?bool $readOnly = null,
        private ?Closure $prepare = null,
    ) {
        $this->name = $name;
        $this->title = Str::headline($name);
        $this->description = $description;
    }

    public function writes(): bool
    {
        return ! ($this->readOnly ?? $this->method === 'GET');
    }

    /** Las herramientas de escritura solo se ofrecen a tokens con permiso de escritura. */
    public function shouldRegister(Request $request): bool
    {
        $user = $request->user();

        return ! $this->writes() || ($user instanceof User && $user->tokenCan(McpScopes::write($this->application)));
    }

    /** @return array<string, mixed> */
    public function annotations(): array
    {
        return ['readOnlyHint' => ! $this->writes(), 'destructiveHint' => $this->destructive,
            'idempotentHint' => ! $this->writes() || in_array($this->method, ['GET', 'PUT', 'DELETE'], true), 'openWorldHint' => false];
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return array_map(fn (callable $property): Type => $property($schema), $this->properties);
    }

    public function handle(Request $request): Response
    {
        $user = $request->user();
        if (! $user instanceof User) {
            return Response::error('Se requiere un token válido.');
        }
        if ($this->writes() && ! $user->tokenCan(McpScopes::write($this->application))) {
            return Response::error('El token no tiene permiso de escritura en '.$this->application.'.');
        }
        $arguments = [...$request->all(), ...$this->fixed];
        if ($this->prepare !== null) {
            $arguments = ($this->prepare)($arguments);
        }
        $parameters = [];
        foreach ($this->routeParameters as $parameter => $format) {
            $value = $arguments[$parameter] ?? null;
            unset($arguments[$parameter]);
            $valid = is_string($value) && match ($format) {
                'uuid' => Str::isUuid($value),
                'date' => preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) === 1,
                default => $value !== '' && strlen($value) <= 200,
            };
            if (! $valid) {
                return Response::error('El argumento '.$parameter.' es obligatorio y debe ser '.match ($format) {
                    'uuid' => 'un UUID', 'date' => 'una fecha AAAA-MM-DD', default => 'un texto'
                }.'.');
            }
            $parameters[$parameter] = strtolower($value);
        }
        $http = $this->method === 'GET'
            ? HttpRequest::create('/mcp/'.$this->application, 'GET', $arguments, server: ['HTTP_ACCEPT' => 'application/json'])
            : HttpRequest::create('/mcp/'.$this->application, $this->method, server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
                content: json_encode((object) $arguments, JSON_THROW_ON_ERROR));
        $http->setUserResolver(fn () => $user);

        try {
            $response = app()->call([app($this->action[0]), $this->action[1]], ['request' => $http, ...$parameters]);
        } catch (ValidationException $exception) {
            return Response::error($this->errorText($exception->getMessage(), $exception->errors()));
        } catch (HttpExceptionInterface $exception) {
            return Response::error($exception->getMessage() !== '' ? $exception->getMessage() : 'La operación no está permitida.');
        }
        // Zenith avisa de sus cambios con un middleware de sus rutas, que aquí no se ejecuta. Como hacía Firestore,
        // la aplicación abierta se refresca en cuanto una herramienta escribe. Flowt ya avisa desde sus acciones.
        if ($this->application === 'zenith' && $this->writes() && $response instanceof SymfonyResponse && $response->isSuccessful()) {
            app(NotifyChange::class)->execute($user->id, 'zenith', '*', 'updated');
        }

        return $this->toResponse($response);
    }

    private function toResponse(mixed $response): Response
    {
        if (! $response instanceof SymfonyResponse) {
            return Response::error('Respuesta inesperada del endpoint.');
        }
        $data = $response instanceof JsonResponse ? $response->getData(true) : null;
        if ($response->getStatusCode() >= 400) {
            $message = is_array($data) && is_string($data['message'] ?? null) ? $data['message'] : 'La operación ha fallado ('.$response->getStatusCode().').';

            return Response::error($this->errorText($message, is_array($data) && is_array($data['errors'] ?? null) ? $data['errors'] : []));
        }
        if ($response->getStatusCode() === 204 || $data === null) {
            return Response::text('Hecho.');
        }

        return Response::json($data);
    }

    /** @param  array<array-key, mixed>  $errors */
    private function errorText(string $message, array $errors): string
    {
        $details = [];
        foreach ($errors as $field => $messages) {
            foreach ((array) $messages as $text) {
                if (is_string($text)) {
                    $details[] = $field.': '.$text;
                }
            }
        }

        return $details === [] ? $message : $message."\n".implode("\n", array_unique($details));
    }
}
