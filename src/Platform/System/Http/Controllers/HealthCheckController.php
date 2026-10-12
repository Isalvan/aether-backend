<?php

namespace Platform\System\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use OpenApi\Attributes as OA;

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
        $status = [
            'status' => 'ok',
            'timestamp' => now()->toIso8601String(),
            'services' => [
                'database' => $this->checkDatabase(),
                'redis' => $this->checkRedis(),
                'rabbitmq' => $this->checkRabbitMQ(),
            ],
        ];

        $hasError = in_array('error', array_column($status['services'], 'status'), true);

        return response()->json(
            $status,
            $hasError ? 503 : 200
        );
    }

    private function checkDatabase(): array
    {
        try {
            DB::connection()->getPdo();

            return ['status' => 'ok', 'driver' => 'postgresql'];
        } catch (\Throwable $e) {
            return ['status' => 'error', 'message' => $e->getMessage()];
        }
    }

    private function checkRedis(): array
    {
        try {
            Redis::ping();

            return ['status' => 'ok'];
        } catch (\Throwable $e) {
            return ['status' => 'error', 'message' => $e->getMessage()];
        }
    }

    private function checkRabbitMQ(): array
    {
        try {
            $connection = @fsockopen(
                (string) config('queue.connections.rabbitmq.host', 'rabbitmq'),
                (int) config('queue.connections.rabbitmq.port', 5672),
                $errno,
                $errstr,
                2
            );

            if ($connection) {
                fclose($connection);

                return ['status' => 'ok'];
            }

            return ['status' => 'error', 'message' => $errstr ?: 'Could not connect to RabbitMQ'];
        } catch (\Throwable $e) {
            return ['status' => 'error', 'message' => $e->getMessage()];
        }
    }
}
