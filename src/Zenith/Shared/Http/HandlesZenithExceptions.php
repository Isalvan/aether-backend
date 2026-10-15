<?php

namespace Zenith\Shared\Http;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Zenith\Shared\Exceptions\ZenithException;

trait HandlesZenithExceptions
{
    /** @param Closure(): (JsonResponse|Response) $operation */
    private function respond(Closure $operation): JsonResponse|Response
    {
        try {
            return $operation();
        } catch (ZenithException $exception) {
            $body = ['message' => $exception->getMessage()];
            if ($exception->status === 422) {
                $body['errors'] = $exception->errors;
            }
            if ($exception->currentVersion !== null) {
                $body['data'] = ['current_version' => $exception->currentVersion];
            }

            return response()->json($body, $exception->status);
        }
    }
}
