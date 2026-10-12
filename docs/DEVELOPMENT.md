# Entorno de desarrollo

## Base real

PHP 8.5 (imagen `php:8.5-fpm-alpine`), Laravel 13, PostgreSQL 15.10, Redis 7.4, RabbitMQ 3.13 y Nginx 1.26 en entorno local (Caddy se reserva para el despliegue en producción). `composer.json` admite PHP ^8.2 como restricción mínima de dependencias.

Requisitos locales: Git y Docker Desktop con motor activo. Ejecutar desde la raíz de `aether-backend`. PHP, Composer y Artisan siempre dentro del contenedor `app`.

## Primera instalación

1. Crear `.env` a partir de `.env.example` únicamente si no existe. Revisar configuración y credenciales locales (verificar que exista un único `REDIS_HOST=redis`). No sobrescribir `APP_KEY` de un entorno existente.
2. `docker compose up -d --build`
3. `docker compose exec app composer install`
4. Solo en instalación nueva sin clave: `docker compose exec app php artisan key:generate`
5. Confirmar que la conexión apunta a la base local prevista; entonces `docker compose exec app php artisan migrate`.
6. `docker compose exec app php artisan route:list` y comprobar `/api/v1/health`.

El Dockerfile no instala las dependencias PHP del proyecto en la imagen; el volumen monta la carpeta de trabajo local. No omitir Composer en un clon nuevo. Vite no es requisito para la API JSON; sus assets necesitan su propio entorno Node si se modifican.

## Rendimiento en Windows

`vendor` se monta en el volumen Docker `aether_vendor`, no desde la carpeta del proyecto. Con Docker Desktop en Windows, leer miles de ficheros PHP a través del disco de Windows llevaba cada petición a 2–5 s; con el volumen bajan a menos de 100 ms. Consecuencias: tras `composer require` o `composer update` las dependencias cambian solo dentro del contenedor, y la carpeta `vendor` del equipo deja de estar sincronizada (el autocompletado del editor puede quedar desfasado). Tras clonar o recrear el volumen, ejecutar `docker compose exec app composer install`.

## Servicios locales

| Servicio | Puerto host |
| --- | --- |
| Nginx | 8000 |
| PostgreSQL | 5432 |
| Redis | 6379 |
| RabbitMQ AMQP | 5672 |
| RabbitMQ gestión | 15672 |

Compose publica puertos sin restringirlos explícitamente a loopback. Revisar la exposición de red del equipo. No usar esta configuración como despliegue público.

## Aislamiento de pruebas

La suite de pruebas utiliza `RefreshDatabase`, que reconstruye las tablas en cada ciclo. Para evitar destruir o alterar los datos de desarrollo, la persistencia de pruebas está estrictamente aislada en una base de datos y un usuario exclusivos: `aether_backend_testing` y `aether_testing_user`.

### Guardia de aislamiento (`tests/bootstrap.php`)

Antes de cargar el framework o ejecutar cualquier prueba, la guardia en `tests/bootstrap.php`:
1. Fija y valida las variables obligatorias: `APP_ENV=testing`, `DB_CONNECTION=pgsql`, `DB_DATABASE=aether_backend_testing` y `DB_USERNAME=aether_testing_user`. Si alguna apunta a otro destino, aborta inmediatamente.
2. Comprueba que no exista caché de configuración (`bootstrap/cache/config.php`), abortando la ejecución para evitar configuraciones desactualizadas o heredadas.
3. Establece una conexión PDO real con PostgreSQL y consulta `SELECT current_database()` y `SELECT current_user`. Si la conexión efectiva no coincide con la base y usuario autorizados de pruebas, aborta la ejecución sin mostrar contraseñas.

### Inicialización de la base aislada

- **En un volumen PostgreSQL nuevo**: El script `docker/postgres/init-testing.sql` (montado en `/docker-entrypoint-initdb.d/20-testing.sql`) crea automáticamente la base `aether_backend_testing` y el usuario limitado `aether_testing_user` con los permisos necesarios sobre el esquema `public`.
- **En un volumen existente**: Ejecutar ese SQL como administrador dentro del contenedor PostgreSQL sin borrar el volumen de datos de desarrollo:
  ```sh
  docker compose exec postgres psql -U postgres -d postgres -f /docker-entrypoint-initdb.d/20-testing.sql
  ```
  Asimismo, revocar `CONNECT` sobre `aether_backend` para el rol `PUBLIC` y concederlo explícitamente a `aether_user`, asegurando que `aether_testing_user` no pueda conectarse a la base de desarrollo por permisos predeterminados.
- **Limpieza de caché antes de probar**:
  ```sh
  docker compose exec app php artisan config:clear
  ```

Las pruebas de salud comprueban la disponibilidad de PostgreSQL, Redis y RabbitMQ; las pruebas de negocio utilizan cola sincrónica (`sync`).

## Comandos de calidad y verificación

```sh
docker compose exec app ./vendor/bin/pest
docker compose exec app ./vendor/bin/phpstan analyse --memory-limit=512M
docker compose exec app ./vendor/bin/pint --test
docker compose exec app php artisan l5-swagger:generate
```

Larastan requiere `--memory-limit=512M` para evitar cierres abruptos por límite de memoria. Pint sin `--test` modifica archivos directamente; limitarlo a los cambios propios cuando corresponda. `composer audit` requiere acceso a avisos de dependencias y no reemplaza las pruebas. El comando `l5-swagger:generate` regenera la especificación OpenAPI (`storage/api-docs/api-docs.json`) consumida por Swagger UI a partir de los atributos PHP del código.

## Comandos de cuentas y administración

Artisan expone comandos de consola para la gestión de cuentas e invitaciones sin depender de la API web:

```sh
# Generar una invitación de un solo uso (días de validez opcionales, por defecto 7, máximo 30)
docker compose exec app php artisan aether:invite correo@ejemplo.com [--days=7]

# Conceder rol de administrador a una cuenta existente y activa
docker compose exec app php artisan aether:admin:grant correo@ejemplo.com

# Revocar rol de administrador a una cuenta (falla si es el último administrador activo)
docker compose exec app php artisan aether:admin:revoke correo@ejemplo.com

# Deshabilitar una cuenta e invalidar sus sesiones (falla si es el último administrador activo)
docker compose exec app php artisan aether:user:disable correo@ejemplo.com

# Habilitar una cuenta deshabilitada (no recupera sesiones anteriores)
docker compose exec app php artisan aether:user:enable correo@ejemplo.com
```

Estos comandos operan bajo el tipo de actor `system` (`actor_user_id: null`) en la tabla `audit_entries`, no requieren identidades precargadas en el repositorio y devuelven mensajes de error que no filtran información confidencial.

## Configurar Google en local

Para habilitar y probar la autenticación federada con Google OAuth en el entorno de desarrollo local, seguir los siguientes pasos:

1. **Crear un proyecto en Google Cloud Console**: Acceder a [Google Cloud Console](https://console.cloud.google.com/) y crear un proyecto nuevo (o seleccionar uno existente).
2. **Configurar la pantalla de consentimiento OAuth**: En el menú de navegación, acceder a "APIs y servicios" > "Pantalla de consentimiento de OAuth". Seleccionar el tipo de usuario **Externo** y configurar la aplicación en **Modo de pruebas**, añadiendo el propio correo como usuario de prueba en la lista de usuarios autorizados.
3. **Crear credenciales de OAuth**: Acceder a "Credenciales" > "Crear credenciales" > "ID de cliente de OAuth" y seleccionar el tipo de aplicación **Aplicación web**.
4. **Configurar la URI de redireccionamiento autorizado**: En la sección "URI de redireccionamiento autorizados", añadir exactamente:
   ```text
   http://localhost:8000/api/v1/auth/google/callback
   ```
5. **Configurar variables en `.env`**: Copiar el ID de cliente generado y el secreto de cliente a las variables correspondientes en el archivo `.env` local (nunca incluirlos en el repositorio ni subirlos a control de versiones):
   ```env
   GOOGLE_CLIENT_ID=tu_cliente_id.apps.googleusercontent.com
   GOOGLE_CLIENT_SECRET=tu_secreto_de_cliente
   ```
6. **Limpiar la caché de configuración**: Aplicar los cambios en el entorno de ejecución dentro del contenedor:
   ```sh
   docker compose exec app php artisan config:clear
   ```

Si las variables `GOOGLE_CLIENT_ID` o `GOOGLE_CLIENT_SECRET` están vacías o no se han definido, el flujo de autenticación con Google responde redirigiendo con `code=not_configured` a la URL de retorno configurada (`/console`), sin llegar a contactar con los servidores de Google. El resto de funcionalidades de la plataforma y el inicio de sesión con correo y contraseña continúan funcionando con total normalidad.

## Consola de pruebas

Para facilitar la verificación manual interactiva en local sin necesidad de compilar ni desplegar frontends externos de cliente o administración, el backend incluye una consola de desarrollo servida directamente por Laravel (`resources/console/`):

- **URL de acceso**: `http://localhost:8000/console`.
- **Variable de activación**: Definir `AETHER_DEV_CONSOLE=true` en `.env` (`config/platform.php`). Por defecto está desactivada (`false`).
- **Restricción de entorno**: El archivo `routes/web.php` restringe su servicio a los entornos `local` y `testing`. En cualquier otro entorno o si la variable está deshabilitada, la ruta devuelve HTTP 404 Not Found.
- **Pantallas disponibles** (SPA modular en ES Modules vanilla y CSS sin dependencias de Node ni Vite):
  - **Acceso** (`auth`): inicio de sesión con correo y contraseña, y registro de nuevas cuentas consumiendo tokens de invitación válidos.
  - **Mi cuenta** (`account`): visualización de los datos del usuario autenticado (`/api/v1/auth/me`), botón de refresco y cierre de sesión.
  - **Mis aplicaciones** (`my-apps`): catálogo interactivo de aplicaciones disponibles para el usuario con activación y desactivación personal en tiempo real.
  - **Admin · Usuarios** (`admin-users`): listado paginado con filtros por estado (`active`, `disabled`, `deleted`), rol (`admin`, `user`) y búsqueda de texto; acciones inmediatas para deshabilitar, reactivar, cambiar rol, eliminar lógicamente y restaurar cuentas.
  - **Admin · Invitaciones** (`admin-invitations`): formulario de generación de invitaciones con visualización y copiado del token de 64 caracteres de un solo uso; listado paginado con filtros por estado (`pending`, `accepted`, `revoked`, `expired`) y revocación.
  - **Admin · Aplicaciones** (`admin-apps`): formulario de alta y edición de aplicaciones en catálogo (clave, nombre, URLs, estado, disponibilidad, obligatoriedad y JSON de configuración); listado paginado con filtros; y modal de gestión de accesos (`modal-app-users`) para buscar usuarios y conceder o revocar acceso explícito individual.
  - **Admin · Auditoría** (`admin-audit`): tabla paginada de eventos de seguridad inmutables con filtros por acción, tipo de actor, resultado y rango temporal UTC/local; modal de inspección detallada de metadatos higienizados (`modal-audit-detail`).
  - **Estado & Docs** (`status`): botón de diagnóstico de salud de servicios en tiempo real (`/api/v1/health`) y enlace directo a la documentación interactiva Swagger UI.
  - **Panel de depuración**: panel inferior desplegable que muestra el método, ruta, código de estado HTTP, duración y cuerpo de la última petición API ejecutada.
- **Alcance y propósito**: Es una herramienta exclusiva de desarrollo y soporte a la entrega; no sustituye al futuro CRM de administración ni a las interfaces de usuario definitivas de Flowt o Zenith.

## Diagnóstico y resolución de incidencias

- Comprobar estado y registros de contenedores:
  ```sh
  docker compose ps
  docker compose logs --tail=100 app web
  docker compose exec app php artisan route:list
  ```
- **Trampa conocida de `REDIS_HOST`**: Si `.env` define `REDIS_HOST` dos veces (por ejemplo, si se conserva el bloque por defecto de Laravel con `127.0.0.1` al final del archivo), el endpoint `/api/v1/health` devuelve 503 y las sesiones fallan en el contenedor. Debe quedar una única definición: `REDIS_HOST=redis`.
- No publicar logs sin revisar datos sensibles. Si el motor no responde, registrar el bloqueo; no fingir una ejecución correcta ni cambiar a SQLite, porque las migraciones usan tipos y restricciones SQL específicos de PostgreSQL.
