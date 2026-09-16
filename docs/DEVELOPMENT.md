# Entorno de desarrollo

## Base real

Dockerfile PHP 8.4, Laravel 12.64.0 en `composer.lock`, PostgreSQL 15.10, Redis 7.4 y RabbitMQ 3.13. `composer.json` admite PHP ^8.2: es una restricción de dependencia, no la versión del contenedor. El objetivo PHP 8.5/Laravel 13 requiere evaluación independiente.

Requisitos locales: Git y Docker Desktop con motor activo. Ejecutar desde la raíz de `aether-backend`. PHP/Composer/Artisan siempre dentro de `app`.

## Primera instalación

1. Crear `.env` a partir de `.env.example` únicamente si no existe. Revisar configuración y credenciales locales. No sobrescribir APP_KEY de un entorno existente.
2. `docker compose up -d --build`
3. `docker compose exec app composer install`
4. Solo en instalación nueva sin clave: `docker compose exec app php artisan key:generate`
5. Confirmar que la conexión apunta a la base local prevista; entonces `docker compose exec app php artisan migrate`.
6. `docker compose exec app php artisan route:list` y comprobar `/api/v1/health`.

El Dockerfile no instala las dependencias PHP del proyecto; el volumen monta la carpeta local. No omitir Composer en un clon nuevo. Vite no es requisito para la API JSON; sus assets necesitan su propio entorno Node si se modifican.

## Servicios locales

| Servicio | Puerto host |
| --- | --- |
| Nginx | 8000 |
| PostgreSQL | 5432 |
| Redis | 6379 |
| RabbitMQ AMQP | 5672 |
| RabbitMQ gestión | 15672 |

Compose publica puertos sin restringirlos explícitamente a loopback. Revisar la exposición de red del equipo. No usar esta configuración como despliegue público.

## Pruebas: requisito previo pendiente (F0.1)

Actualmente varios tests usan `RefreshDatabase`, que reconstruye tablas. La configuración de PHPUnit apunta a `aether_backend_testing` y `aether_testing_user`; **no ejecutar la suite si la guardia previa informa otra conexión**. Un `--env=testing` por sí solo no garantiza aislamiento.

La tarea F0.1 debe:

1. En un volumen PostgreSQL nuevo, `docker/postgres/init-testing.sql` crea automáticamente la base `aether_backend_testing` y el usuario limitado `aether_testing_user`.
2. Para un volumen existente, crear la base y permisos ejecutando ese SQL como administrador dentro del contenedor PostgreSQL; no borrar el volumen de desarrollo.
3. Limpiar la caché antes de probar: `docker compose exec app php artisan config:clear`.
4. La guardia de `tests/bootstrap.php` comprueba entorno, driver, base, usuario y conexión efectiva antes de cargar cualquier test o `RefreshDatabase`; falla sin mostrar contraseñas.
5. Verificar que la base de desarrollo conserva un marcador sintético tras migrar la base de pruebas y que el usuario de pruebas no puede conectarse a ella.
6. Documentar cada creación o recreación en el registro de la tarea, sin copiar credenciales a salidas públicas.

En una instalación existente, además de crear la base aislada, revoca `CONNECT` para `PUBLIC` en `aether_backend` y lo concede explícitamente a `aether_user`; así el usuario de pruebas no puede entrar por el permiso público predeterminado de PostgreSQL.

Este documento define el requisito; la configuración aún no está corregida. Las pruebas de health necesitan PostgreSQL, Redis y RabbitMQ, aunque las de negocio utilicen cola sync.

## Comandos tras resolver aislamiento

```sh
docker compose exec app ./vendor/bin/pest
docker compose exec app ./vendor/bin/phpstan analyse
docker compose exec app ./vendor/bin/pint --test
```

Pest se ejecuta solo después de F0.1. Pint sin `--test` modifica archivos; limitarlo a los cambios propios cuando corresponda. `composer audit` requiere acceso a avisos de dependencias y no reemplaza pruebas.

Para diagnosticar: `docker compose ps`, `docker compose logs --tail=100 app web` y `php artisan route:list` dentro de app. No publicar logs sin revisar datos sensibles. Si el motor no responde, registrar el bloqueo; no fingir una ejecución correcta ni cambiar a SQLite, porque las migraciones usan SQL específico de PostgreSQL.
