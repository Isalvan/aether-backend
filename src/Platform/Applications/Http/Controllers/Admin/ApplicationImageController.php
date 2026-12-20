<?php

namespace Platform\Applications\Http\Controllers\Admin;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use OpenApi\Attributes as OA;
use Platform\Applications\Actions\DeleteApplicationImage;
use Platform\Applications\Actions\UploadApplicationImage;
use Platform\Applications\Enums\ApplicationImageKind;
use Platform\Applications\Http\ApplicationPayload;
use Platform\Applications\Http\Requests\UploadApplicationImageRequest;
use Platform\Applications\Models\Application;
use Platform\Identity\Models\User;

class ApplicationImageController
{
    public function __construct(private ApplicationPayload $payload) {}

    #[OA\Post(
        path: '/api/v1/admin/applications/{application}/images/{kind}',
        summary: 'Subir icono o imagen de fondo de una aplicación',
        description: 'Admite PNG, JPEG o WebP de hasta 2048×2048 píxeles (máximo 1 MB para icon y 3 MB para background). Sustituye la imagen anterior del mismo tipo.',
        operationId: 'adminApplicationImagesStore',
        tags: ['Admin · Aplicaciones'],
        security: [['sessionCookie' => []]],
        parameters: [
            new OA\Parameter(name: 'application', in: 'path', required: true, description: 'UUID del recurso', schema: new OA\Schema(type: 'string', format: 'uuid')),
            new OA\Parameter(name: 'kind', in: 'path', required: true, description: 'Tipo de imagen', schema: new OA\Schema(type: 'string', enum: ['icon', 'background'])),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType(
                mediaType: 'multipart/form-data',
                schema: new OA\Schema(
                    required: ['image'],
                    properties: [
                        new OA\Property(property: 'image', type: 'string', format: 'binary', description: 'Imagen PNG, JPEG o WebP (máx. 1 MB para icon, 3 MB para background, hasta 2048×2048)'),
                    ]
                )
            )
        ),
        responses: [
            new OA\Response(response: 200, description: 'Operación realizada correctamente', content: new OA\JsonContent(ref: '#/components/schemas/AdminApplicationResponse')),
            new OA\Response(response: 401, description: 'Sin sesión válida o cuenta no activa', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 403, description: 'Se requiere el permiso global de administración', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 404, description: 'Recurso inexistente, tipo desconocido o UUID no válido', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 419, description: 'La protección CSRF ha rechazado la solicitud', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 422, description: 'Datos de entrada no válidos', content: new OA\JsonContent(ref: '#/components/schemas/ValidationErrorResponse')),
            new OA\Response(response: 429, description: 'Límite de peticiones excedido', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
        ]
    )]
    public function store(
        UploadApplicationImageRequest $request,
        Application $application,
        ApplicationImageKind $kind,
        UploadApplicationImage $upload,
    ): JsonResponse {
        /** @var User $actor */
        $actor = $request->user();
        /** @var UploadedFile $image */
        $image = $request->file('image');
        $application = $upload->execute($application, $kind, $image, $actor, $request->ip());

        return response()->json([
            'application' => $this->payload->admin($application->loadCount(ApplicationPayload::counts())),
        ]);
    }

    #[OA\Delete(
        path: '/api/v1/admin/applications/{application}/images/{kind}',
        summary: 'Eliminar icono o imagen de fondo de una aplicación',
        description: 'Elimina el fichero almacenado y deja icon_url a null o retira backgroundImage de public_config.',
        operationId: 'adminApplicationImagesDestroy',
        tags: ['Admin · Aplicaciones'],
        security: [['sessionCookie' => []]],
        parameters: [
            new OA\Parameter(name: 'application', in: 'path', required: true, description: 'UUID del recurso', schema: new OA\Schema(type: 'string', format: 'uuid')),
            new OA\Parameter(name: 'kind', in: 'path', required: true, description: 'Tipo de imagen', schema: new OA\Schema(type: 'string', enum: ['icon', 'background'])),
        ],
        responses: [
            new OA\Response(response: 200, description: 'Operación realizada correctamente', content: new OA\JsonContent(ref: '#/components/schemas/AdminApplicationResponse')),
            new OA\Response(response: 401, description: 'Sin sesión válida o cuenta no activa', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 403, description: 'Se requiere el permiso global de administración', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 404, description: 'Recurso inexistente, tipo desconocido o UUID no válido', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 419, description: 'La protección CSRF ha rechazado la solicitud', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 429, description: 'Límite de peticiones excedido', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
        ]
    )]
    public function destroy(
        Request $request,
        Application $application,
        ApplicationImageKind $kind,
        DeleteApplicationImage $delete,
    ): JsonResponse {
        /** @var User $actor */
        $actor = $request->user();
        $application = $delete->execute($application, $kind, $actor, $request->ip());

        return response()->json([
            'application' => $this->payload->admin($application->loadCount(ApplicationPayload::counts())),
        ]);
    }
}
