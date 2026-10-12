<?php

namespace Platform\System\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use OpenApi\Attributes as OA;
use RuntimeException;
use Throwable;

class HealthCheckController extends Controller
{
    #[OA\Get(
        path: '/api/v1/health',
        summary: 'Endpoint de salud del sistema',
        description: 'Devuelve el estado de conectividad con PostgreSQL, Redis y RabbitMQ.',
        tags: ['System'],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Todos los servicios están operativos',
                content: new OA\JsonContent(ref: '#/components/schemas/HealthCheckResponse')
            ),
            new OA\Response(
                response: 503,
                description: 'Uno o más servicios fallaron la comprobación de salud',
                content: new OA\JsonContent(ref: '#/components/schemas/HealthCheckResponse')
            ),
        ]
    )]
    public function __invoke(): JsonResponse
    {
        $services = [
            'database' => $this->check(function (): void {
                DB::connection()->getPdo();
            }) + ['driver' => 'postgresql'],
            'redis' => $this->check(function (): void {
                Redis::ping();
            }),
            'rabbitmq' => $this->check(function (): void {
                $settings = (array) config('platform.events.connection');
                $connection = @fsockopen((string) $settings['host'], (int) $settings['port'], $errno, $errstr, 2);
                if ($connection === false) {
                    throw new RuntimeException('RabbitMQ no acepta conexiones: '.$errstr);
                }
                fclose($connection);
            }),
        ];

        $hasError = in_array('error', array_column($services, 'status'), true);

        return response()->json([
            'status' => $hasError ? 'error' : 'ok',
            'timestamp' => now()->toIso8601String(),
            'version' => (string) config('app.version'),
            'services' => $services,
        ], $hasError ? 503 : 200);
    }

    /**
     * El endpoint es público: nunca devuelve el motivo del fallo (hosts, usuarios, rutas internas).
     * El detalle queda en los logs y en Sentry.
     *
     * @param  callable(): void  $probe
     * @return array{status: string}
     */
    private function check(callable $probe): array
    {
        try {
            $probe();

            return ['status' => 'ok'];
        } catch (Throwable $exception) {
            report($exception);

            return ['status' => 'error'];
        }
    }
}
