<?php

namespace Platform\Mcp\Tools;

/** Respuesta de una herramienta con texto para el modelo y datos estructurados (structuredContent), como en los Workers. */
final class ToolResult
{
    /** @param  array<string, mixed>  $structured */
    public function __construct(public readonly string $text, public readonly array $structured) {}
}
