<?php

// Servidores MCP de Flowt y Zenith. Solo aceptan tokens de su aplicación, personales o emitidos por OAuth
// (Platform\Mcp); la cookie de sesión del frontend no sirve aquí y estos tokens no sirven
// en el resto de la API (ver PlatformServiceProvider).

use Laravel\Mcp\Facades\Mcp;
use Platform\Mcp\Servers\FlowtServer;
use Platform\Mcp\Servers\ZenithServer;

Mcp::web('/mcp/flowt', FlowtServer::class)->middleware(['mcp.challenge:flowt', 'auth:sanctum', 'mcp.access:flowt', 'throttle:mcp']);
Mcp::web('/mcp/zenith', ZenithServer::class)->middleware(['mcp.challenge:zenith', 'auth:sanctum', 'mcp.access:zenith', 'throttle:mcp']);
