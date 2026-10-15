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

### Aislamiento y concurrencia de Zenith (Fase 8.1, ADR-0010)

- **Control de acceso y separación de roles**: Todas las rutas del módulo (`/api/v1/zenith/*`) aplican el middleware `app.access:zenith`. El acceso exige sesión activa, cuenta activa, concesión en `user_applications` y activación personal de la aplicación. En caso contrario, responde HTTP 403 Forbidden. El rol de administrador (`admin`) no otorga privilegios especiales en Zenith: un administrador no puede consultar ni modificar ejercicios propios, rutinas, ajustes ni peso corporal de otros usuarios.
- **Principio "ajeno = inexistente" (HTTP 404)**: Cualquier consulta o mutación dirigida por ruta a un recurso que pertenezca a otro usuario (como una rutina ajena en `/api/v1/zenith/routines/{routine}` o un ejercicio ajeno en `/api/v1/zenith/exercises/{exercise}`) responde HTTP 404 Not Found indistinguible, imposibilitando la enumeración o confirmación de existencia de recursos ajenos.
- **Identificadores ajenos en el cuerpo (HTTP 422)**: Si el cliente envía en el cuerpo de una petición un identificador que no le pertenece o que no corresponde a la jerarquía del recurso (por ejemplo, referenciar en las opciones de un hueco un `exercise_id` propio de otro usuario, o en `PUT /api/v1/zenith/routines/{routine}` enviar IDs de huecos o series pertenecientes a otra rutina o a otra cuenta), el backend rechaza la petición con HTTP 422 Unprocessable Entity impidiendo la suplantación o vinculación indebida de entidades.
- **Inmutabilidad de ejercicios del sistema (HTTP 403)**: Los 35 ejercicios predefinidos globales (`owner_user_id IS NULL`, con `system_key`) son de solo lectura para todos los usuarios. Intentar modificarlos (`PATCH /api/v1/zenith/exercises/{exercise}`) o eliminarlos (`DELETE /api/v1/zenith/exercises/{exercise}`) responde HTTP 403 Forbidden (`SystemExerciseImmutable: "Los ejercicios del sistema son de solo lectura."`).
- **Concurrencia optimista en rutinas (HTTP 409)**:
  - El guardado completo de una rutina (`PUT /api/v1/zenith/routines/{routine}`) exige enviar el campo `version` (entero).
  - Si la versión proporcionada por el cliente no coincide con la versión actual en la base de datos (por modificaciones simultáneas desde otro dispositivo o sesión), la petición aborta sin aplicar cambios y responde HTTP 409 Conflict (`RoutineVersionConflict`) con el cuerpo `{ "message": "La rutina fue modificada por otra sesión. Recarga los cambios antes de guardar.", "data": { "current_version": N } }`.
  - Cada guardado exitoso incrementa atómicamente la versión (`version + 1`).
- **Auditoría e higienización de datos deportivos**:
  - Acciones auditadas en `audit_entries` mediante `RecordAuditEntry`:
    - `zenith.exercise.created`: creación de un nuevo ejercicio propio.
    - `zenith.exercise.archived`: archivado automático de un ejercicio propio cuando se solicita su eliminación pero está en uso en opciones de huecos de rutinas.
    - `zenith.exercise.deleted`: borrado lógico (`soft delete`) de un ejercicio propio cuando no está en uso en ninguna rutina.
    - `zenith.routine.created`: creación de una rutina o duplicación mediante `POST /api/v1/zenith/routines/{routine}/duplicate`.
    - `zenith.routine.deleted`: borrado lógico de una rutina.
  - Las modificaciones de ajustes (`PUT /api/v1/zenith/settings`), los guardados de rutina (`PUT /api/v1/zenith/routines/{routine}`), los cambios de estado activo/archivado (`PATCH`) y las operaciones sobre peso corporal (`PUT` y `DELETE /api/v1/zenith/body-weight/{date}`) no generan entradas de auditoría.
  - Higienización estricta: todas las llamadas a auditoría de Zenith pasan metadatos vacíos (`metadata: []`). Las entradas de auditoría nunca contienen nombres de ejercicios, nombres de rutinas, notas, series, repeticiones ni valores de peso corporal, evitando la exposición de datos privados de entrenamiento o salud.

### Entrenamientos, marcas y estadísticas de Zenith (Fase 8.2)

- **Aislamiento de entrenamientos y marcas**: Cada entrenamiento (`zenith_workouts`), ejercicio realizado (`zenith_workout_exercises`), serie (`zenith_workout_sets`), detalle de cardio (`zenith_cardio_details`) y proyección de marcas (`zenith_personal_best_projections`) está estrictamente vinculado al `user_id` autenticado. Toda consulta o mutación dirigida a un recurso ajeno (por ejemplo `GET /api/v1/zenith/workouts/{workout}` o `GET /api/v1/zenith/exercises/{exercise}/history`) responde HTTP 404 Not Found indistinguible bajo el principio "ajeno = inexistente". El rol de administrador (`admin`) no concede privilegios ni acceso a los entrenamientos, historiales o marcas de otros usuarios.
- **Sesión única en curso (HTTP 409)**: Un usuario solo puede tener una única sesión con `status = 'in_progress'` de forma simultánea. Se garantiza a nivel transaccional bajo bloqueo pesimista de fila sobre la cuenta del usuario (`User::query()->lockForUpdate()`) y en base de datos mediante el índice único parcial de PostgreSQL `CREATE UNIQUE INDEX zenith_workouts_one_in_progress_index ON zenith_workouts (user_id) WHERE status = 'in_progress'`. Cualquier intento de iniciar una nueva sesión cuando ya existe una en curso responde HTTP 409 Conflict (`WorkoutAlreadyInProgress`) devolviendo el `workout_id` de la sesión activa.
- **Concurrencia optimista y bloqueos transaccionales (HTTP 409)**: El guardado del documento completo (`PUT /api/v1/zenith/workouts/{workout}`), la finalización de la sesión (`POST /api/v1/zenith/workouts/{workout}/complete`) y la corrección de cardio (`PUT /api/v1/zenith/workouts/{workout}/cardio`) exigen el campo entero `version`. Si la versión enviada no coincide con la versión en base de datos, la transacción aborta con HTTP 409 Conflict (`WorkoutVersionConflict`), devolviendo `{ "message": "El entrenamiento ha cambiado. Recarga la versión actual.", "data": { "current_version": N } }`. Cada guardado exitoso incrementa atómicamente la versión (`version + 1`). Todas las mutaciones de entrenamiento se ejecutan bajo bloqueo pesimista sobre el usuario (`User::query()->lockForUpdate()`), serializando cambios concurrentes y recálculos de marcas.
- **Historial por instantánea (Snapshotting)**: Los ejercicios incorporados a una sesión (`zenith_workout_exercises`) almacenan instantáneas inmutables del catálogo (`exercise_name_snapshot`, `muscle_code_snapshot`, `equipment_code_snapshot`). Modificar, renombrar o eliminar un ejercicio del catálogo con posterioridad no altera el historial de entrenamientos pasados ni los agregados históricos. Durante la edición de un entrenamiento existente, el backend prohíbe modificar el `exercise_id` de una instantánea ya registrada (HTTP 422: "No se puede cambiar el ejercicio de una instantánea existente.").
- **Auditoría e higienización de datos deportivos (Fase 8.2)**:
  - Acciones auditadas en `audit_entries` mediante `RecordAuditEntry`:
    - `zenith.workout.completed`: finalización de un entrenamiento de fuerza en curso.
    - `zenith.workout.logged`: registro directo de un entrenamiento pasado completado (`POST /workouts/log`) o creación de una sesión de cardio (`POST /workouts/cardio`).
    - `zenith.workout.cancelled`: cancelación de un entrenamiento en curso.
    - `zenith.workout.deleted`: eliminación de un entrenamiento completado o cancelado.
  - No se auditan: iniciar entrenamiento (`POST /workouts`), guardar borradores (`PUT /workouts/{workout}`), corregir cardio (`PUT /workouts/{workout}/cardio`), consultas ni reconstrucción de marcas personales (`POST /personal-bests/rebuild`).
  - Todas las llamadas a auditoría pasan metadatos vacíos (`metadata: []`), garantizando que jamás se expongan en logs de auditoría nombres de ejercicios, notas, pesos, repeticiones, marcas personales ni métricas biométricas o de salud.

### Plan semanal, racha y logros de Zenith (Fase 8.3)

- **Aislamiento multiinquilino por cuenta**: El plan semanal vigente y sus plantillas (`zenith_training_schedules`), las asignaciones diarias (`zenith_training_schedule_days`), los justificantes de racha (`zenith_streak_protections`) y los logros concedidos (`zenith_achievements`) están estrictamente vinculados al `user_id` autenticado. El rol de administrador (`admin`) no confiere acceso ni visibilidad sobre planes, plantillas, justificantes o logros de otros usuarios.
- **Principio "ajeno = inexistente" (HTTP 404)**: Toda consulta o mutación dirigida por identificador de ruta a una plantilla inexistente o perteneciente a otra cuenta (`GET`, `PUT`, `DELETE /api/v1/zenith/plan-templates/{template}` y `POST .../apply`), o el borrado de un justificante inexistente o ajeno (`DELETE /api/v1/zenith/streak-protections/{date}`), responde HTTP 404 Not Found indistinguible.
- **Validación de propiedad en referencias cruzadas (HTTP 422)**:
  - Al guardar o sustituir el plan o una plantilla (`PUT /api/v1/zenith/plan`, `POST /api/v1/zenith/plan-templates`, `PUT /api/v1/zenith/plan-templates/{template}`), cada identificador de rutina asignado en `weeks.*.*` debe pertenecer al catálogo de rutinas propias del usuario autenticado (`zenith_routines` con `user_id = auth->id`) y no haber sido eliminado. Referenciar un identificador ajeno, inexistente o con borrado lógico (`deleted_at IS NOT NULL`) rechaza el documento completo con HTTP 422 Unprocessable Entity (`weeks.{week}.{day}: "La rutina no existe."`).
  - Se admiten rutinas archivadas propias (`is_active = false`), pero no eliminadas.
  - Al leer un plan o plantilla que contuviese referencias históricas corruptas o a rutinas eliminadas posteriormente, la API devuelve `null` en la posición afectada de forma segura sin exponer identificadores ni datos de otros usuarios.
- **Control de concurrencia y bloqueos transaccionales**:
  - Todas las mutaciones de planificación (`SavePlan`, `ScheduleTemplates`), justificantes (`PutProtection`, `DeleteProtection`) y sincronización de logros (`SyncAchievements`) se ejecutan dentro de transacciones de base de datos bajo bloqueo pesimista exclusivo sobre el usuario (`User::query()->lockForUpdate()`), serializando operaciones simultáneas.
  - Las lecturas de plan (`GetPlan`), plantillas (`ScheduleTemplates::get`), racha (`GetStreak`) y logros (`GetAchievements`) utilizan bloqueos compartidos (`sharedLock()`).
  - Unicidad del plan activo garantizada en base de datos mediante índice único parcial: `CREATE UNIQUE INDEX zenith_training_schedules_one_active_index ON zenith_training_schedules (user_id) WHERE kind = 'active' AND deleted_at IS NULL`.
- **Límites de recursos contra denegación de servicio (DoS)**:
  - Número de semanas del plan acotado entre 1 y 12 (`weeks_count`).
  - Límite de plantillas: máximo 50 plantillas guardadas por cuenta (`max_schedule_templates`). Intentar crear una plantilla superando el límite responde HTTP 422 Unprocessable Entity (`"Has alcanzado el límite de plantillas."`).
  - Límite de fechas en justificantes: consultas en `/api/v1/zenith/streak-protections` restringidas a un intervalo máximo de 400 días naturales inclusivos entre `from` y `to` (HTTP 422 si se supera). Fechas de justificantes limitadas entre `1900-01-01` y hoy local + 366 días.
- **Conservación e inmutabilidad de niveles de logros**:
  - La sincronización de logros (`POST /api/v1/zenith/achievements/sync`) es estrictamente acumulativa e idempotente: registra únicamente los nuevos niveles alcanzados en `zenith_achievements` y **nunca revoca ni degrada niveles ya concedidos**, incluso si las métricas derivadas del historial disminuyen tras eliminar entrenamientos.
- **Auditoría e higienización**:
  - Ninguna de las operaciones de plan semanal, plantillas, justificantes de racha ni sincronización de logros genera registros en `audit_entries`.
  - Las notas personales de justificantes (`notes`, máx. 500 caracteres) y nombres de plantillas (`name`, máx. 160 caracteres) quedan estrictamente confinadas a la cuenta del usuario.

### Importador de Zenith desde Firebase (Fase 8.4, ADR-0012)

- **Sin acceso directo ni credenciales de Firebase**: El backend no almacena credenciales de servicio de Google Cloud/Firebase ni realiza llamadas de red externas hacia Firestore. La importación lee exclusivamente un fichero JSON local generado previamente por el propietario en su propio entorno mediante `tools/zenith-export/export.mjs`.
- **Custodia y tratamiento de datos personales del fichero**: El fichero de exportación contiene información personal sensible (pesajes corporales, marcas temporales, notas de entrenamientos y fechas de nacimiento). El script de exportación excluye deliberadamente las claves de integración MCP (`mcpKey`, `mcpCreatedAt`, `mcpRevokedAt`), escribe el archivo con permisos restrictivos (`0600` en sistemas POSIX) y creación exclusiva (`flag: 'wx'`). Debe custodiarse fuera del repositorio Git (`.gitignore`) y eliminarse o archivarse de forma segura tras la carga.
- **Transaccionalidad atómica y reversión completa**: Toda la importación de una cuenta se ejecuta dentro de una única transacción de base de datos (`DB::beginTransaction()` / `DB::commit()`). Si se detecta un error de esquema, un fallo de persistencia o si se solicita una simulación (`--dry-run`), se revierte la transacción completa (`DB::rollBack()`), garantizando que jamás queden estados intermedios ni datos parcialmente importados. Si falla la escritura atómica del informe solicitado (`--report`), la importación también se revierte para evitar discrepancias entre datos y reporte.
- **Informes higienizados sin datos individuales**: El informe emitido por consola, el fichero de reporte (`--report`) y el resumen en base de datos (`migration_runs.summary`) están estrictamente higienizados. Contienen únicamente métricas agregadas, recuentos y tipos de incidencias con identificadores de origen (limitados a un máximo de 5 ejemplos por tipo en el fichero de informe, y omitidos por completo en `migration_runs.summary`). Nunca se imprimen ni almacenan en los informes nombres de ejercicios, notas personales, cargas, repeticiones ni trazas de excepciones SQL.
- **Inaccesibilidad total por HTTP**: El importador no dispone de controladores, rutas, endpoints HTTP ni webhooks en la API REST de la plataforma. La importación solo es ejecutable como comando CLI de consola Artisan (`zenith:import`) desde dentro del contenedor `app` o por un operador con acceso directo al shell del servidor.
- **Aislamiento multiinquilino de correspondencias**: La tabla `migration_id_mappings` incluye obligatoriamente `user_id` y una restricción de unicidad compuesta `UNIQUE (source, source_entity, source_id, user_id)` (`migration_id_mappings_source_unique`), asegurando que los identificadores de un usuario no colisionen ni permitan consultar, sobreescribir o enlazar datos de otra cuenta.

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
