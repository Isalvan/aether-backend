# Aether Backend

Backend central del ecosistema Aether: monolito modular Laravel con Platform, Flowt y Zenith. Fase 0 completada y verificada localmente: fundamentos técnicos, calidad, stack alineado y flujo de autenticación de primera parte implementado. Consulta el [estado comprobado](STATUS.md).

## Por dónde empezar

- [PLAN.md](PLAN.md): siguiente fase e hitos con criterios de aceptación (próxima: Fase 1 — Entrar y salir).
- [PROJECT.md](PROJECT.md): visión de producto y arquitectura objetivo.
- [AGENTS.md](AGENTS.md): instrucciones comunes para agentes de IA.
- [Documentación](docs/README.md): índice completo de especificaciones.
- [CONTRIBUTING.md](CONTRIBUTING.md): método de trabajo y flujo de entrega.

Siguiente fase: **Fase 1 — Entrar y salir** (contrato OpenAPI, recorrido desde Swagger UI y revocación de sesiones para cuentas deshabilitadas o eliminadas).

## Entorno

Stack real: PHP 8.5 (imagen `php:8.5-fpm-alpine`), Laravel 13, PostgreSQL 15.10, Redis 7.4, RabbitMQ 3.13 y Nginx 1.26 en local (Caddy se reserva para producción).

Se necesitan Git y Docker Desktop con el motor activo. Desde esta carpeta, crear `.env` a partir de `.env.example` solo si no existe; revisar valores locales (verificar un único `REDIS_HOST=redis`) y seguir [DEVELOPMENT.md](docs/DEVELOPMENT.md).

```sh
docker compose up -d --build
docker compose exec app composer install
```

En una instalación nueva sin `APP_KEY`, generar la clave con Artisan dentro de `app`. Confirmar la base de destino antes de ejecutar migraciones. No regenerar claves de un entorno existente.

## Comprobar la API

- [Health](http://localhost:8000/api/v1/health)
- [Laravel up](http://localhost:8000/up)
- [Swagger UI](http://localhost:8000/api/documentation)

Accesibles con el entorno Docker iniciado. Endpoints de autenticación implementados en código: `POST /api/v1/auth/register`, `POST /api/v1/auth/login`, `GET /api/v1/auth/me` y `POST /api/v1/auth/logout`. Su especificación interactiva en Swagger UI se completa en la Fase 1.

## Pruebas y calidad

Pest, Larastan y Pint están configurados y verificados. La persistencia de pruebas está aislada en la base exclusiva `aether_backend_testing` y protegida por la guardia de `tests/bootstrap.php`. Procedimiento y comandos en [DEVELOPMENT.md](docs/DEVELOPMENT.md):

```sh
docker compose exec app ./vendor/bin/pest
docker compose exec app ./vendor/bin/phpstan analyse --memory-limit=512M
docker compose exec app ./vendor/bin/pint --test
```

## Producción

El Compose actual es para desarrollo local. El despliegue requiere configuración y comprobaciones de [OPERATIONS.md](docs/OPERATIONS.md) (Fase 6). No publicar directamente los servicios de datos al exterior.
