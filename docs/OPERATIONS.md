# Operación y despliegue

Manual de operación y despliegue en producción para `aether-backend` en servidor doméstico. Basado en Docker Compose (`compose.prod.yml`), Caddy 2.8 como único punto de entrada público con terminación TLS/HTTPS, aislamiento estricto de los servicios de persistencia y copias de seguridad de PostgreSQL y `app_storage` cifradas con `age`.

## Arquitectura de producción

La infraestructura de producción se compone de 11 servicios orquestados en `compose.prod.yml`:

| Servicio | Imagen | Redes | Puertos host | Volúmenes | Función |
| --- | --- | --- | --- | --- | --- |
| `caddy` | `aether-caddy:${AETHER_VERSION:-latest}` | `edge`, `internal` | `${AETHER_HTTP_PORT:-80}:80`, `${AETHER_HTTPS_PORT:-443}:443` | `caddy_data:/data`, `caddy_config:/config` | Punto único de entrada público, terminación TLS/HTTPS con Let's Encrypt o ZeroSSL, cliente FastCGI hacia `app:9000`, proxy de websockets hacia `reverb:8080` (`/app/*`), servidor de estáticos y filtrado de cabeceras y logs. |
| `app` | `${AETHER_IMAGE:-aether-backend}:${AETHER_VERSION:-latest}` | `internal`, `egress` | Ninguno | `app_storage:/var/www/html/storage/app` | API backend Laravel en PHP 8.5-FPM (FastCGI en puerto interno 9000). Usuario `appuser` (UID 1000). |
| `outbox` | `${AETHER_IMAGE:-aether-backend}:${AETHER_VERSION:-latest}` | `internal`, `egress` | Ninguno | `app_storage:/var/www/html/storage/app` | Publicador continuo de eventos pendientes del Transactional Outbox (`php artisan aether:outbox:publish`). |
| `consumers` | `${AETHER_IMAGE:-aether-backend}:${AETHER_VERSION:-latest}` | `internal`, `egress` | Ninguno | `app_storage:/var/www/html/storage/app` | Worker continuo de consumo de eventos de integración (`php artisan aether:events:consume`). |
| `scheduler` | `${AETHER_IMAGE:-aether-backend}:${AETHER_VERSION:-latest}` | `internal`, `egress` | Ninguno | `app_storage:/var/www/html/storage/app` | Programador de tareas de Laravel (`php artisan schedule:work`), ejecuta purgas de eventos y notificaciones y la sincronización periódica de suscripciones de Flowt. |
| `mail-listener` | `${AETHER_IMAGE:-aether-backend}:${AETHER_VERSION:-latest}` | `internal`, `egress` | Ninguno | `app_storage:/var/www/html/storage/app` | Lector de avisos de Gmail por Pub/Sub pull (`php artisan flowt:mail:listen`). Sin suscripción configurada espera y queda el sondeo del `scheduler`. Gracia de parada de 10 minutos para terminar el correo en curso. |
| `push-alarms` | `${AETHER_IMAGE:-aether-backend}:${AETHER_VERSION:-latest}` | `internal`, `egress` | Ninguno | Ninguno | Avisos push de fin de descanso de Zenith (`php artisan zenith:push:rest-alarms`): revisa cada medio segundo las alarmas vencidas y las envía a los servicios push de los navegadores. Necesita las claves `ZENITH_VAPID_*`; sin ellas no envía nada. |
| `reverb` | `${AETHER_IMAGE:-aether-backend}:${AETHER_VERSION:-latest}` | `internal` | Ninguno | Ninguno | Servidor de websockets Laravel Reverb en el puerto interno 8080. Caddy le envía `/app/*` (conexión del navegador); la aplicación le publica eventos por la red interna. |
| `postgres` | `postgres:15.10-alpine` | `internal` | Ninguno | `postgres_data:/var/lib/postgresql/data` | Base de datos relacional principal (PostgreSQL 15.10). |
| `redis` | `redis:7.4-alpine` | `internal` | Ninguno | `redis_data:/data` | Almacén en memoria con persistencia AOF para sesiones y caché (`--requirepass`). |
| `rabbitmq` | `rabbitmq:3.13-alpine` | `internal` | Ninguno | `rabbitmq_data:/var/lib/rabbitmq` | Broker de mensajería AMQP para eventos de integración. Sin panel de gestión web. |
| `backup` | `aether-backup:${AETHER_VERSION:-latest}` | `internal`, `egress` solo con el Compose de copia externa | Ninguno | `backups:/backups`, `app_storage:/data/storage:ro` | Copias periódicas cifradas con `age` de PostgreSQL y los ficheros de `storage/app`. Cada copia tiene su `.sha256`. |

### Segmentación de redes

1. **`edge`** (driver `bridge`): Red puente pública. Conecta exclusivamente el proxy Caddy con el exterior a través de los puertos publicados en el host.
2. **`internal`** (driver `bridge`, `internal: true`): Red puente aislada y sin salida a Internet. No publica puertos en el host ni permite tráfico saliente. Conecta todos los servicios de datos (`postgres`, `redis`, `rabbitmq`), el servicio `backup`, el servidor FastCGI `app` y Caddy. Garantiza que los almacenes de persistencia no sean accesibles desde Internet ni desde la red doméstica.
3. **`egress`** (driver `bridge`): Red puente con acceso saliente a Internet. Conecta `app`, `outbox`, `consumers`, `scheduler`, `mail-listener` y `push-alarms` para posibilitar llamadas salientes hacia servicios externos (envío a Sentry, retorno de OAuth con Google), sin publicar ningún puerto hacia el host. `backup` se conecta solo al activar [la copia externa](#copia-externa-en-google-drive).

### Volúmenes y seguridad de contenedores

- Volúmenes con nombre persistentes: `postgres_data`, `redis_data`, `rabbitmq_data`, `caddy_data`, `caddy_config`, `backups` y `app_storage`.
- Todos los servicios definen `security_opt: ["no-new-privileges:true"]` para bloquear cualquier intento de elevación de privilegios.
- Todos los servicios aplican registro en formato `json-file` rotado (máximo 10 MB, hasta 5 archivos).

## Requisitos del servidor

Para desplegar en un servidor doméstico (sin asumir ningún proveedor comercial específico):

- **Sistema operativo y software**: Distribución Linux con Docker Engine (v24 o superior) y soporte para Compose v2 (`docker compose`).
- **Conectividad de red**:
  - Puertos 80 (HTTP) y 443 (HTTPS) alcanzables desde Internet. En una red doméstica residencial, requiere configurar la redirección de puertos (*port forwarding*) en el router hacia la dirección IP local del servidor, o bien establecer un túnel seguro (p. ej. Cloudflare Tunnel).
  - Un registro DNS (tipo A o CNAME) para el dominio público configurado (`api.ejemplo.com`) apuntando hacia la IP pública del servidor.
- **Almacenamiento**: Espacio suficiente en disco para imágenes Docker, volúmenes de datos (`postgres_data`, `redis_data`, `rabbitmq_data`) y el histórico de copias en el volumen `backups`.

## Primer despliegue

Procedimiento paso a paso para la primera puesta en marcha:

1. **Clonar el repositorio**:
   ```sh
   git clone <url-del-repositorio> aether-backend
   cd aether-backend
   ```

2. **Crear y rellenar `.env.production`**:
   ```sh
   cp .env.production.example .env.production
   ```
   Generar secretos seguros y rellenar las variables:
   - `APP_KEY`: generar una clave de 32 bytes en base64:
     ```sh
     docker run --rm php:8.5-alpine php -r 'echo "base64:".base64_encode(random_bytes(32)).PHP_EOL;'
     ```
     (o `php artisan key:generate --show` en un entorno local con PHP).
   - Contraseñas seguras: generar cadenas aleatorias de 32 bytes en base64:
     ```sh
     openssl rand -base64 32
     ```
     Asignar valores únicos e independientes a `DB_PASSWORD`, `REDIS_PASSWORD` y `RABBITMQ_PASSWORD`.
   - Dominio y certificados:
     ```env
     AETHER_DOMAIN=api.ejemplo.com
     AETHER_ACME_EMAIL=admin@ejemplo.com
     APP_URL=https://api.ejemplo.com
     ```
   - Dominios de sesión y CORS según el frontend:
     ```env
     SANCTUM_STATEFUL_DOMAINS=app.ejemplo.com
     CORS_ALLOWED_ORIGINS=https://app.ejemplo.com
     SESSION_DOMAIN=.ejemplo.com
     ```

3. **Generar el par de claves `age` en otro equipo**:
   > [!IMPORTANT]
   > El par de claves de cifrado debe generarse en un equipo independiente del servidor de producción, nunca en el propio servidor doméstico:
   ```sh
   age-keygen -o aether-backup.key
   ```
   - Guardar el archivo `aether-backup.key` (clave privada que comienza por `AGE-SECRET-KEY-1...`) fuera del servidor de producción en almacenamiento seguro.
   - Extraer la clave pública correspondiente (`age1...`):
     ```sh
     age-keygen -y aether-backup.key
     ```
   - Configurar **únicamente la clave pública** en la variable `BACKUP_AGE_RECIPIENT` de `.env.production`. La clave privada se monta temporalmente durante una restauración y se retira al terminar.

4. **Construir las imágenes Docker**:
   ```sh
   docker compose -f compose.prod.yml --env-file .env.production build
   ```

5. **Arrancar primero los servicios de persistencia**:
   ```sh
   docker compose -f compose.prod.yml --env-file .env.production up -d postgres redis rabbitmq
   ```
   Esperar a que alcancen estado saludable (`healthy`), verificándolo con:
   ```sh
   docker compose -f compose.prod.yml --env-file .env.production ps
   ```

6. **Arrancar `app` y ejecutar migraciones de base de datos**:
   ```sh
   docker compose -f compose.prod.yml --env-file .env.production up -d app
   docker compose -f compose.prod.yml --env-file .env.production exec app php artisan migrate --force
   ```
   > [!NOTE]
   > Las migraciones deben ejecutarse antes de que el proceso `outbox` arranque. Con la base de datos vacía, `outbox` falla al consultar `outbox_messages` y se reinicia en bucle hasta que las tablas existen.

7. **Arrancar el resto de servicios**:
   ```sh
   docker compose -f compose.prod.yml --env-file .env.production up -d
   ```

8. **Crear el primer administrador**:
   El alta se realiza mediante el flujo seguro de bootstrap de Platform (ADR-0002):
   - Generar una invitación de un solo uso vinculada al correo del administrador:
     ```sh
     docker compose -f compose.prod.yml --env-file .env.production exec app php artisan aether:invite admin@ejemplo.com
     ```
     El comando devuelve un token de 64 caracteres de un solo uso.
   - Completar el registro de la cuenta a través del endpoint público (o mediante el cliente web):
     ```sh
     curl -s -X POST https://api.ejemplo.com/api/v1/auth/register \
       -H "Content-Type: application/json" \
       -H "Accept: application/json" \
       -d '{"name": "Administrador", "email": "admin@ejemplo.com", "password": "ContraseñaSegura123!", "password_confirmation": "ContraseñaSegura123!", "invitation_token": "<TOKEN_DE_64_CARACTERES>"}'
     ```
   - Conceder el rol de administrador a la cuenta ya registrada y activa:
     ```sh
     docker compose -f compose.prod.yml --env-file .env.production exec app php artisan aether:admin:grant admin@ejemplo.com
     ```

9. **Comprobaciones posteriores**:
   - Comprobar que todos los contenedores están activos y saludables:
     ```sh
     docker compose -f compose.prod.yml --env-file .env.production ps
     ```
   - Comprobar conectividad y salud sobre HTTPS:
     ```sh
     curl -s -i https://api.ejemplo.com/api/v1/health
     ```
     Debe devolver HTTP 200 con `status: "ok"`, la versión desplegada y la cabecera `X-Correlation-Id`.
   - Comprobar redirección automática de HTTP a HTTPS:
     ```sh
     curl -s -I http://api.ejemplo.com/
     ```
     Debe responder HTTP 308 con redirección permanente hacia `https://api.ejemplo.com/`.
   - Comprobar que rutas sensibles y scripts PHP devuelven 404:
     ```sh
     curl -s -o /dev/null -w "%{http_code}\n" https://api.ejemplo.com/.env
     curl -s -o /dev/null -w "%{http_code}\n" https://api.ejemplo.com/.git/config
     curl -s -o /dev/null -w "%{http_code}\n" https://api.ejemplo.com/console
     curl -s -o /dev/null -w "%{http_code}\n" https://api.ejemplo.com/test.php
     ```
     Todas deben responder HTTP 404 Not Found.

## Publicar una versión

Procedimiento para desplegar una nueva versión del backend:

Si está activa la copia externa, añade `-f compose.prod.backup-remote.yml` después del fichero base en los comandos de Compose de esta sección, incluida la vuelta atrás.

1. Etiquetar la versión en el repositorio Git (p. ej. `git tag v1.0.1`).
2. Actualizar la variable `AETHER_VERSION` en `.env.production` (p. ej. `AETHER_VERSION=1.0.1`).
3. Construir las imágenes con la nueva etiqueta:
   ```sh
   docker compose -f compose.prod.yml --env-file .env.production build
   ```
4. Realizar una copia de seguridad manual previa:
   ```sh
   docker compose -f compose.prod.yml --env-file .env.production run --rm backup /usr/local/bin/backup.sh
   ```
5. Aplicar la nueva versión recreando los contenedores:
   ```sh
   docker compose -f compose.prod.yml --env-file .env.production up -d
   ```
6. Ejecutar migraciones si la versión introduce cambios de esquema:
   ```sh
   docker compose -f compose.prod.yml --env-file .env.production exec app php artisan migrate --force
   ```
7. Verificar la salud y versión desplegada:
   ```sh
   curl -s https://api.ejemplo.com/api/v1/health
   ```
   Confirmar que `status` es `"ok"` y `version` refleja `"1.0.1"`.

### Vuelta atrás (Rollback)

Si la nueva versión presenta fallos críticos en producción:

1. Restablecer la variable `AETHER_VERSION` en `.env.production` a la versión anterior (p. ej. `1.0.0`).
2. Recrear los contenedores con la versión previa:
   ```sh
   docker compose -f compose.prod.yml --env-file .env.production up -d
   ```
> [!WARNING]
> Las migraciones de base de datos no se deshacen automáticamente al cambiar la versión de la imagen Docker. Si la versión fallida aplicó migraciones incompatibles hacia atrás, volver a la imagen anterior provocará errores. En tal caso, debe aplicarse un parche de avance (*roll-forward*) o restaurar la copia de seguridad previa al despliegue siguiendo el procedimiento de restauración.

## Copias de seguridad

- **Qué se copia**:
  - El volcado de PostgreSQL con `pg_dump --format=custom --no-owner --no-privileges` y, si `app_storage` contiene ficheros, un archivo tar del volumen. Ambos se cifran en streaming con `age` y se publican como `aether-<TIMESTAMP>.dump.age` y `aether-<TIMESTAMP>.files.tar.age`, cada uno con su `.sha256`.
  - Si falla la copia de ficheros, el servicio conserva el volcado, aplica la retención local e intenta subir el volcado si la copia externa está activa. La ejecución termina con error.
- **Qué no se copia y por qué**:
  - Redis: Contiene datos volátiles de caché y sesiones web efímeras. No almacena datos canónicos de dominio; ante una pérdida, las sesiones simplemente expiran y se regeneran en el próximo inicio de sesión.
  - RabbitMQ: Broker de eventos en tránsito. Todos los eventos de integración se persisten previamente en PostgreSQL mediante el Transactional Outbox (`outbox_messages`). Ante una recuperación, la topología de colas se redeclara con `php artisan aether:events:setup` y el worker `outbox` republica los eventos pendientes desde la base de datos restaurada.
- **Frecuencia y retención por defecto**:
  - Frecuencia: Cada 24 horas (`BACKUP_INTERVAL_HOURS=24`), ejecutando una copia automática al iniciar el contenedor.
  - Retención: 14 días (`BACKUP_RETENTION_DAYS=14`).
  - La retención local conserva por separado el último volcado y el último archivo de ficheros no vacíos, aunque superen el límite de antigüedad.
- **Cifrado con `age` y custodia de la clave privada**:
  - El script valida que `BACKUP_AGE_RECIPIENT` empiece por `age1`; se niega a escribir volcados sin cifrar.
  - El servidor de producción solo conoce la clave pública para cifrar. La clave privada se custodia fuera del servidor. Una intrusión en la máquina no permite al atacante descifrar los respaldos históricos.
- **Ubicación y copia fuera del servidor**:
  - Las copias locales residen en el volumen Docker con nombre `backups` (`/backups`).
  - [La copia externa opcional en Google Drive](#copia-externa-en-google-drive) protege ante la pérdida del servidor o del volumen local.
- **Objetivos iniciales propuestos (a confirmar por el propietario)**:
  - RPO (Recovery Point Objective): Pérdida máxima de datos de 24 horas.
  - RTO (Recovery Time Objective): Recuperación operativa en menos de 1 hora.

## Restauración

> [!CAUTION]
> Nunca ejecute una restauración directamente sobre la base de producción sin haber validado previamente el volcado en una base de datos separada.

La restauración de PostgreSQL se aplica en una sola transacción. Si la base de destino ya existe, su contenido se sustituye por el de la copia.

Para recuperar la base de datos y los ficheros juntos, elige el mismo timestamp para ambos. Mantén detenidos los servicios de aplicación hasta terminar las dos restauraciones. Si el volcado procede de Drive, añade `-v /ruta/segura/descarga:/backups:ro` al comando `docker compose run`. Deja el volcado y su suma juntos y legibles por el UID 1000.

### Paso 1: Ensayo en base de datos separada

1. Localizar el fichero de volcado a restaurar (p. ej. `aether-20261012T220000Z.dump.age`).
2. Montar temporalmente la clave privada `aether-backup.key` en modo solo lectura (`:ro`) y ejecutar `restore.sh` indicando una base destino de pruebas (p. ej. `aether_restore_test`):
   ```sh
   docker compose -f compose.prod.yml --env-file .env.production run --rm \
     -v /ruta/segura/aether-backup.key:/keys/backup.key:ro \
     -e BACKUP_AGE_IDENTITY_FILE=/keys/backup.key \
     backup /usr/local/bin/restore.sh /backups/aether-20261012T220000Z.dump.age aether_restore_test
   ```
3. El script ejecuta las siguientes comprobaciones y emite un informe:
   - Comprobación de la suma SHA256 contra el archivo `.sha256`.
   - Creación automática de la base de datos destino si no existe (`createdb`).
   - Descifrado en streaming con `age` y restauración con `pg_restore` (abortando ante cualquier error).
   - Recuento de tablas restauradas.
   - Recuentos de filas en tablas maestras: `users`, `audit_entries`, `outbox_messages`, `notifications`.
   - Nombre de la última migración aplicada en `migrations`.
4. Una vez verificados los recuentos, eliminar la base de datos de prueba:
   ```sh
   docker compose -f compose.prod.yml --env-file .env.production exec postgres sh -c 'dropdb -U "$POSTGRES_USER" aether_restore_test'
   ```

### Paso 2: Sustitución de la base de datos de producción

Si se confirma la necesidad de restaurar sobre la base de producción:

1. Detener los servicios que escriben en la base de datos para garantizar consistencia transaccional:
   ```sh
   docker compose -f compose.prod.yml --env-file .env.production stop app outbox consumers scheduler mail-listener push-alarms
   ```

2. Ejecutar `restore.sh` sobre la base de producción (`aether_backend`) pasando obligatoriamente el indicador de seguridad `--force-overwrite-production`:
   ```sh
   docker compose -f compose.prod.yml --env-file .env.production run --rm \
     -v /ruta/segura/aether-backup.key:/keys/backup.key:ro \
     -e BACKUP_AGE_IDENTITY_FILE=/keys/backup.key \
     backup /usr/local/bin/restore.sh /backups/aether-20261012T220000Z.dump.age aether_backend --force-overwrite-production
   ```
   > [!NOTE]
   > `restore.sh` rechaza la operación si el destino coincide con `PGDATABASE` salvo que se pase explícitamente el flag `--force-overwrite-production`.

3. Retirar del servidor la clave privada utilizada durante la operación.

4. Reiniciar los servicios detenidos:
   ```sh
   docker compose -f compose.prod.yml --env-file .env.production start app outbox consumers scheduler mail-listener push-alarms
   ```

5. Comprobar la disponibilidad y salud del sistema:
   ```sh
   curl -s https://api.ejemplo.com/api/v1/health
   ```

### Restaurar los ficheros de `app_storage`

1. Elige un nombre exacto de copia y reúne el `.files.tar.age` y su `.sha256`. Si proceden de Drive, descárgalos juntos en un directorio legible por el UID 1000. Prepara la clave privada en un soporte temporal, legible por ese mismo UID.
2. Desde el directorio del proyecto desplegado, obtén los nombres reales de los volúmenes y la imagen local de `backup`. Detén los servicios que escriben en el volumen y la copia periódica antes de extraer.
   ```sh
   prod_compose() {
     docker compose -f compose.prod.yml --env-file .env.production "$@"
   }
   app_id="$(prod_compose ps --all -q app)"
   backup_id="$(prod_compose ps --all -q backup)"
   storage_volume="$(docker inspect --format '{{range .Mounts}}{{if eq .Destination "/var/www/html/storage/app"}}{{.Name}}{{end}}{{end}}' "$app_id")"
   backups_volume="$(docker inspect --format '{{range .Mounts}}{{if eq .Destination "/backups"}}{{.Name}}{{end}}{{end}}' "$backup_id")"
   backup_image="$(docker inspect --format '{{.Image}}' "$backup_id")"
   prod_compose stop app outbox consumers scheduler mail-listener backup
   ```
3. Ejecuta un contenedor puntual con la imagen local y el UID/GID 1000. Para una copia descargada, sustituye el montaje de `$backups_volume` por `/ruta/segura/descarga:/backups:ro`. Usa el nombre exacto elegido.
   ```sh
   copy_name=aether-20261012T220000Z.files.tar.age
   docker run --rm --pull never --network none --user 1000:1000 \
     --volume "${backups_volume:?}:/backups:ro" \
     --volume "${storage_volume:?}:/data/storage:rw" \
     --volume /ruta/segura/aether-backup.key:/keys/backup.key:ro \
     "$backup_image" sh -euc '
       set -o pipefail
       cd /backups
       sha256sum -c "$1.sha256"
       age -d -i /keys/backup.key "$1" > /dev/null
       age -d -i /keys/backup.key "$1" | tar -xf - -C /data/storage
     ' sh "$copy_name"
   ```
   La extracción sobrescribe los ficheros con el mismo nombre y conserva los que están fuera del tar. Si el comando falla, mantén los servicios detenidos hasta completar la recuperación.
4. Comprueba los ficheros restaurados, retira la clave privada y arranca los servicios que estaban activos antes de la restauración.
   ```sh
   prod_compose start app outbox consumers scheduler mail-listener backup
   ```

## Observabilidad

- **Logs de contenedores**:
  - Consulta de registros en tiempo real:
    ```sh
    docker compose -f compose.prod.yml --env-file .env.production logs -f app caddy outbox consumers scheduler
    ```
  - Caddy emite logs de acceso por `stdout` en formato JSON estructurado con filtros de privacidad: suprime cabeceras `Cookie`, `Set-Cookie`, `Authorization`, `X-XSRF-TOKEN` y elimina cadenas de consulta (`query string`) de las URIs.
  - PHP-FPM y Laravel escriben logs por `stderr` en formato texto o JSON según `LOG_CHANNEL=stderr`.
- **Identificador de correlación (`X-Correlation-Id`)**:
  - Middleware `AssignCorrelationId`: Asigna un UUID a cada petición o valida el UUID entrante en la cabecera `X-Correlation-Id`.
  - Se propaga a las cabeceras de respuesta HTTP, al contexto de logs (`Context::get('correlation_id')`), al sobre de eventos outbox (`Envelope::$correlationId`) y a las etiquetas de Sentry (`correlation_id`). Permite rastrear una petición de punta a punta entre frontend, proxy, backend y workers asíncronos.
- **Sentry (opcional y filtrado)**:
  - Se activa configurando `SENTRY_LARAVEL_DSN`. Si está vacío, Sentry permanece desactivado y no genera llamadas de red.
  - El filtro `SentryScrubber` higieniza todos los envíos antes de transmitirlos:
    - Conserva únicamente cabeceras seguras (`accept`, `content-type`, `content-length`, `user-agent`, `x-correlation-id`).
    - Elimina la cadena de consulta de las URLs.
    - Anonimiza los datos de usuario (elimina correo, nombre, IP y segmentos, conservando únicamente el ID interno).
    - Enmascara correos y tokens/hashes con `[filtrado]` en mensajes y trazas (conservando UUIDs).
    - Elimina variables locales en los frames de la pila (`setVars([])`).
    - Desactiva el envío de bindings SQL (`sql_bindings = false`) y datos contextuales libres (`setExtra([])`).
- **Endpoint de salud (`GET /api/v1/health`)**:
  - Comprueba conectividad real con PostgreSQL, Redis y RabbitMQ.
  - Devuelve HTTP 200 con `status: "ok"` y la versión del backend (`version: "1.0.0"`), o HTTP 503 con `status: "error"`.
  - Es público y no filtra excepciones ni detalles internos (hosts, credenciales) al cliente.

## Registro de ensayos

Hechos comprobados por el coordinador el 2026-10-12 en un ensayo local (proyecto Compose `aether-ensayo`, dominio `localhost`, puertos 8080 y 8443):

| Aspecto evaluado | Procedimiento del ensayo | Resultado verificado (2026-10-12) |
| --- | --- | --- |
| Construcción de imágenes | `docker compose ... build` para `app`, `caddy`, `backup` | Las tres imágenes construyen correctamente. La imagen de `app` pesa unos 340 MB, corre como usuario sin privilegios `appuser` (UID 1000) y no contiene tests, documentación, archivos `.env` ni la consola de pruebas (`/console`). |
| Exposición de puertos y proxy | `docker compose up -d` en puertos 8080 y 8443 | Solo Caddy publica puertos en el host. La redirección de HTTP a HTTPS opera correctamente. |
| Bloqueo de rutas y dotfiles | Peticiones a `/.env`, `/.git/config`, `/console`, scripts `*.php` distintos de `index.php` | Todas responden HTTP 404 Not Found. |
| Migraciones y Outbox | Arranque con base de datos vacía | Hay que ejecutar las migraciones antes de que el proceso `outbox` quede estable: con la base vacía se reinicia hasta que existen las tablas en PostgreSQL. |
| Autenticación y flujos | Registro, inicio de sesión y eventos sobre HTTPS | Registro con invitación, inicio de sesión con cookies `Secure`, evento de prueba y su notificación funcionan sobre HTTPS; `GET /api/v1/health` devuelve la versión desplegada y la cabecera `X-Correlation-Id`. |
| Copias de seguridad y restauración | Ejecución de `backup.sh` y `restore.sh` | El servicio `backup` hace una copia cifrada al arrancar. Restauración ensayada en una base separada con recuentos idénticos a los del origen (10 cuentas, 49 entradas de auditoría, 18 tablas); se niega a escribir sin clave pública, a restaurar sobre la base de producción sin el argumento explícito y a usar una copia cuya suma no coincide. |
| Despliegue y reversión | Ciclo de release y rollback de versión | Despliegue de una versión nueva (cambiar `AETHER_VERSION`, `build`, `up -d`, `migrate --force`) en unos 20 segundos, y vuelta atrás a la versión anterior volviendo a `up -d` con el `AETHER_VERSION` previo. `outbox` y `consumers` paran en 1 segundo con código 0 al recibir SIGTERM. |
| Privacidad de logs | Inspección de registros de acceso de Caddy | El log de acceso de Caddy no contiene cookies, cabeceras de sesión ni la cadena de consulta. |

### No verificado todavía

Los siguientes aspectos no han sido verificados todavía y dependen de que el propietario tome las decisiones correspondientes:
- Certificado público real de Let's Encrypt con un dominio propio.
- Exposición a Internet desde la red doméstica.
- Envío real a Sentry (no hay DSN configurado).
- Copia a un destino externo fuera del servidor.

Dependen de que el propietario decida servidor, dominio y destino de las copias.

## Vigilancia operativa de eventos y workers (Fase 5)

La introducción de la mensajería asíncrona y el Transactional Outbox (Fase 5, ADR-0005) establece componentes en segundo plano que el equipo de operación debe supervisar activamente. En esta fase no existe todavía monitorización ni alertado automático configurado; la vigilancia se realiza mediante inspección periódica de procesos, consultas a los endpoints de administración y el panel del broker:

- **Procesos en ejecución continua**: Comprobar que los workers y servicios en segundo plano se encuentran en marcha y sin reinicios inesperados:
  - Proceso de publicación de outbox: `outbox` (`php artisan aether:outbox:publish`).
  - Proceso de consumo de eventos: `consumers` (`php artisan aether:events:consume`).
  - Proceso planificador de tareas: `scheduler` (`php artisan schedule:work`).
  - Comprobación manual mediante `docker compose ps` e inspección de registros con `docker compose logs -f outbox consumers`.
- **Eventos en estado `retrying` en la bandeja de salida**: Supervisar la existencia de eventos en estado de reintento (`status = 'retrying'`) en la tabla `outbox_messages` mediante `GET /api/v1/admin/events/summary` y `GET /api/v1/admin/events/outbox?status=retrying`. Un incremento continuado de mensajes en `retrying` o del contador `attempts` con `last_error` no nulo evidencia indisponibilidad, saturación o problemas de red hacia el broker RabbitMQ.
- **Mensajes en colas de fallos (*dead-letter queues*)**: Vigilar la aparición de mensajes en las colas de fallos duraderas de RabbitMQ (`{prefix}.{consumer}.dead`). Su presencia indica que un consumidor ha agotado todos los reintentos tras errores de procesamiento no recuperables. La supervisión se efectúa mediante `GET /api/v1/admin/events/summary`, `GET /api/v1/admin/events/failed?consumer=...` o en el panel de RabbitMQ (`http://localhost:15672`).
- **Tareas periódicas de mantenimiento**: Supervisar que el scheduler ejecuta las tareas programadas en `routes/console.php`:
  - `aether:events:prune`: limpieza diaria a las 03:00 UTC (`dailyAt('03:00')->withoutOverlapping()`) de eventos ya publicados y registros de mensajes consumidos.
  - `aether:notifications:prune`: purga diaria a las 03:10 UTC (`dailyAt('03:10')->withoutOverlapping()`) de notificaciones internas caducadas.
  - `flowt:subscriptions:sync`: sincronización cada 15 minutos (`everyFifteenMinutes()->withoutOverlapping()`) para recalcular la cartera de suscripciones de cada cuenta cuando las bajas programadas se hacen efectivas con el cambio de día local en su zona horaria (omite cuentas con borrado lógico).
  - `flowt:mail:sync`: sincronización cada 5 minutos (`everyFiveMinutes()->withoutOverlapping()`) que lista mensajes nuevos en Gmail (solo lectura) para las cuentas con lectura automática activada, extrae movimientos con Gemini y contabiliza los claros o envía los dudosos a revisión.
  - `flowt:mail:prune`: limpieza diaria a las 03:20 UTC (`dailyAt('03:20')->withoutOverlapping()`) que vacía `body = null` en `flowt_bank_emails` una vez superados los `retention_days` de cada usuario (por defecto 90 días), conservando la fila del correo y los recibos en `flowt_mail_movements`.

## Corte desde Firebase

Importación dry-run, conciliación aceptada, respaldo, ventana de corte, prevención de doble escritura, recorrido frontend y plan de vuelta. Conservar fuente inmutable. Flowt antes de Zenith. El desarrollo y corte de cada frontend requieren una tarea propia.

### Importador de Flowt (`flowt:import`)

Comando Artisan para importar y conciliar los datos de Flowt a partir de un fichero JSON exportado previamente desde Firestore mediante `tools/flowt-export/export.mjs`, sin conexión directa del backend a Firebase:

```sh
docker compose -f compose.prod.yml --env-file .env.production exec app \
  php artisan flowt:import <fichero.json> --user=<correo> [--dry-run] [--prune] [--adjust] [--report=<informe.json>]
```

El comando es repetible e idempotente, admite simulación reversible (`--dry-run`), depuración de entidades eliminadas (`--prune`), ajustes contables automáticos (`--adjust`) y generación de informes JSON (`--report`). El procedimiento operativo paso a paso, la sintaxis detallada de opciones, códigos de salida y resolución de incidencias se detallan en la [Guía de importación de Flowt](flowt/importacion.md).

### Importador de Zenith (entrega 8.4)

El comando `zenith:import` permite importar y sincronizar de forma repetible los datos de ZenithFit a partir de una exportación JSON generada previamente con `tools/zenith-export/export.mjs`:

```bash
docker compose exec app php artisan zenith:import /ruta/export.json --user=usuario@ejemplo.com --weight-unit=kg [opciones]
```

Admite `--dry-run` para simulación, `--prune` para podar entidades desaparecidas y `--report=/ruta/informe.json` para volcar el informe en JSON. La guía completa paso a paso, los requisitos, el formato del fichero, los códigos de salida y la lectura de incidencias se detallan en [guía de importación de Zenith](zenith/importacion.md).

### Correos bancarios de Flowt (entrega 7.5a)

Comandos Artisan para sincronizar correos bancarios desde Gmail y vaciar cuerpos caducados (programados en `routes/console.php` cada 5 minutos y a diario a las `03:20`, respectivamente, y ejecutables manualmente en el contenedor `app`):

```bash
docker compose exec app php artisan flowt:mail:sync [--user=<uuid>]
docker compose exec app php artisan flowt:mail:prune
```

El detalle del flujo OAuth de solo lectura, variables `FLOWT_GMAIL_REDIRECT_URI` y `FLOWT_GMAIL_RETURN_URL`, requisitos en Google Cloud y resolución de fallos se documenta en la [guía de correos bancarios de Flowt](flowt/correos-bancarios.md).


## Copia externa en Google Drive

El servicio `backup` puede subir cada copia (ya cifrada con `age`) a Google Drive con `rclone`. Google no puede leerlas; la clave privada `age` debe guardarse **fuera del VPS**.

1. En Google Cloud, activa **Google Drive API** para tu proyecto. Configura la pantalla de consentimiento como externa, añade únicamente `https://www.googleapis.com/auth/drive.file` y publica la app en «En producción» para evitar el vencimiento a los siete días de las apps en pruebas. Crea un cliente OAuth de tipo «Aplicación de escritorio».
2. En un equipo con navegador, ejecuta `rclone config` y crea un remoto llamado `gdrive` de tipo Google Drive con el ID y el secreto de ese cliente. En la pregunta `scope`, elige explícitamente **`drive.file`** («Access to files created by rclone only»). Completa la autorización en el navegador y copia el JSON completo del campo `token` de la sección `[gdrive]` del archivo de configuración. Si ya autorizaste un token con un alcance mayor, revoca el acceso de la app en tu cuenta de Google y genera uno nuevo con este procedimiento.
3. En el servidor, crea `.env.backup` con permisos `0600` desde la plantilla y rellénalo. Si las variables `BACKUP_GDRIVE_*` o `BACKUP_REMOTE*` estaban en `.env.production`, retíralas de ese fichero. Recrea los servicios de aplicación que lo cargaban para eliminar esas variables de sus contenedores.
   ```sh
   test -e .env.backup || install -m 600 .env.backup.example .env.backup
   chmod 600 .env.backup
   ```
   ```env
   BACKUP_REMOTE=gdrive:Aether/copias
   BACKUP_REMOTE_RETENTION_DAYS=60
   BACKUP_GDRIVE_CLIENT_ID=<client_id>
   BACKUP_GDRIVE_CLIENT_SECRET=<client_secret>
   BACKUP_GDRIVE_TOKEN='<JSON del paso 2>'
   ```
4. Aplica el Compose adicional. Solo el servicio `backup` carga `.env.backup` y se conecta a `egress` para la copia externa. El servicio hace una copia al arrancar.
   ```sh
   backup_compose() {
     docker compose -f compose.prod.yml -f compose.prod.backup-remote.yml --env-file .env.production "$@"
   }
   backup_compose up -d --build backup
   backup_compose logs -f backup
   ```
   Comprueba que se registra «Copia subida a gdrive:Aether/copias.» y que aparecen los ficheros y sus sumas en Drive. Para forzar otra copia tras terminar la inicial, usa `backup_compose exec backup backup.sh`. Para volver a las copias solo locales, ejecuta `docker compose -f compose.prod.yml --env-file .env.production up -d --force-recreate backup`.

El alcance `drive.file` limita el acceso a los ficheros creados con la app o autorizados expresamente para ella. La retención remota se aplica solo a la carpeta configurada y solo a los tipos cuya copia y suma se subieron en el lote. Por defecto elimina las copias de más de 60 días (`0` desactiva la purga) y en el remoto `gdrive` las elimina definitivamente. Los demás remotos usan la política de borrado de su backend.

Si la subida falla o agota el tiempo, las copias locales se conservan y no se ejecuta la retención remota en ese intento. El lote puede dejar ficheros sueltos en destino. Para recuperar desde Drive, elige una copia con su `.sha256` del mismo nombre y sigue el [procedimiento de restauración](#restauración), que verifica la suma antes de restaurar.
