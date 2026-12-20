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
| Reverb WebSockets | 6001 (8080 dentro de Docker) |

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

### Pruebas en paralelo

La suite completa puede repartirse entre varios procesos. Cada proceso usa su propia base, `aether_backend_testing_test_N`, y su propio prefijo de RabbitMQ (`aether_testing_pN`, fijado en `tests/TestCase.php`), así que no se pisan entre sí:

```sh
docker compose exec app php artisan test --parallel --processes=12
```

- El usuario de pruebas no puede crear bases de datos (`NOCREATEDB`), así que las bases de cada proceso se crean de antemano con `docker/postgres/init-testing-parallel.sh`: 16 por defecto (`AETHER_TEST_DATABASES`), con los mismos permisos limitados que `aether_backend_testing`. En un volumen nuevo se ejecuta solo (montado como `21-testing-parallel.sh`); en uno existente:
  ```sh
  docker compose exec -T postgres sh < docker/postgres/init-testing-parallel.sh
  ```
- No pasar de 16 procesos sin crear antes más bases.
- `brianium/paratest` queda fijado en 7.26.0: la 7.26.1 y posteriores cambian un constructor que Pest 5.3.1 todavía no usa, y fallan al arrancar en paralelo. Revisarlo al actualizar Pest.
- Las pruebas que cambien `platform.events.prefix` deben partir de `config('platform.events.prefix')`, no de un literal, para conservar el prefijo del proceso.
- `phpunit.xml` fija `memory_limit` en 512M: con todos los módulos, un solo proceso supera los 128 MB por defecto.

## Comandos de calidad y verificación

```sh
docker compose exec app ./vendor/bin/pest
docker compose exec app php artisan test --parallel --processes=12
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

## Eventos, workers y tareas programadas

La arquitectura de mensajería asíncrona de Platform (Fase 5, ADR-0005) desacopla la emisión de eventos de negocio mediante el patrón Transactional Outbox y su posterior procesamiento fiable sobre RabbitMQ 3.13 con `php-amqplib`.

### Servicios de Docker Compose

Junto al contenedor `app`, el entorno local incorpora tres servicios adicionales que utilizan la misma imagen de ejecución:
- `outbox`: ejecuta el proceso en segundo plano de publicación de eventos pendientes (`php artisan aether:outbox:publish`).
- `consumers`: ejecuta el worker continuo de consumo de eventos de integración (`php artisan aether:events:consume`).
- `scheduler`: ejecuta las tareas de `routes/console.php` mediante `php artisan schedule:work` y tiene 90 segundos de gracia al parar. Los bloqueos de solapamiento caducan en 10 minutos para recordatorios push, 15 para el sondeo de Gmail, los recordatorios internos y la sincronización de suscripciones, y 30 para el resto. Los envíos push, el sondeo y la renovación de Gmail y la revisión con Gemini se ejecutan en segundo plano.

Los procesos `outbox` y `consumers` son de larga duración y cargan el código al arrancar: tras cambiar código PHP, la configuración o `.env`, hay que ejecutar `docker compose restart outbox consumers scheduler`.

Para monitorizar sus registros en tiempo real:
```sh
docker compose logs -f outbox consumers
```

### Comandos de consola de eventos y notificaciones

| Comando | Descripción |
| --- | --- |
| `php artisan aether:events:setup {--fresh}` | Declara el exchange de tipo topic (`{prefix}.events`), las colas de trabajo de cada consumidor, las colas de espera con TTL para reintentos y las colas de fallos (`dead`). Con `--fresh`, elimina previamente la topología existente (destruyendo los mensajes en cola). |
| `php artisan aether:outbox:publish {--once}` | Publica en RabbitMQ los eventos pendientes de la bandeja de salida (`outbox_messages`). Con `--once`, publica el lote disponible y finaliza; sin él, permanece en ejecución continua sondeando periódicamente la base de datos. |
| `php artisan aether:events:consume {consumer?*} {--once} {--max-messages=0} {--max-time=0}` | Consume los mensajes de los consumidores indicados (o de todos los registrados si se omite el argumento). Con `--once`, procesa los mensajes actualmente en cola y termina. Admite límites de mensajes y tiempo. |
| `php artisan aether:events:prune` | Tarea de mantenimiento que elimina eventos publicados (`outbox_messages`) y registros de consumo (`consumed_messages`) que superen la retención configurada (`platform.events.retention_days`). |
| `php artisan aether:notifications:prune` | Tarea de mantenimiento que elimina de la tabla `notifications` las notificaciones cuya fecha de expiración haya sido superada (`expires_at <= now()`). |

### Variables de entorno

El comportamiento del sistema de eventos se personaliza en `.env` mediante las siguientes variables:

| Variable | Descripción | Valor por defecto |
| --- | --- | --- |
| `AETHER_EVENTS_PREFIX` | Prefijo para los nombres de exchange y colas en RabbitMQ | `aether` |
| `AETHER_EVENTS_RETRY_DELAYS` | Lista separada por comas con los segundos de espera de cada reintento | `5,30,120` |
| `AETHER_EVENTS_RETENTION_DAYS` | Días de conservación de eventos publicados y registros de mensajes consumidos | `30` |
| `AETHER_OUTBOX_BATCH` | Número máximo de eventos procesados en cada lote de la bandeja de salida | `50` |
| `AETHER_OUTBOX_POLL_MS` | Milisegundos de espera entre ciclos de sondeo del publicador de outbox | `1000` |
| `RABBITMQ_HOST` | Host o nombre de servicio del broker AMQP | `rabbitmq` |
| `RABBITMQ_PORT` | Puerto de conexión AMQP | `5672` |
| `RABBITMQ_USER` | Usuario de autenticación en RabbitMQ | `guest` |
| `RABBITMQ_PASSWORD` | Contraseña de autenticación en RabbitMQ | `guest` |
| `RABBITMQ_VHOST` | Virtual host de RabbitMQ | `/` |
| `RABBITMQ_TIMEOUT` | Tiempo límite de conexión en segundos | `3` |
| `RABBITMQ_HEARTBEAT` | Segundos de intervalo de latido (0 = desactivado, adecuado para sondeo por lotes) | `0` |

> [!WARNING]
> Las colas de reintento en RabbitMQ se declaran con argumentos inmutables (`x-message-ttl`). Modificar los tiempos de reintento en `AETHER_EVENTS_RETRY_DELAYS` exige recrear la topología ejecutando:
> ```sh
> docker compose exec app php artisan aether:events:setup --fresh
> ```
> El modificador `--fresh` elimina las colas y sus mensajes asociados antes de volver a crearlas.

### Aislamiento en el entorno de pruebas

La suite de pruebas automatizadas ejecuta los tests contra un broker real utilizando de forma aislada el prefijo `aether_testing` (`config('platform.events.prefix')`) y una configuración de reintentos inmediata (`retry_delays` = `[0, 0]`, permitiendo hasta 3 entregas sin tiempos de espera). Esto garantiza que las pruebas nunca interactúan ni interfieren con las colas o mensajes del entorno de desarrollo local.

### Cómo añadir un evento y un consumidor nuevos

Para incorporar un nuevo evento de integración y su correspondiente consumidor en la plataforma:

1. **Emitir el evento con `RecordOutboxMessage` dentro de la transacción**:
   En la acción o caso de uso responsable de la mutación de dominio, inyectar `Platform\Events\Actions\RecordOutboxMessage` y registrar el evento dentro de la misma transacción PostgreSQL:
   ```php
   use Platform\Events\Actions\RecordOutboxMessage;

   DB::transaction(function () use ($recordOutboxMessage, $application, $user) {
       // 1. Mutación de negocio canónica en PostgreSQL
       // ...

       // 2. Registro del evento en la bandeja de salida
       $recordOutboxMessage->execute(
           eventName: 'platform.application.access_granted',
           eventVersion: 1,
           producer: 'platform',
           aggregateType: 'application',
           aggregateId: $application->id,
           payload: [
               'user_id' => $user->id,
               'application_id' => $application->id,
               'application_key' => $application->key,
           ],
           userId: $user->id,
       );
   });
   ```

2. **Crear la clase del consumidor**:
   Crear una clase que implemente `Platform\Events\Contracts\EventConsumer`. Su método `handle` aplica los efectos requeridos. Se invoca dentro de una transacción junto con la inserción en `consumed_messages`, por lo que si se lanza una excepción la operación completa revierte:
   ```php
   namespace Platform\Notifications\Consumers;

   use Platform\Events\Contracts\EventConsumer;
   use Platform\Events\Envelope;

   class NotificationsConsumer implements EventConsumer
   {
       public function handle(Envelope $envelope): void
       {
           match ($envelope->name) {
               'platform.application.access_granted' => $this->onAccessGranted($envelope),
               default => null,
           };
       }

       private function onAccessGranted(Envelope $envelope): void
       {
           // Aplicar el efecto secundario correspondiente
       }
   }
   ```

3. **Registrar el consumidor en `config/platform.php`**:
   Añadir el identificador del consumidor, su handler y la lista de eventos a los que se suscribe en el bloque `events.consumers`:
   ```php
   'consumers' => [
       'platform.notifications' => [
           'handler' => \Platform\Notifications\Consumers\NotificationsConsumer::class,
           'events' => [
               'platform.user.registered',
               'platform.application.access_granted',
           ],
       ],
   ],
   ```
   Finalmente, ejecutar `php artisan aether:events:setup` en el contenedor para declarar la nueva cola y sus vinculaciones de enrutamiento (*bindings*) en RabbitMQ.

## Tiempo real

El backend incorpora soporte de tiempo real mediante WebSockets sobre Laravel Reverb 1.12 (ADR-0013) para enviar avisos mínimos de cambio de recursos al frontend.

### Contenedor y servicio

En el entorno de desarrollo local, el servicio `reverb` de `docker-compose.yml` ejecuta el servidor oficial de WebSockets de Laravel mediante el comando:
```sh
php artisan reverb:start --host=0.0.0.0 --port=8080
```
- **Protocolo**: Pusher sobre WebSocket; el servidor escucha en el 8080 dentro de la red de Docker y se publica en el 6001 del equipo.
- **Conexión en desarrollo**: el navegador conecta directamente a `ws://localhost:6001`.
- **Producción**: el contenedor `reverb` solo está presente en el Compose de desarrollo (`docker-compose.yml`); su inclusión en `compose.prod.yml` queda pendiente hasta el despliegue público (Fase 6).

### Variables de entorno

La configuración en `.env` (a partir de `.env.example`) utiliza las siguientes variables:

| Variable | Descripción | Valor local por defecto |
| --- | --- | --- |
| `BROADCAST_CONNECTION` | Conexión de difusión activa | `reverb` |
| `REVERB_APP_ID` | Identificador de la aplicación en Reverb | `aether-local` |
| `REVERB_APP_KEY` | Clave pública de la aplicación para el protocolo Pusher | `aether-local-key` |
| `REVERB_APP_SECRET` | Secreto del servidor (nunca exponer en el frontend) | `cambiar-en-cada-entorno` |
| `REVERB_HOST` | Host para emisión desde los contenedores hacia Reverb | `reverb` |
| `REVERB_PORT` | Puerto de emisión interno en la red Docker | `8080` |
| `REVERB_SCHEME` | Esquema HTTP para la emisión interna | `http` |
| `REVERB_SERVER_HOST` | Host de escucha del servidor Reverb | `0.0.0.0` |
| `REVERB_SERVER_PORT` | Puerto de escucha del servidor Reverb | `8080` |
| `REVERB_ALLOWED_ORIGINS` | Hosts del navegador autorizados, sin puerto: Reverb compara solo el host del origen (separados por coma, nunca `*`) | `localhost,127.0.0.1` |

Los clientes no pueden emitir eventos entre sí (`accept_client_events_from = none`). Las credenciales de `.env.example` son únicamente para desarrollo local; en cada entorno se deben generar valores específicos.

### Comprobar el funcionamiento

Para verificar que el contenedor de WebSockets está levantado y escuchando correctamente:
```sh
docker compose logs reverb
```
O para seguir los registros en vivo:
```sh
docker compose logs -f reverb
```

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
  - **Admin · Eventos** (`admin-events`): resumen operativo del broker RabbitMQ y outbox, emisión de eventos de diagnóstico y consulta, reprocesamiento y descarte de mensajes en colas de fallos.
  - **Notificaciones** (`notifications`): bandeja de notificaciones internas del usuario con conteo de no leídas, marcado individual y masivo de lectura y borrado.
  - **Estado & Docs** (`status`): botón de diagnóstico de salud de servicios en tiempo real (`/api/v1/health`) y enlace directo a la documentación interactiva Swagger UI.
  - **Panel de depuración**: panel inferior desplegable que muestra el método, ruta, código de estado HTTP, duración y cuerpo de la última petición API ejecutada.
- **Alcance y propósito**: Es una herramienta exclusiva de desarrollo y soporte a la entrega; no sustituye al futuro CRM de administración ni a las interfaces de usuario definitivas de Flowt o Zenith.

## Integración continua

El repositorio automatiza la validación de cambios mediante GitHub Actions en `.github/workflows/ci.yml`. El flujo se dispara en cada pull request y push hacia la rama `main`, y se divide en dos trabajos concurrentes:

1. **Trabajo `calidad` (Calidad y pruebas)**:
   - Despliega servicios de soporte en contenedores: PostgreSQL 15.10 (base `aether_backend_testing`), Redis 7.4 y RabbitMQ 3.13.
   - Configura PHP 8.5 con extensiones requeridas (`pdo_pgsql`, `redis`, `sockets`, `pcntl`, etc.) y restaura la caché de Composer.
   - Instala dependencias con `composer install --no-interaction --prefer-dist`.
   - Inicializa `.env` a partir de `.env.example` y genera la clave de aplicación (`php artisan key:generate`).
   - Audita dependencias mediante `composer audit` (con `continue-on-error: true`).
   - Verifica el formato de código con Laravel Pint (`vendor/bin/pint --test`).
   - Ejecuta análisis estático con PHPStan (`vendor/bin/phpstan analyse --memory-limit=1G --no-progress`).
   - Ejecuta la suite de pruebas completa con Pest (`vendor/bin/pest`).

2. **Trabajo `imagenes` (Construcción y validación de imágenes)**:
   - Configura Docker Buildx con soporte de caché en GitHub Actions.
   - Construye la imagen de producción de la aplicación (`docker/prod/app/Dockerfile`).
   - Construye la imagen de producción del proxy Caddy (`docker/prod/caddy/Dockerfile`).
   - Valida la sintaxis e interpolación de variables de la configuración de Compose de producción:
     ```sh
     docker compose -f compose.prod.yml --env-file .env.production.example config --quiet
     ```

### Comandos locales equivalentes

Para reproducir localmente las comprobaciones ejecutadas en la integración continua:

```sh
# Calidad de código, análisis estático y pruebas en el contenedor local
docker compose exec app ./vendor/bin/pint --test
docker compose exec app ./vendor/bin/phpstan analyse --memory-limit=512M
docker compose exec app ./vendor/bin/pest
docker compose exec app composer audit

# Validación de la configuración de Compose para producción
docker compose -f compose.prod.yml --env-file .env.production.example config --quiet
```

## Ensayar producción en local

Es posible validar la configuración completa de producción (Caddy con HTTPS, cliente FastCGI, usuario sin privilegios, redes segmentadas y servicios de datos no expuestos) en la propia máquina de desarrollo sin alterar el entorno local estándar:

1. **Crear un fichero de entorno específico para el ensayo**:
   Copiar `.env.production.example` a un fichero aislado (p. ej. `.env.ensayo`) y configurar los valores de prueba local:
   ```env
   AETHER_DOMAIN=localhost
   AETHER_ACME_EMAIL=admin@localhost
   AETHER_HTTP_PORT=8080
   AETHER_HTTPS_PORT=8443
   AETHER_IMAGE=aether-backend
   AETHER_VERSION=ensayo
   APP_KEY=base64:claveGeneradaEnBase64De32Bytes===
   DB_PASSWORD=secreto-postgres-ensayo
   REDIS_PASSWORD=secreto-redis-ensayo
   RABBITMQ_PASSWORD=secreto-rabbitmq-ensayo
   BACKUP_AGE_RECIPIENT=age1clavepublicadeensayo0000000000000000000000000000000000000000
   ```
2. **Construir y arrancar con proyecto aislado (`-p aether-ensayo`) y `AETHER_ENV_FILE`**:
   ```sh
   # Construir imágenes de ensayo
   AETHER_ENV_FILE=.env.ensayo docker compose -p aether-ensayo -f compose.prod.yml --env-file .env.ensayo build

   # Arrancar servicios de persistencia primero
   AETHER_ENV_FILE=.env.ensayo docker compose -p aether-ensayo -f compose.prod.yml --env-file .env.ensayo up -d postgres redis rabbitmq

   # Arrancar app y ejecutar migraciones explícitas
   AETHER_ENV_FILE=.env.ensayo docker compose -p aether-ensayo -f compose.prod.yml --env-file .env.ensayo up -d app
   AETHER_ENV_FILE=.env.ensayo docker compose -p aether-ensayo -f compose.prod.yml --env-file .env.ensayo exec app php artisan migrate --force

   # Arrancar el resto de servicios (caddy, outbox, consumers, scheduler, backup)
   AETHER_ENV_FILE=.env.ensayo docker compose -p aether-ensayo -f compose.prod.yml --env-file .env.ensayo up -d
   ```
3. **Verificar el ensayo**:
   - Estado de los servicios:
     ```sh
     AETHER_ENV_FILE=.env.ensayo docker compose -p aether-ensayo -f compose.prod.yml --env-file .env.ensayo ps
     ```
   - Comprobación de salud sobre HTTPS (Caddy genera certificado interno para `localhost`; usar `-k` para omitir la validación de CA):
     ```sh
     curl -k -i https://localhost:8443/api/v1/health
     ```
   - Redirección automática de HTTP a HTTPS:
     ```sh
     curl -i http://localhost:8080/
     ```
4. **Desmontar y limpiar el ensayo**:
   Para detener los servicios y eliminar los volúmenes creados por el ensayo sin afectar a otros entornos:
   ```sh
   AETHER_ENV_FILE=.env.ensayo docker compose -p aether-ensayo -f compose.prod.yml --env-file .env.ensayo down -v
   ```

## Diagnóstico y resolución de incidencias

- Comprobar estado y registros de contenedores:
  ```sh
  docker compose ps
  docker compose logs --tail=100 app web
  docker compose exec app php artisan route:list
  ```
- **Trampa conocida de `REDIS_HOST`**: Si `.env` define `REDIS_HOST` dos veces (por ejemplo, si se conserva el bloque por defecto de Laravel con `127.0.0.1` al final del archivo), el endpoint `/api/v1/health` devuelve 503 y las sesiones fallan en el contenedor. Debe quedar una única definición: `REDIS_HOST=redis`.
- No publicar logs sin revisar datos sensibles. Si el motor no responde, registrar el bloqueo; no fingir una ejecución correcta ni cambiar a SQLite, porque las migraciones usan tipos y restricciones SQL específicos de PostgreSQL.
