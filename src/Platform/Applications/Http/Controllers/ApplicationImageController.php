<?php

namespace Platform\Applications\Http\Controllers;

use OpenApi\Attributes as OA;
use Platform\Applications\ApplicationImageStorage;
use Platform\Applications\Enums\ApplicationImageKind;
use Platform\Applications\Models\Application;
use Symfony\Component\HttpFoundation\Response;

class ApplicationImageController
{
    public function __construct(private ApplicationImageStorage $storage) {}

    #[OA\Get(
        path: '/api/v1/applications/{key}/images/{kind}',
        summary: 'Obtener el icono o la imagen de fondo de una aplicación',
        description: 'Endpoint público sin sesión. Devuelve la imagen con cabeceras de caché inmutable y protección de tipo de contenido.',
        operationId: 'applicationsImagesShow',
        tags: ['Aplicaciones'],
        parameters: [
            new OA\Parameter(name: 'key', in: 'path', required: true, description: 'Clave estable de la aplicación', schema: new OA\Schema(type: 'string', pattern: '^[a-z][a-z0-9-]{1,31}$')),
            new OA\Parameter(name: 'kind', in: 'path', required: true, description: 'Tipo de imagen', schema: new OA\Schema(type: 'string', enum: ['icon', 'background'])),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Imagen de la aplicación',
                content: [
                    new OA\MediaType(mediaType: 'image/png', schema: new OA\Schema(type: 'string', format: 'binary')),
                    new OA\MediaType(mediaType: 'image/jpeg', schema: new OA\Schema(type: 'string', format: 'binary')),
                    new OA\MediaType(mediaType: 'image/webp', schema: new OA\Schema(type: 'string', format: 'binary')),
                ]
            ),
            new OA\Response(response: 404, description: 'Aplicación o imagen inexistente', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
        ]
    )]
    public function show(string $key, ApplicationImageKind $kind): Response
    {
        $application = Application::query()->where('key', $key)->first();
        if ($application === null) {
            return response()->json(['message' => 'Imagen no encontrada.'], 404);
        }

        $storedUrl = $kind === ApplicationImageKind::ICON ? $application->icon_url : ($application->public_config->backgroundImage ?? null);
        $path = $this->storage->findCurrent($application->id, $kind, is_string($storedUrl) ? $storedUrl : null);
        if ($path === null) {
            return response()->json(['message' => 'Imagen no encontrada.'], 404);
        }

        $mimeType = $this->storage->mimeForPath($path);
        if ($mimeType === null) {
            return response()->json(['message' => 'Imagen no encontrada.'], 404);
        }

        return $this->storage->response($path, [
            'Content-Type' => $mimeType,
            'Cache-Control' => 'public, max-age=31536000, immutable',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'",
        ]);
    }
}
