<?php

namespace Platform\Mcp\Tools;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Validation\ValidationException;
use Platform\Identity\Models\User;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Llama a un endpoint de la API como lo haría el frontend (mismo controlador, validación y filtrado por
 * propietario), sin pasar por HTTP. Lo usan las herramientas MCP que publican el contrato del Worker antiguo
 * y traducen sus argumentos a varias llamadas de la API.
 */
class InternalApi
{
    public function __construct(private User $user) {}

    public function user(): User
    {
        return $this->user;
    }

    /**
     * @param  array<string, mixed>  $data  Consulta (GET) o cuerpo JSON.
     * @return array<string, mixed> El JSON de la respuesta ([] si no tiene cuerpo).
     *
     * @throws ToolFailure con el mensaje de la API si responde con error.
     */
    public function call(string $method, string $path, array $data = []): array
    {
        // La ruta se arma con valores que vienen del cliente MCP (ids, códigos): cada tramo tiene que ser
        // un identificador simple. Así nadie puede colar «?», «#», «..» o tramos extra para que la
        // llamada acabe en otra ruta (p. ej. una de escritura desde una herramienta de solo lectura).
        $trimmed = ltrim($path, '/');
        foreach (explode('/', $trimmed) as $segment) {
            if (preg_match('/^[A-Za-z0-9_-][A-Za-z0-9_.:-]*$/D', $segment) !== 1 || str_contains($segment, '..')) {
                throw new ToolFailure('Identificador no válido.');
            }
        }
        $uri = '/api/v1/'.$trimmed;
        $request = $method === 'GET'
            ? HttpRequest::create($uri, 'GET', $data, server: ['HTTP_ACCEPT' => 'application/json'])
            : HttpRequest::create($uri, $method, server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'],
                content: json_encode((object) $data, JSON_THROW_ON_ERROR));
        $request->setUserResolver(fn () => $this->user);
        try {
            $route = app('router')->getRoutes()->match($request);
        } catch (NotFoundHttpException) {
            throw new ToolFailure('Operación no disponible.');
        }
        $route->bind($request);
        $request->setRouteResolver(fn () => $route);
        $action = $route->getAction('uses');
        [$controller, $function] = is_string($action) && str_contains($action, '@') ? explode('@', $action, 2) : [$action, '__invoke'];
        try {
            $response = app()->call([app($controller), $function], ['request' => $request, ...$route->parameters()]);
        } catch (ValidationException $exception) {
            throw new ToolFailure(self::errorText($exception->getMessage(), $exception->errors()));
        } catch (HttpExceptionInterface $exception) {
            throw new ToolFailure($exception->getMessage() !== '' ? $exception->getMessage() : 'La operación no está permitida.');
        }
        if (! $response instanceof SymfonyResponse) {
            throw new ToolFailure('Respuesta inesperada del servidor.');
        }
        $body = $response instanceof JsonResponse ? $response->getData(true) : null;
        if ($response->getStatusCode() >= 400) {
            $message = is_array($body) && is_string($body['message'] ?? null) ? $body['message'] : 'La operación ha fallado ('.$response->getStatusCode().').';

            throw new ToolFailure(self::errorText($message, is_array($body) && is_array($body['errors'] ?? null) ? $body['errors'] : []));
        }

        return is_array($body) ? $body : [];
    }

    /**
     * Todas las páginas de un listado paginado (acotado).
     *
     * @param  array<string, mixed>  $query
     * @return list<array<string, mixed>>
     */
    public function all(string $path, array $query = [], int $maxPages = 20): array
    {
        $items = [];
        for ($page = 1; $page <= $maxPages; $page++) {
            $result = $this->call('GET', $path, [...$query, 'page' => $page]);
            array_push($items, ...($result['data'] ?? []));
            $meta = $result['meta'] ?? null;
            if (! is_array($meta) || ! isset($meta['current_page'], $meta['last_page']) || $meta['current_page'] >= $meta['last_page']) {
                break;
            }
        }

        return $items;
    }

    /** @param  array<array-key, mixed>  $errors */
    public static function errorText(string $message, array $errors): string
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
