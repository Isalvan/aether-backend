<?php

namespace Platform\Mcp\Tools;

use Closure;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use Platform\Identity\Models\User;
use Platform\Mcp\McpScopes;
use Platform\Realtime\Actions\NotifyChange;

/**
 * Herramienta MCP con un contrato publicado tal cual (nombre, descripción, inputSchema y anotaciones), como
 * los del Worker antiguo de Flowt, y un manejador que lo traduce a llamadas de la API.
 */
class ContractTool extends Tool
{
    /**
     * @param  array<string, mixed>  $inputSchema
     * @param  array<string, bool>  $annotations
     * @param  Closure(array<string, mixed>, InternalApi): mixed  $handler
     */
    public function __construct(
        string $name,
        string $description,
        private array $inputSchema,
        private array $annotations,
        private string $application,
        private bool $writes,
        private Closure $handler,
    ) {
        $this->name = $name;
        $this->title = Str::headline($name);
        $this->description = $description;
    }

    public function writes(): bool
    {
        return $this->writes;
    }

    /** @return array<string, mixed> */
    public function inputSchema(): array
    {
        return $this->inputSchema;
    }

    public function shouldRegister(Request $request): bool
    {
        $user = $request->user();

        return ! $this->writes || ($user instanceof User && $user->tokenCan(McpScopes::write($this->application)));
    }

    /** @return array<string, mixed> */
    public function annotations(): array
    {
        return $this->annotations;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $schema = $this->inputSchema;
        $schema['properties'] = (object) ($schema['properties'] ?? []);

        return [
            'name' => $this->name(), 'title' => $this->title(), 'description' => $this->description(),
            'inputSchema' => $schema, 'annotations' => ['title' => $this->title(), ...$this->annotations],
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $user = $request->user();
        if (! $user instanceof User) {
            return Response::error('Se requiere un token válido.');
        }
        if ($this->writes && ! $user->tokenCan(McpScopes::write($this->application))) {
            return Response::error('El token no tiene permiso de escritura en '.$this->application.'.');
        }
        $arguments = $request->all();
        $unknown = array_diff(array_keys($arguments), array_keys($this->inputSchema['properties'] ?? []));
        if ($unknown !== [] && ($this->inputSchema['additionalProperties'] ?? true) === false) {
            return Response::error('Argumentos no admitidos: '.implode(', ', $unknown).'.');
        }
        foreach ($this->inputSchema['required'] ?? [] as $field) {
            if (! array_key_exists($field, $arguments)) {
                return Response::error('Falta el argumento '.$field.'.');
            }
        }
        try {
            $result = ($this->handler)($arguments, new InternalApi($user));
        } catch (ToolFailure $exception) {
            return Response::error($exception->getMessage());
        }
        // Zenith no avisa desde sus acciones: como la app, la pantalla abierta se refresca al escribir por MCP.
        if ($this->application === 'zenith' && $this->writes) {
            app(NotifyChange::class)->execute($user->id, 'zenith', '*', 'updated');
        }

        if ($result instanceof ToolResult) {
            return (new ResponseFactory(Response::text($result->text)))->withStructuredContent($result->structured);
        }

        return is_string($result) ? Response::text($result) : Response::json($result);
    }
}
