<?php

use Illuminate\Testing\TestResponse;
use Platform\Identity\Models\User;
use Platform\Mcp\Actions\IssueMcpToken;

/**
 * Ayudas para llamar a los servidores MCP en las pruebas.
 */
function mcpToken(User $user, string $application = 'flowt', bool $write = false): string
{
    return app(IssueMcpToken::class)->execute($user, $application, 'Pruebas', $write, 30)->plainTextToken;
}

/** @param array<string, mixed> $params */
function mcpCall(string $token, string $method, array $params = [], string $application = 'flowt'): TestResponse
{
    // Cada llamada es una petición nueva: sin usuario recordado de la anterior.
    app('auth')->forgetGuards();

    return test()->withHeaders(['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json, text/event-stream'])
        ->postJson('/mcp/'.$application, ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params]);
}

/** @param array<string, mixed> $arguments */
function mcpTool(string $token, string $name, array $arguments = [], string $application = 'flowt'): TestResponse
{
    return mcpCall($token, 'tools/call', ['name' => $name, 'arguments' => (object) $arguments], $application);
}

/** @return array<string, mixed> */
function mcpJson(TestResponse $response): array
{
    $response->assertOk();
    expect($response->json('result.isError'))->toBeFalse();

    return json_decode($response->json('result.content.0.text'), true, flags: JSON_THROW_ON_ERROR);
}
