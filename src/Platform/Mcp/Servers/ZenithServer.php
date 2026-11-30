<?php

namespace Platform\Mcp\Servers;

use Laravel\Mcp\Server;
use Platform\Mcp\Prompts\DesignMesocyclePrompt;
use Platform\Mcp\Tools\ContractTool;
use Platform\Mcp\Worker\ZenithWorkerTools;

/**
 * MCP de Zenith con el mismo contrato que el Worker antiguo (zenith-fit/src/mcp): las mismas 32 herramientas,
 * nombres, argumentos (camelCase, forma de la app), respuestas (texto + structuredContent) y el prompt
 * disenar_mesociclo, para que los clientes ya conectados sigan funcionando igual. Cada herramienta llama a la API.
 */
class ZenithServer extends Server
{
    protected string $name = 'Aether Zenith';

    protected string $version = '1.0.0';

    /** Todas las herramientas en una sola página de tools/list: los clientes no siempre siguen nextCursor. */
    public int $defaultPaginationLength = 100;

    public int $maxPaginationLength = 100;

    protected string $instructions = '';

    protected function boot(): void
    {
        $this->tools = self::tools();
        $this->prompts = [new DesignMesocyclePrompt];
    }

    /** @return list<ContractTool> */
    public static function tools(): array
    {
        return ZenithWorkerTools::tools();
    }
}
