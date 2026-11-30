<?php

namespace Platform\Mcp\Tools;

use RuntimeException;

/** Error que la herramienta MCP devuelve tal cual al cliente: nunca lleva datos internos. */
class ToolFailure extends RuntimeException {}
