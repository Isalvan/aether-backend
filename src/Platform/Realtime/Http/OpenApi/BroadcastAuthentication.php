<?php

namespace Platform\Realtime\Http\OpenApi;

use OpenApi\Attributes as OA;

#[OA\Post(
    path: '/broadcasting/auth',
    operationId: 'broadcastingAuth',
    summary: 'Autorizar la suscripción al canal privado propio',
    description: 'Requiere sesión de primera parte y CSRF (cookie XSRF-TOKEN y cabecera X-XSRF-TOKEN). Solo admite el canal private-users.{id} del usuario autenticado. Firma localmente la autorización Pusher; no necesita conectar al websocket.',
    tags: ['Tiempo real'],
    security: [['sessionCookie' => []]],
    requestBody: new OA\RequestBody(required: true, content: new OA\MediaType(
        mediaType: 'application/x-www-form-urlencoded',
        schema: new OA\Schema(type: 'object', required: ['socket_id', 'channel_name'], properties: [
            new OA\Property(property: 'socket_id', type: 'string', example: '123.456'),
            new OA\Property(property: 'channel_name', type: 'string', example: 'private-users.01900000-0000-7000-8000-000000000001'),
        ]),
    )),
    responses: [
        new OA\Response(response: 200, description: 'Firma para el canal propio', content: new OA\JsonContent(type: 'object', required: ['auth'], properties: [
            new OA\Property(property: 'auth', type: 'string', description: 'Clave pública de app y firma HMAC de la autorización'),
        ])),
        new OA\Response(response: 401, description: 'Sin sesión válida'),
        new OA\Response(response: 403, description: 'Canal no autorizado'),
        new OA\Response(response: 419, description: 'CSRF ausente o inválido'),
    ],
)]
class BroadcastAuthentication {}
