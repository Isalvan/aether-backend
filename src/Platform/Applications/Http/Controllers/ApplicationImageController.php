<?php

namespace Platform\Applications\Http\Controllers;

use Illuminate\Http\Request;
use OpenApi\Attributes as OA;
use Platform\Applications\ApplicationImageStorage;
use Platform\Applications\Enums\ApplicationImageKind;
use Platform\Applications\Models\Application;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;

class ApplicationImageController
{
    public function __construct(private ApplicationImageStorage $storage) {}

    #[OA\Get(
        path: '/api/v1/applications/{key}/images/{kind}',
        summary: 'Obtener el icono o la imagen de fondo de una aplicación',
        description: 'Endpoint público sin sesión ni cookies. Devuelve la imagen con cabeceras de caché inmutable y protección de tipo de contenido. Si el parámetro v no coincide con la versión vigente, redirige con 302 a la URL vigente.',
        operationId: 'applicationsImagesShow',
        tags: ['Aplicaciones'],
        parameters: [
            new OA\Parameter(name: 'key', in: 'path', required: true, description: 'Clave estable de la aplicación', schema: new OA\Schema(type: 'string', pattern: '^[a-z][a-z0-9-]{1,31}$')),
            new OA\Parameter(name: 'kind', in: 'path', required: true, description: 'Tipo de imagen', schema: new OA\Schema(type: 'string', enum: ['icon', 'background'])),
            new OA\Parameter(name: 'v', in: 'query', required: false, description: 'Versión vigente de la imagen', schema: new OA\Schema(type: 'string')),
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
            new OA\Response(response: 302, description: 'Redirección a la URL vigente cuando el parámetro v no coincide'),
            new OA\Response(response: 404, description: 'Aplicación o imagen inexistente', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
            new OA\Response(response: 429, description: 'Límite de peticiones excedido', content: new OA\JsonContent(ref: '#/components/schemas/MessageResponse')),
        ]
    )]
    public function show(Request $request, string $key, ApplicationImageKind $kind): Response
    {
        $application = Application::query()->where('key', $key)->first();
        if ($application === null) {
            return response()->json(['message' => 'Imagen no encontrada.'], 404);
        }

        $storedUrl = $kind === ApplicationImageKind::ICON
            ? $application->icon_url
            : (is_string($application->public_config->backgroundImage ?? null) ? $application->public_config->backgroundImage : null);

        $currentVersion = $this->storage->managedVersionFromUrl($application->key, $kind, $storedUrl);
        if ($currentVersion === null) {
            return response()->json(['message' => 'Imagen no encontrada.'], 404);
        }

        if ($request->query->has('v') && $request->query('v') !== $currentVersion) {
            return new RedirectResponse(
                $this->storage->publicUrl($application->key, $kind, $currentVersion),
                302,
                ['Cache-Control' => 'no-store'],
            );
        }

        $path = $this->storage->findCurrent($application->id, $application->key, $kind, $storedUrl);
        if ($path === null) {
            return response()->json(['message' => 'Imagen no encontrada.'], 404);
        }

        $mimeType = $this->storage->mimeForPath($path);
        if ($mimeType === null) {
            return response()->json(['message' => 'Imagen no encontrada.'], 404);
        }

        $response = $this->storage->response($path, [
            'Content-Type' => $mimeType,
            'Cache-Control' => 'public, max-age=31536000, immutable',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'",
        ]);

        if ($response === null) {
            return response()->json(['message' => 'Imagen no encontrada.'], 404);
        }

        return $response;
    }
}
