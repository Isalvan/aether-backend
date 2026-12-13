<?php

namespace App\Http\Controllers;

use OpenApi\Attributes as OA;

#[OA\Info(
    version: '1.0.0',
    description: "API central del ecosistema Aether (Monolito Modular).\n\n## Autenticación y sesiones\nLa API utiliza autenticación de sesión de primera parte con estado mediante Laravel Sanctum. No se emplean tokens Bearer para los clientes web de primera parte; las credenciales residen en una cookie de sesión (`HttpOnly`, `SameSite=Lax`). El nombre de la cookie se configura en `config/session.php` mediante la variable `SESSION_COOKIE` (por defecto `aetherbackend-session` derivado de `APP_NAME`).\n\n## Protección CSRF\nSwagger UI se sirve desde el mismo origen que la API (`http://localhost:8000`). En Laravel 13, el middleware `PreventRequestForgery` acepta peticiones cuando el navegador envía la cabecera `Sec-Fetch-Site: same-origin`, por lo que desde Swagger UI en un navegador actual las peticiones POST funcionan sin requerir la cabecera `X-XSRF-TOKEN`.\n\nCualquier cliente sin esa cabecera (como peticiones mediante `curl` o aplicaciones SPA alojadas en un origen cruzado) debe solicitar primero la cookie CSRF mediante `GET /sanctum/csrf-cookie` y enviar el token recibido en la cabecera HTTP `X-XSRF-TOKEN` en cada petición mutante (POST, PUT, PATCH, DELETE).",
    title: 'Aether Backend API'
)]
#[OA\Server(
    url: '/',
    description: 'Servidor base relativo'
)]
#[OA\SecurityScheme(
    securityScheme: 'sessionCookie',
    type: 'apiKey',
    name: 'aetherbackend-session',
    in: 'cookie',
    description: 'Cookie de sesión de primera parte gestionada por Laravel Sanctum. Su nombre efectivo se configura mediante SESSION_COOKIE (por defecto aetherbackend-session derivado de APP_NAME).'
)]
#[OA\SecurityScheme(
    securityScheme: 'bearerToken',
    type: 'http',
    scheme: 'bearer',
    description: 'Token personal MCP de una aplicación. Solo sirve en /mcp/* y /widget/*; el resto de la API lo ignora.'
)]
abstract class Controller
{
    //
}
