<?php

namespace Platform\Mcp\Servers;

use Laravel\Mcp\Server;
use Platform\Mcp\Tools\ContractTool;
use Platform\Mcp\Worker\FlowtWorkerTools;

/**
 * MCP de Flowt con el mismo contrato que el Worker antiguo (flowt/mcp-worker): las mismas 46 herramientas,
 * nombres, argumentos en español, importes en euros e instrucciones, para que los clientes ya conectados
 * (Claude, revisiones programadas) sigan funcionando igual, más algunas propias del backend. Cada herramienta llama a la API.
 */
class FlowtServer extends Server
{
    protected string $name = 'Aether Flowt';

    protected string $version = '1.0.0';

    /** Todas las herramientas en una sola página de tools/list: los clientes no siempre siguen nextCursor. */
    public int $defaultPaginationLength = 100;

    public int $maxPaginationLength = 100;

    protected function boot(): void
    {
        $this->instructions = FlowtWorkerTools::contracts()['instructions'];
        $this->tools = self::tools();
    }

    /** @return list<ContractTool> */
    public static function tools(): array
    {
        return FlowtWorkerTools::tools();
    }
}
