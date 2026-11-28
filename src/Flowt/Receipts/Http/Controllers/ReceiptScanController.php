<?php

namespace Flowt\Receipts\Http\Controllers;

use Flowt\Receipts\Actions\ScanReceipt;
use Flowt\Receipts\ReceiptRejected;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\RateLimiter;
use OpenApi\Attributes as OA;

class ReceiptScanController
{
    #[OA\Post(
        path: '/api/v1/flowt/receipts/scan', operationId: 'flowtReceiptScan',
        summary: 'Leer la foto de un ticket con Gemini y proponer el gasto ya registrado',
        description: 'Usa la clave de Gemini de la propia cuenta (ajustes de correo). La imagen no se guarda ni se registra. No crea nada: para guardar, PUT /transactions/{id}/receipt sobre match.id o sobre un gasto nuevo. Máximo 10 lecturas por minuto.',
        security: [['sessionCookie' => []]], tags: ['Flowt · Tickets'],
        requestBody: new OA\RequestBody(required: true, content: new OA\MediaType(mediaType: 'multipart/form-data', schema: new OA\Schema(
            required: ['image'], properties: [new OA\Property(property: 'image', type: 'string', format: 'binary', description: 'JPEG, PNG o WebP de hasta 2 MB')],
        ))),
        responses: [
            new OA\Response(response: 200, description: 'Ticket leído y validado', content: new OA\JsonContent(ref: '#/components/schemas/FlowtReceiptScanResponse')),
            new OA\Response(response: 401, description: 'Sin sesión'), new OA\Response(response: 403, description: 'Sin acceso a Flowt'),
            new OA\Response(response: 409, description: 'La cuenta no tiene clave de Gemini'),
            new OA\Response(response: 422, description: 'Imagen inválida o no se ha podido leer un ticket', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 429, description: 'Demasiadas lecturas'),
            new OA\Response(response: 503, description: 'Gemini no disponible; reintentar'),
        ]
    )]
    public function __invoke(Request $request, ScanReceipt $scan): JsonResponse
    {
        $request->validate(['image' => ['required', 'file', 'mimetypes:image/jpeg,image/png,image/webp', 'max:2048']]);
        $userId = (string) $request->user()->getAuthIdentifier();
        $key = 'flowt-receipt-scan:'.$userId;
        if (RateLimiter::tooManyAttempts($key, (int) config('flowt.receipts.scans_per_minute'))) {
            return response()->json(['message' => 'Demasiados tickets seguidos. Espera un minuto.'], 429);
        }
        RateLimiter::hit($key, 60);
        /** @var UploadedFile $image */
        $image = $request->file('image');
        try {
            $data = $scan->execute($userId, (string) $image->get(), (string) $image->getMimeType());
        } catch (ReceiptRejected $exception) {
            return response()->json(['message' => $exception->getMessage(), 'errors' => [$exception->field => [$exception->getMessage()]]], $exception->status);
        }

        return response()->json(['data' => $data]);
    }
}
