# Seguridad del backend

Requisitos derivados de [PROJECT.md](../PROJECT.md). Son criterios de implementación; su presencia aquí no implica que estén completados. Ver [STATUS.md](../STATUS.md).

## Identity y admisión

- Registro cerrado: una identidad de Google tampoco evita la invitación/autorización administrativa.
- Contraseña con hash del framework. Tokens de invitación almacenados como hash, caducidad, uso único y consumo atómico con registro.
- Respuestas públicas sin enumeración de cuentas. Rate limiting en login, registro, invitaciones y recuperación.
- Rotar sesión al autenticar e invalidar al salir. Deshabilitar/borrar una cuenta debe bloquear también sesiones ya abiertas mediante el incremento de `session_version`.
- Restaurar una cuenta eliminada la sitúa en estado `disabled` e invalida sesiones anteriores; requiere habilitación explícita para volver a operar (ADR-0002).
- Verificar explícitamente la identidad externa; no unir cuentas por coincidencia de correo sin un flujo seguro de vinculación.
- Bootstrap del primer administrador sin identidades personales codificadas: flujo explícito mediante invitación (`aether:invite`), registro estándar y concesión de rol (`aether:admin:grant`), sin crear cuentas ni manipular contraseñas por consola (ADR-0002).
- Protección del último administrador: invariante protegido en API y consola mediante bloqueo pesimista en PostgreSQL (`FOR UPDATE`); ninguna operación puede dejar el sistema sin al menos un administrador activo y no eliminado (responde HTTP 409 o fallo en consola).

### Seguridad del flujo OAuth (Google)

El flujo de autenticación federada con Google (`laravel/socialite`, Fase 4, ADR-0004) cubre explícitamente los siguientes vectores de riesgo:
- **Protección contra falsificación de peticiones (`state`)**: Al iniciar la redirección (`/api/v1/auth/google/redirect`), se genera un parámetro criptográfico `state` que se vincula a la sesión. El callback (`/api/v1/auth/google/callback`) valida estrictamente dicho valor; cualquier discrepancia, reutilización o ausencia de `state` aborta la operación redirigiendo con `code=provider_error` sin consumir datos ni iniciar sesión.
- **Prevención de redirección abierta (*open redirect*)**: La redirección posterior al callback de Google no admite URLs arbitrarias enviadas por el cliente. El destino final es estrictamente fijo y determinado por el servidor mediante `config('platform.auth.google_return_url')` (por defecto `/console`), añadiendo únicamente parámetros de estado (`?google=ok&action=...` o `?google=error&code=...`). Nunca se transmiten datos de usuario ni tokens a través de parámetros de URL.
- **Prevención de secuestro de cuenta (*account takeover*)**:
  - Mapeo unívoco por identificador inmutable: Las cuentas se vinculan únicamente a través del claim `sub` (`provider_subject`) del proveedor OpenID Connect, nunca por la dirección de correo electrónico.
  - Prohibición de vinculación automática: El sistema **nunca** asocia una cuenta existente a una identidad de Google por coincidencia de correo. La vinculación (`intent=link`) exige una sesión activa previa y una acción deliberada del usuario.
  - Verificación obligatoria de correo en el proveedor: Se exige que Google certifique el correo como verificado (`email_verified = true`). Cualquier respuesta con correo no verificado se rechaza de inmediato con `code=email_not_verified`.
- **Prevención de enumeración de usuarios**: Ante un intento de inicio de sesión con una identidad de Google no vinculada o asociada a una cuenta no activa (`disabled` o `deleted`), la respuesta devuelve siempre el mismo código genérico `code=not_allowed`, impidiendo deducir si una cuenta o correo existe en la plataforma. De igual modo, en `intent=register`, un fallo de invitación o un correo ya registrado devuelven indistintamente `code=not_allowed`.
- **Admisión cerrada ineludible y protección del token de invitación**: Una identidad de Google no evade el sistema de invitaciones. El registro federado (`intent=register`) requiere un token de invitación válido para la dirección devuelta por Google, el cual se valida y consume de forma atómica en la misma transacción en que se crea la cuenta. El token de invitación **nunca viaja en una URL** ni como parámetro de consulta: se envía previamente mediante `POST /api/v1/auth/google/invitation` en el cuerpo de la petición y se guarda en la sesión del servidor para la subsiguiente redirección (`GET /api/v1/auth/google/redirect?intent=register`). Esto evita la filtración del secreto a través del historial de navegación, cabeceras `Referer`, registros de acceso (*access logs*) de proxies y balanceadores, o enlaces compartidos involuntariamente. Si la petición de redirección recibe `invitation_token` en la query string, es rechazada de inmediato con HTTP 422. Asimismo, `POST /api/v1/auth/google/invitation` responde siempre HTTP 204 sin revelar si la invitación existe o es válida, evitando la enumeración de invitaciones.

### Política de credenciales y gestión de sesiones (Fase 4, ADR-0004)

- **Complejidad y almacenamiento de contraseñas**: Longitud mínima de 12 caracteres y máxima de 255. Las contraseñas no pueden contener el byte nulo (`\0`) (HTTP 422). Almacenadas exclusivamente mediante los algoritmos de hash seguros del framework (Bcrypt con factor de coste adecuado).
- **Cuentas federadas**: Cuentas registradas con Google se inicializan sin contraseña local (`has_password: false`). Pueden fijar una contraseña en cualquier momento mediante `PUT /api/v1/account/password` sin requerir contraseña previa.
- **Modificación de contraseña**: Si la cuenta ya tiene contraseña, se exige la contraseña actual (`current_password`) y se valida que la nueva contraseña difiera de la anterior. Cambiar la contraseña anula de forma inmediata cualquier token de restablecimiento pendiente de esa cuenta en `password_reset_tokens`.
- **Prevención de pérdida de acceso**: Se bloquea la desvinculación de Google (`DELETE /api/v1/account/identities/google` responde HTTP 409 Conflict) si la cuenta no cuenta con contraseña local, evitando dejar al usuario sin ningún mecanismo de autenticación disponible.
- **Restablecimiento administrativo de contraseña**:
  - Al no enviar correos automáticos (ADR-0001), los restablecimientos son emitidos por un administrador con permiso `platform.admin` (`POST /api/v1/admin/users/{user}/password-reset`), generando un token de 64 caracteres de un solo uso.
  - En la base de datos (`password_reset_tokens`) solo se almacena el hash SHA-256 del token.
  - Caducidad configurable (`platform.auth.password_reset_ttl_minutes`, por defecto 60 minutos); emitir un nuevo token invalida cualquier token previo.
  - Consumo público en `POST /api/v1/auth/password/reset`: valida token y correo, consume el token, actualiza la contraseña y cierra todas las sesiones. Ante cualquier token inválido, expirado, correo inexistente o cuenta no activa, responde con el mismo error de validación genérico en `token` para prevenir la enumeración de usuarios.
- **Revocación de sesiones concurrentes y control bajo bloqueo**: Todo cambio de contraseña, restablecimiento administrativo o revocación explícita (`POST /api/v1/account/sessions/revoke-others`) incrementa `session_version` en base de datos, invalidando de manera instantánea cualquier otra sesión abierta en otros dispositivos o navegadores. Una sesión revocada no puede conservarse ni mantenerse activa mediante una petición simultánea: la versión de sesión se comprueba bajo bloqueo pesimista en la base de datos (`PUT /api/v1/account/password` y `POST /api/v1/account/sessions/revoke-others` responden HTTP 401 si la sesión que hace la petición ya había sido revocada previamente).
- **Límites de peticiones (*rate limiting*)**:
  - `throttle:auth`: 10 peticiones por minuto por IP para registro, inicio de sesión, invitación, redirección y callback de Google, y restablecimiento de contraseña.
  - `throttle:session`: 120 peticiones por minuto por cuenta para operaciones estándar de sesión y cuenta propia.
  - `throttle:sensitive`: 6 peticiones por minuto por cuenta para operaciones de alto impacto (cambio de contraseña, desvinculación de proveedores de identidad y revocación de sesiones).

Obtener propietario desde sesión. Filtrar consultas, autorizar la operación y comprobar referencias hijas. Cubrir con tests A/B, incluyendo listados, recursos individuales, actualizaciones y trabajos en segundo plano. Una aplicación desactivada no debe poder usarse llamando directamente a la API.

Aislamiento y acceso a aplicaciones (Fase 3, ADR-0003):
- **Criterio de disponibilidad**: Una aplicación solo está disponible si `status = active` y (`availability = everyone` o el usuario tiene concesión explícita), o si `status = development` y existe concesión explícita. El estado `disabled` bloquea totalmente el acceso a cualquier usuario.
- **Prevención de enumeración (HTTP 404)**: Consultar, activar o desactivar una aplicación no disponible para el usuario responde HTTP 404 Not Found indistinguible, impidiendo descubrir la existencia de aplicaciones internas, en desarrollo o restringidas.
- **Middleware `app.access:{key}`**: Contrato de autorización que protegerá los endpoints de los módulos Flowt y Zenith. Verifica que el usuario autenticado tiene la aplicación disponible y activada; en caso contrario deniega la petición con HTTP 403 Forbidden.
- **Separación de privilegios de administración**: El rol `admin` otorga exclusivamente la gestión del catálogo (`/api/v1/admin/applications`) y asignación de concesiones; no concede acceso implícito de uso a aplicaciones ni exime de la activación personal. Un administrador consume las aplicaciones bajo las mismas reglas que cualquier usuario. No se conceden accesos a cuentas eliminadas (HTTP 409).
- **Persistencia de datos de usuario**: Desactivar una aplicación o retirar una concesión anula la marca temporal correspondiente (`activated_at = null` o `granted_at = null`) pero nunca borra filas en `user_applications` ni elimina datos de dominio en los módulos de negocio. Las aplicaciones obligatorias (`is_mandatory = true`) no pueden ser desactivadas (HTTP 409).

Autorización de administración:
- El Gate `platform.admin` exige sesión activa, cuenta activa y rol `admin`. Protege exclusivamente las rutas bajo `/api/v1/admin`.
- Ser administrador gestiona cuentas, invitaciones y operación; no implica lectura ni acceso general a finanzas, correos bancarios o entrenamientos ajenos. Cualquier soporte excepcional requiere diseño explícito, propósito, duración y auditoría (ADR-0002).

## Navegador y red

Cookies de sesión HttpOnly y Secure en producción; CSRF; orígenes CORS explícitos y dominios de confianza controlados. Configurar SameSite según dominios reales. No guardar credenciales duraderas en localStorage. Datos/broker privados; únicamente proxy HTTPS expuesto en producción.

Condiciones de servicio de la consola de pruebas local:
- Confinada estrictamente a entornos locales o de pruebas (`local`, `testing`) mediante verificación condicional en `routes/web.php` (`app()->environment('local', 'testing')`).
- Requiere habilitación explícita mediante la variable de entorno `AETHER_DEV_CONSOLE=true` (`config('platform.console.enabled')`). En producción o con la variable en `false`, las rutas devuelven HTTP 404 Not Found.
- No introduce puertas traseras, tokens fijos ni elude la autenticación: consume los mismos endpoints REST bajo sesión de Sanctum, cookies `HttpOnly`, protección CSRF y rate limiting idénticos a los de un cliente de producción.
- Incorpora un banner visual inmutable indicando su condición exclusiva de consola de pruebas para entorno local.

## Secretos y observabilidad

Secretos por entorno, fuera del repositorio. No imprimir `.env` o configuración completa.

Política de auditoría (ADR-0002):
- Registro relacional e inmutable en `audit_entries`, escrito dentro de la misma transacción de base de datos que el cambio auditado; si la inserción de auditoría falla, la operación completa revierte (`rollback`).
- Inmutabilidad estricta: las entradas son de solo inserción; actualización y borrado bloqueados por el modelo (`LogicException`).
- Metadatos higienizados: validación estricta en servidor que rechaza metadatos con claves coincidentes con `password`, `token`, `secret`, `cookie` o `authorization`. Nunca se almacenan contraseñas, tokens de invitación ni datos personales en los metadatos.
- Atribución de autoría: actor nulo con `actor_type: system` para acciones originadas en consola Artisan o procesos de sistema. Las consultas de auditoría son de solo lectura y no generan nuevas entradas de auditoría.

Sentry: PII desactivada, filtrado before_send, contexto mínimo, DSN por entorno y local desactivado salvo prueba explícita. No enviar importes/conceptos financieros, correos originales o notas de entrenamiento. Verificar con datos sintéticos antes de habilitar envío real.

## Persistencia e integración

Dinero exacto con moneda; cambios financieros atómicos; duplicados de mensajes no duplican efectos. Importadores dry-run, reiniciables y con informes. Borrados y retención explícitos; desinstalar una aplicación no borra sus datos. Backups cifrados y restauración probada.

### Eventos y notificaciones (Fase 5, ADR-0005)

- **Carga útil mínima y sin datos confidenciales**: El payload de los eventos de integración (`Envelope::$payload`) se mantiene deliberadamente mínimo, transportando únicamente identificadores estables (UUIDs) y claves de referencia. Se prohíbe estrictamente incluir datos personales (PII), direcciones de correo electrónico, contraseñas o material secreto en el payload.
- **Garantía de entrega "al menos una vez" e idempotencia**: Los consumidores asumen duplicados en el transporte de RabbitMQ. La idempotencia se garantiza a nivel de base de datos mediante la tabla `consumed_messages` y su restricción única compuesta sobre `(message_id, consumer)`, insertada atómicamente dentro de la misma transacción PostgreSQL que aplica los efectos secundarios del evento. Si la transacción revierte, no se marca como consumido y puede reintentarse con seguridad.
- **Saneamiento de errores**: Los mensajes de error registrados en la bandeja de salida (`outbox_messages.last_error`) o transmitidos en las cabeceras de la cola de fallos (`x-aether-error`, máximo 500 caracteres) son higienizados antes de persistirse. En caso de excepciones de base de datos, se extrae un mensaje genérico sin incluir sentencias SQL, nombres de parámetros ni valores de columnas que pudieran revelar información del esquema o datos de clientes.
- **Control de acceso y auditoría en fallos**: La consulta, reprocesamiento (`POST /api/v1/admin/events/failed/{consumer}/{messageId}/reprocess`) y descarte (`DELETE /api/v1/admin/events/failed/{consumer}/{messageId}`) de mensajes en colas de fallos exigen sesión activa con rol `admin` (`can:platform.admin`). Ambas operaciones mutantes registran obligatoriamente una entrada en `audit_entries` (`events.message.reprocessed` y `events.message.discarded`).
- **Ocultación del payload en listados de administración**: Los endpoints administrativos de consulta de bandeja de salida (`GET /api/v1/admin/events/outbox`) y de mensajes fallidos (`GET /api/v1/admin/events/failed`) omiten deliberadamente el campo `payload` en sus respuestas, protegiendo los datos de dominio frente a accesos visuales innecesarios.
- **Aislamiento estricto de notificaciones**: Las notificaciones internas son de acceso estrictamente individual. Un usuario solo puede listar, marcar o eliminar sus propias notificaciones. Ni siquiera un administrador del sistema dispone de permisos para consultar o intervenir en las notificaciones de otros usuarios. Cualquier petición sobre una notificación ajena, caducada o inexistente responde HTTP 404 Not Found indistinguible.
- **Prevención de redirecciones abiertas (`action_url`)**: El campo opcional `action_url` de una notificación admite exclusivamente rutas relativas internas de la plataforma (por ejemplo, `/apps/flowt`), impidiendo que orígenes maliciosos inyecten URLs externas absolutas para ataques de *open redirect*.
- **Auditoría antes que el broker**: Reprocesar y descartar confirman su entrada de auditoría antes de operar sobre RabbitMQ, porque ambos sistemas no comparten transacción. Si la operación falla después, se añade una segunda entrada con resultado `failure`. Puede quedar un intento auditado sin efecto; nunca una operación sin rastro.
- **Retención y deduplicación**: La limpieza diaria no borra el registro de consumo de un evento que aún no figura como publicado, porque podría volver a entregarse.
- **Mensajes aparcados**: Al copiar un mensaje a la cola de fallos o al reprocesarlo se elimina su caducidad, y un mensaje sin identificador utilizable recibe uno nuevo para poder gestionarlo desde administración.
- **Límites aceptados (revisión independiente de 2026-10-12)**: (1) Las colas de espera devuelven el mensaje a la cola de trabajo mediante *dead-lettering* clásico, sin confirmación: si alguien elimina la cola de trabajo mientras hay mensajes en espera, se pierden; por eso `aether:events:setup --fresh` avisa de que destruye mensajes. (2) Un evento sin ningún consumidor suscrito se considera publicado: es el comportamiento buscado en un exchange `topic`. (3) El texto de error guardado junto a un mensaje fallido incluye el mensaje de la excepción (salvo en errores de base de datos); como el payload solo admite identificadores y el listado exige rol admin, se acepta. (4) No se limita el tamaño de los mensajes al consumir: solo publica el propio backend, que limita el payload a 16 KB, y RabbitMQ no es accesible desde fuera. Estos cuatro puntos deben revisarse si algún día publican en el broker sistemas ajenos a este backend.
- **Confinamiento de RabbitMQ y credenciales**: El broker RabbitMQ y su consola de gestión no se exponen a redes públicas en entornos de producción, operando exclusivamente en redes privadas internas. El usuario y contraseña predeterminados `guest` / `guest` están restringidos exclusivamente al entorno de desarrollo local.

### Flowt (Fase 7.1, ADR-0007)

- **Aislamiento por cuenta con 404 indistinguible**: Toda consulta de carteras, categorías y movimientos parte del `user_id` de la cuenta autenticada. Un recurso perteneciente a otra cuenta, inexistente o eliminado responde HTTP 404 Not Found con idéntico cuerpo en los tres casos para prevenir enumeración o deducción de existencia. Cuando se envía un identificador ajeno en el cuerpo de una petición (como `wallet_id`, `category_id`, `from_wallet_id` o `to_wallet_id`), el backend lo procesa como inexistente y responde HTTP 422 Unprocessable Entity en dicho campo, sin revelar que el registro existe en la base de datos.
- **Un administrador no accede a finanzas ajenas**: El rol global de administrador y el permiso `platform.admin` están estrictamente confinados a la gestión de plataforma bajo `/api/v1/admin`. No otorgan lectura, modificación ni acceso implícito alguno a las carteras, categorías, movimientos ni balances de otros usuarios.
- **Acceso condicionado a la aplicación activada**: Todas las rutas bajo `/api/v1/flowt/*` aplican el middleware `app.access:flowt`. Se requiere que el usuario disponga de una sesión activa válida y que la aplicación `flowt` esté en estado `active` en el catálogo y con activación personal vigente (`activated_at` no nulo). Si el usuario no tiene la aplicación concedida o activada, el middleware deniega el acceso con HTTP 403 Forbidden.
- **Dinero en enteros**: Todo valor monetario se almacena y procesa exclusivamente como número entero en las unidades mínimas de la divisa (`*_minor`, céntimos), complementado por su código ISO 4217 (`CHAR(3)` en mayúsculas). Se rechaza cualquier uso de números de coma flotante (`float`) o cadenas decimales tanto en la base de datos como en los contratos JSON de la API y el código PHP (por ejemplo, `1250` EUR representa exactamente 12,50 €; valores con decimales como `12.5` o `"12,50"` son rechazados con HTTP 422).
- **Movimientos y asientos inmutables y anulación en lugar de borrado**: Los asientos contables (`flowt_transaction_entries`) son estrictamente inmutables; los eventos de Eloquent bloquean cualquier actualización o eliminación arrojando una `LogicException`. Un movimiento contabilizado (`flowt_transactions`) no admite borrado físico (`DELETE`) ni alteración de importe, carteras o divisa; para rectificar operaciones se utiliza la anulación explícita (`POST /api/v1/flowt/transactions/{transaction}/void`), estableciendo `status = 'voided'` y `voided_at`. La anulación es idempotente.
- **Bloqueo ordenado de carteras al contabilizar**: La acción de contabilización (`PostTransaction`) opera dentro de una única transacción de base de datos PostgreSQL. Para prevenir condiciones de carrera e interbloqueos (*deadlocks*) entre transacciones concurrentes, todas las carteras involucradas se bloquean pesimistamente con `lockForUpdate()` en orden ascendente estricto de su identificador UUID. Con las filas bloqueadas se verifica la propiedad, el estado activo y la coincidencia de divisa, y se valida el invariante contable (suma de asientos igual a `+amount_minor` para ingresos, `-amount_minor` para gastos, o `0` con al menos dos carteras para transferencias) antes de confirmar el commit.
- **Auditoría sin datos sensibles**: Las acciones de dominio de Flowt que se auditan en `audit_entries` (`flowt.wallet.created`, `flowt.wallet.archived`, `flowt.wallet.restored`, `flowt.wallet.deleted`, `flowt.transaction.voided`) registran el modelo objetivo (`target`) pero omiten deliberadamente en sus metadatos importes monetarios, conceptos, nombres de carteras o notas personales. Las consultas o modificaciones de movimientos no auditan detalles financieros.
- **Límites por cuenta**: Para mitigar riesgos de denegación de servicio, saturación de memoria en consultas sin paginar o desbordamiento numérico, se imponen límites estrictos configurables (`config/flowt.php`): un máximo de 100 carteras no eliminadas por usuario (`max_wallets`), un máximo de 200 categorías propias no eliminadas por usuario (`max_custom_categories`), y un importe máximo por movimiento de 1 billón de céntimos / 10.000 millones de euros (`max_amount_minor` = 1.000.000.000.000). Superar estos límites responde HTTP 422.

- **Defensa del libro por debajo de la API** (revisión independiente del 2026-10-13): el modelo de movimiento rechaza cualquier cambio de importe, tipo, divisa, cuenta u origen de un movimiento contabilizado, y cualquier cambio de uno anulado; un disparador de PostgreSQL impide insertar un asiento cuya cuenta no coincida con la de su movimiento y su cartera o cuya cartera tenga otra divisa, y prohíbe modificar asientos. Estas barreras no sustituyen a `PostTransaction`, que sigue siendo el único camino previsto.
- **Saldos exactos**: la suma de asientos se lee de PostgreSQL como texto y se convierte sin coma flotante; si un saldo o un total superase el rango exacto, la API falla en lugar de devolver una cifra redondeada.
- **Límites conocidos**: el orden de bloqueo de carteras que evita interbloqueos está comprobado por el orden de las consultas, no con conexiones simultáneas reales. No existe todavía una comprobación en la base de datos de que la suma de asientos de un movimiento cuadre con su importe: lo garantiza `PostTransaction` dentro de su transacción.

## Producción (Fase 6, ADR-0006)

El modelo de seguridad para el despliegue en servidor doméstico implementa defensa en profundidad y aislamiento estricto sobre `compose.prod.yml`:

- **Aislamiento de servicios de datos y redes**: Los almacenes de persistencia (`postgres`, `redis`, `rabbitmq`) y el servicio de respaldo (`backup`) no publican ningún puerto en el host y residen exclusivamente en la red Docker `internal` configurada con `internal: true`. Esta red carece de salida a Internet y no admite conexiones desde el exterior, impidiendo el acceso directo a bases de datos o brokers tanto desde la red local como desde Internet.
- **Credenciales dedicadas y mitigación de paneles**: Redis (`--requirepass`) y RabbitMQ utilizan contraseñas y usuarios propios definidos por entorno (`REDIS_PASSWORD`, `RABBITMQ_USER`, `RABBITMQ_PASSWORD`), abandonando los valores predeterminados locales (`guest`). RabbitMQ corre sobre una imagen base sin el plugin de gestión web instalado, suprimiendo la interfaz en el puerto 15672 y eliminando esa superficie de ataque.
- **Contenedores sin privilegios y sin herramientas de desarrollo**:
  - La imagen de ejecución (`docker/prod/app/Dockerfile`) crea y ejecuta bajo el usuario y grupo no privilegiados `appuser` (UID 1000).
  - Todos los contenedores de producción incorporan la opción de seguridad `security_opt: ["no-new-privileges:true"]`, bloqueando cualquier elevación de privilegios (como ejecutables setuid).
  - El fichero `.dockerignore` excluye del empaquetado de producción los directorios `.git`, `.github`, `tests`, `docs`, `*.md`, ficheros `.env*` y la consola de desarrollo (`resources/console`).
  - Composer instala dependencias estrictamente sin paquetes de desarrollo (`--no-dev`), optimiza el cargador de clases y elimina el binario de Composer antes de generar la imagen final.
- **Cabeceras de seguridad y bloqueos en el proxy inverso (Caddy)**:
  - Caddy es el único servicio que publica puertos en el host (80 y 443) y fuerza la redirección a HTTPS.
  - Inyección de cabeceras de seguridad: `Strict-Transport-Security: "max-age=31536000; includeSubDomains"`, `X-Content-Type-Options: "nosniff"`, `X-Frame-Options: "DENY"` y `Referrer-Policy: "strict-origin-when-cross-origin"`.
  - Supresión de cabeceras identificativas del servidor (`-Server`, `-X-Powered-By`).
  - Restricción del tamaño del cuerpo de la petición a 2 MB (`request_body { max_size 2MB }`).
  - Bloqueo estricto con HTTP 404 de cualquier ruta oculta o dotfile (`/.*` salvo peticiones legítimas a `/.well-known/*`).
  - Bloqueo estricto con HTTP 404 de cualquier script PHP directo (`*.php` excepto `index.php`), garantizando que ninguna petición eluda el ciclo de vida de Laravel.
- **Desactivación de depuración y consola**:
  - `APP_DEBUG=false` en el entorno de producción.
  - La directiva `expose_php = Off`, `display_errors = Off` y `display_startup_errors = Off` está configurada en `docker/prod/app/php.ini`.
  - La consola de pruebas (`/console`) está desactivada (`AETHER_DEV_CONSOLE=false`) y su código fuente no existe dentro del contenedor.
- **Cifrado obligatorio de copias de seguridad y custodia de claves**:
  - El script `backup.sh` valida que `BACKUP_AGE_RECIPIENT` comience obligatoriamente por `age1`; se niega en rotundo a escribir cualquier volcado sin cifrar en disco.
  - Cifrado asimétrico en streaming con `age`: el servidor solo almacena la clave pública para cifrar. La clave privada de descifrado se custodia fuera del servidor en un soporte seguro independiente. Una intrusión en la máquina de producción no permite al atacante descifrar los respaldos históricos.
  - El script de restauración exige comprobación de integridad SHA256 y requiere el flag `--force-overwrite-production` para prevenir sobreescrituras accidentales de la base de producción.
- **Higienización de observabilidad (Sentry y logs)**:
  - Sentry permanece inactivo si no se define `SENTRY_LARAVEL_DSN`.
  - El filtro `SentryScrubber` sanea todos los eventos antes de enviarlos: solo conserva cabeceras seguras (`accept`, `content-type`, `content-length`, `user-agent`, `x-correlation-id`), elimina las cadenas de consulta de las URLs, anonimiza el usuario conservando únicamente su identificador numérico interno, elimina todas las variables locales de los frames de la pila (`setVars([])`), descarta datos libres y bindings SQL (`sql_bindings = false`), y enmascara direcciones de correo y cadenas con aspecto de clave o token con `[filtrado]`.
  - Los logs de acceso JSON emitidos por Caddy filtran y eliminan las cabeceras `Cookie`, `Set-Cookie`, `Authorization`, `X-XSRF-TOKEN` y suprimen cualquier cadena de consulta (`?.*`) de las URIs solicitadas.
- **Endpoint de salud público no informativo**:
  - `GET /api/v1/health` comprueba la conectividad con PostgreSQL, Redis y RabbitMQ, pero ante cualquier anomalía responde únicamente con `status: "error"` (HTTP 503) sin revelar nombres de host, puertos, credenciales ni trazas de excepción.

### Riesgos vigentes de seguridad (Fase 6)

1. **Swagger UI público (`/api/documentation`)**: La interfaz Swagger UI y la especificación OpenAPI (`storage/api-docs/api-docs.json`) permanecen accesibles públicamente en producción. La documentación describe únicamente el contrato formal de la API; ninguna ruta sensible, administrativa o financiera puede ejecutarse sin sesión válida de usuario autenticado con los permisos correspondientes.
2. **Copias de seguridad confinadas localmente**: Las copias cifradas residen en el volumen Docker local `backups` del servidor doméstico. Mientras no se configure la sincronización periódica hacia un destino externo independiente fuera del servidor, existe riesgo de pérdida total de datos ante avería física, siniestro o robo del hardware doméstico.

## Verificación por cambio

Identificar actor, operación, recurso, dueño y datos expuestos. Probar rechazo además de éxito. Para tokens/estados probar caducidad, repetición y transición; para operaciones concurrentes probar el invariante en PostgreSQL. Consultar los riesgos pendientes de STATUS antes de declarar preparado para producción.

Si aparece un secreto real, no reproducirlo en el informe: indicar ubicación y necesidad de rotación sin divulgar el valor. La retirada del historial y la rotación requieren coordinar el entorno afectado.
