<?php

namespace Platform\Mcp;

/** Permisos de los tokens MCP: lectura o escritura, siempre de una sola aplicación. */
final class McpScopes
{
    public const APPLICATIONS = ['flowt', 'zenith'];

    public static function read(string $application): string
    {
        return $application.':read';
    }

    public static function write(string $application): string
    {
        return $application.':write';
    }
}
