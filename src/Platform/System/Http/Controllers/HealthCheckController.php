<?php

namespace Platform\System\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

class HealthCheckController extends Controller
{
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
                config('queue.connections.rabbitmq.host', env('RABBITMQ_HOST', 'rabbitmq')),
                config('queue.connections.rabbitmq.port', env('RABBITMQ_PORT', 5672)),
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
