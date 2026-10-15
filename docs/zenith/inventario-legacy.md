# Zenith: inventario de la aplicación actual y diferencias con el diseño

Fecha: 2026-10-13. Estado: inventario funcional y de datos de solo lectura; no es un diseño final de todas las fases.

## Alcance y límites de este inventario

Fuente: repositorio vecino `zenithfit` (aplicación cliente React 19 + Firebase Firestore) y su servicio de evaluación en segundo plano `zenith-flowt-worker` (Python). Se han analizado el código fuente de los componentes, modelos documentados (`src/db/models.js`, `src/db/exercises.js`), utilidades y hooks de persistencia, las reglas de seguridad de Firestore (`firestore.rules`) y los evaluadores del worker (`evaluator.py`, `zenith_service.py`, `flowt_service.py`, `main.py`).

No se ha leído ningún dato real de producción de Firestore ni se reproducen ficheros de credenciales, tokens, correos electrónicos ni datos personales presentes en listas de control de acceso o ejemplos. Este documento describe **la estructura de los datos, las reglas de validación observadas y la lógica de dominio**, no su volumen ni su calidad real en producción. Esos aspectos se comprobarán antes de cada entrega que dependa de ellos.

## Convivencia con Firebase y estrategia de sustitución

Siguiendo el criterio establecido en el proyecto, la aplicación actual sobre Firebase continúa en uso activo durante el desarrollo del backend. `aether-backend` se construye y se verifica en paralelo, y la desconexión de Firebase será una decisión posterior y explícita del propietario.

Consecuencias para el diseño del módulo Zenith:
- **Solo lectura sobre Firebase**: el backend no escribe, borra ni modifica la base de datos de Firebase.
- **Entregas incrementales**: Zenith se divide en cuatro entregas ordenadas (8.1 a 8.4); las penalizaciones económicas entre Zenith y Flowt pasan a la Fase 9 (ecosistema).
- **Importador repetible (8.4)**: cubierto e implementado mediante un comando repetible (`zenith:import`) que consume una exportación JSON de Firebase acordada con el propietario, actualizando registros sin duplicar. Ver la [guía de importación](importacion.md) y [ADR-0012](../decisions/0012-zenith-importador-repetible.md).
- **Aislamiento de fuentes**: mientras convivan, los datos del backend son un entorno de validación; no existirá escritura concurrente de clientes sobre ambas bases de datos.
- **Frontends independientes**: la adaptación de las interfaces de usuario de Zenith al nuevo API de Laravel corresponde a sus repositorios cliente y no forma parte de este repositorio.

## Colecciones actuales de Firestore y destino en el backend

Las reglas de seguridad de Firestore en ZenithFit exigen autenticación con Google, correo verificado y pertenencia a una lista permitida. La función `isSafeWrite()` restringe cada documento escrito a menos de 100 claves y bloquea campos de administración (`role`, `isAdmin`, `premium`).

| Colección / Ruta de Firestore | Contenido, tipos y restricciones observadas en la aplicación actual | Destino en el backend (`aether-backend`) |
| --- | --- | --- |
| `users/{uid}` | Documento raíz de usuario. Documenta `uid`, `email`, `displayName` (cadenas), `createdAt` (timestamp) y `settings` (`unit: 'kg' \| 'lb'`, `theme: 'dark'`). Las reglas no validan la presencia ni el esquema interno de estos campos. No se identificó escritura cliente activa de este documento raíz. | Platform: tablas `users` y `user_preferences` (zona horaria, idioma, tema). No se replica en Zenith. |
| `users/{uid}/stats/{document=**}` | Subcolección de estadísticas. `stats/achievements` almacena contadores: `sessions_total`, `max_session_volume`, `prs_beaten_count`, `weekly_streak_current`, `weekly_streak_best`, `unlocked_ids` (lista de identificadores). También se generan `max_weight_lifted`, `total_sets_lifetime` y `weight_entries_total`. La sincronización retroactiva reinicia contadores de racha/PRs y vacía `unlocked_ids`. | Entrega 8.3 (logros). Se modelarán como proyecciones derivadas y reconstruibles desde el historial, no como única fuente de verdad. |
| `user_settings/{uid}` | Ajustes y perfil del usuario. Campos admitidos en reglas: `height` (número 0–300 o cadena hasta 20), `weight`, `targetWeight` (números 0–1000), `birthDate`, `goal`, `injuries`, `description`, `effortScale`, `mcpKey`, `unit`, `theme`, `notificationTime` (cadenas), `availableDays`, `notificationDays` (listas hasta 7 elementos con valores 0–6), `weeklyTarget` (número 0–7), `notificationEnabled` (booleano), `exportOptions`, marcas temporales. La pantalla de perfil gestiona altura, fecha de nacimiento, objetivo, días disponibles, lesiones y descripción. | `zenith_user_settings` (8.1) para perfil deportivo y recordatorios. Preferencias de presentación general en `user_preferences` de Platform. `mcpKey` no se migra. |
| `routines/{routineId}` | Rutinas de entrenamiento. Campos: `id`, `userId`, `name` (cadena opcional), `exercises` (lista opcional de hasta 50 elementos), `mcpModified` (booleano opcional), `createdAt`, `updatedAt`. El contenido interno de `exercises` no lo validan las reglas de Firestore (guarda snapshots de ejercicios, selección principal, alternativas y series objetivo con `setType`, `rpe`, `setKind`, `drops`). | `zenith_routines`, `zenith_routine_slots`, `zenith_routine_slot_options` y `zenith_routine_sets` (8.1). Estructura normalizada en base de datos relacional. |
| `weekly_plans/{uid}` | Plan semanal del usuario. Formato heredado: claves `"0"` a `"6"` con IDs de rutina o `null`. Formato actual: `weeksCount` (1–52 en reglas, 1–12 en cliente), `startDate` (cadena hasta 20), `manualActiveWeek` (0–51), `weeks` (mapa de semanas donde cada día es ID de rutina o `null`), más metadatos de usuario y timestamps. | Entrega 8.3 (planificación semanal). |
| `weekly_templates/{templateId}` | Plantillas de planes semanales. Campos: `id`, `userId`, `name` (hasta 200), `days`, `plan`, `weeksCount` (1–52), `weeks` (mapa de semanas y días), `createdAt`, `updatedAt`. En escrituras cliente actuales persiste `userId`, `name`, `weeksCount`, `weeks` y `createdAt`. | Entrega 8.3 (plantillas semanales). |
| `workouts/{workoutId}` | Sesiones de entrenamiento (fuerza y cardio). Campos permitidos en reglas: `id`, `userId` (obligatorio), `name`, `title` (hasta 200), `date`, `sessionType`, `startTime`, `endTime` (hasta 20), `notes` (hasta 5000), `effortScale` (hasta 50), `totalVolume` (0–1.000.000), `exercises` (lista hasta 50 elementos con series y drops anidados), `cardioStats` (mapa), `createdAt`, `updatedAt`. Persiste con `setDoc`. | Entrega 8.2 (entrenamientos de fuerza y cardio, borrador con concurrencia optimista, series descendentes y volumen). |
| `custom_exercises/{exerciseId}` | Ejercicios propios de cada usuario. Campos: `id`, `userId`, `exerciseId` (con prefijo `custom-`), `name` (en mayúsculas, máx. 60 caracteres en cliente, 200 en reglas), `muscle`, `type`, `createdAt`, `updatedAt`. No admite duplicados por clave de agrupación en el cliente. | `zenith_exercises` (8.1), con `owner_user_id` asociado a la cuenta. |
| `personalBests/{pbId}` | Récords personales (PRs). Esquema de reglas: `id`, `userId`, `exerciseName`, `exerciseId`, `maxWeight` (máx. 100.000), `maxVolume` (máx. 1.000.000), `date`, `createdAt`, `updatedAt`. **Sin escrituras cliente observadas**: el código cliente calcula PRs al vuelo mediante `ex.isPR`, pero nunca persiste en esta colección. | Entrega 8.2 (marcas personales como proyección reconstruible desde series completadas que no sean de calentamiento; no se crea tabla huérfana). |
| `weight_logs/{uid}` | Documento padre del registro de peso. No define esquema de campos en reglas ni en cliente. | Sin tabla directa (la agrupación se realiza por `user_id`). |
| `weight_logs/{uid}/entries/{YYYY-MM-DD}` | Entradas de pesaje diario. ID de documento con formato de fecha ISO `YYYY-MM-DD`. Campos en reglas: `id`, `date`, `weight` (número 0–1000, redondeado a 1 decimal), `note` (hasta 1000), `time` (hasta 20), `createdAt`, `updatedAt`. La escritura cliente realiza upsert con `merge: true`, sobrescribiendo `createdAt`. | `zenith_body_weight_entries` (8.1). Una entrada por día local del usuario (`log_date`), siempre en kilogramos. |
| `streak_protections/{uid}/entries/{YYYY-MM-DD}` | Justificantes de protección de racha. ID con fecha `YYYY-MM-DD`. Esquema estricto en reglas: `id`, `userId`, `date`, `reason` (`sick`, `vacation`, `personal`, `other`), `notes` (hasta 500), `createdAt`, `updatedAt` (fijados a `request.time`). Modificable y eliminable por el usuario. | Entrega 8.3 (racha y justificantes). |
| `penalty_status/{uid}` y `/days/{dayId}` | Estado de penalizaciones económicas gestionado por el worker. Solo lectura para el usuario; escrituras exclusivas de Firebase Admin. Raíz: `userId`, `evaluatedAt`, `updatedAt`, `timezone`, `penaltyAmount` (10 EUR por defecto), `currency`, `flexibleWeekly`, `planEffectiveFrom`, `lastRun` (`ok`, `at`, `message`, `counts`). Días: `date`, `status` (`MULTADO`, `COMPLETADO`, `PROTEGIDO`), `amount`, `refundedAmount`, `reason`, `workoutId`, `updatedAt`. | Fase 9 (ecosistema e integración entre Zenith y Flowt). Fuera del alcance del módulo Zenith autónomo. |
| `mcp_tokens/{tokenHash}` | Tokens de acceso para el servidor MCP (`tokenId`, `tokenHash` SHA-256 de 64 caracteres, `userId`, `name`, `scopes`, `createdAt`, `expiresAt` hasta 90 días, `revokedAt`, `lastUsedAt`). | Fuera de alcance de Zenith. No se migran tokens locales. |
| `mcp_oauth_requests/{requestId}` | Solicitudes de autorización OAuth para clientes MCP (`expiresAt`, `decision`, `scopes`, `approvedBy`, `grantedScopes`, `approvedAt`). Creadas por servidor, decididas una vez por el usuario. | Fuera de alcance de Zenith. No se migra. |
| `mcp_oauth_grants/{grantId}` | Concesiones OAuth activas para asistentes MCP (`userId`, `revokedAt`, `expiresAt`, metadatos de apps conectadas). | Fuera de alcance de Zenith. No se migra. |
| `mcp_oauth_clients`, `mcp_oauth_codes` | Clientes y códigos de autorización del servidor OAuth MCP. Acceso cliente denegado en reglas; gestionados exclusivamente por servidor. | Fuera de alcance de Zenith. No se migran. |

## Análisis detallado por áreas funcionales

### 1. Catálogo de ejercicios

El catálogo estático de ZenithFit (`EXERCISES`) define **35 ejercicios predefinidos** agrupados en 6 categorías anatómicas:
- Pecho: 8 ejercicios.
- Espalda: 9 ejercicios.
- Piernas: 8 ejercicios.
- Hombros: 4 ejercicios.
- Brazos: 6 ejercicios.
- Core: 0 ejercicios (categoría declarada pero vacía en el archivo estático).

Tipos de equipamiento presentes en el catálogo estático: `BARRA`, `MANCUERNA`, `CABLE`, `MÁQUINA`, `PESO CORPORAL`. El catálogo no declara unidades de medida específicas (peso/repeticiones frente a tiempo/distancia).

Los ejercicios propios (`custom_exercises`) se almacenan con `exerciseId` con prefijo `custom-`, nombre en mayúsculas (máximo 60 caracteres en el logger, 200 en reglas), músculo y tipo de equipamiento. El cliente previene duplicados mediante una clave de agrupación interna. Al incorporar ejercicios a rutinas o entrenamientos, la aplicación almacena snapshots (`name`, `muscle`, `type`), por lo que modificaciones posteriores en el ejercicio no actualizaban el historial previo.

**Destino en el backend (8.1)**:
- Tabla `zenith_exercises` en `database/migrations/2026_10_14_100000_create_zenith_catalogue_and_routines.php`.
- Los 35 ejercicios del sistema se identifican con `owner_user_id IS NULL` y una clave inmutable `system_key` (`bench-press`, `squat`...).
- Los ejercicios propios asignan `owner_user_id` a la cuenta creadora y tienen `system_key IS NULL`.
- Los nombres no se fusionan automáticamente bajo ninguna circunstancia.
- El borrado físico queda prohibido: los ejercicios en uso se archivan lógicamente (`is_active = false`, `deleted_at`).
- Categorías anatómicas normalizadas a códigos estables en inglés: `chest`, `back`, `legs`, `shoulders`, `arms`, `core`, `other`.
- Equipamiento normalizado a códigos estables en inglés: `barbell`, `dumbbell`, `cable`, `machine`, `bodyweight`, `other`.
- Límite por cuenta configurado en `config/zenith.php`: `max_custom_exercises = 500`.

### 2. Rutinas y planificación semanal

En ZenithFit, una rutina (`routines`) guarda un array heterogéneo `exercises`. Cada elemento incluye snapshots de ejercicio, un ejercicio principal (`mainExerciseId`, `mainName`, `mainMuscle`, `mainType`), hasta 4 alternativas (`alternatives`) y una lista de series objetivo (`sets`) con `setType` (`W` calentamiento, `R` trabajo, `F` fallo), `rpe`, `setKind` (`normal`, `dropset`) y `drops`. Las reglas de Firestore no validan la consistencia de estos subcampos ni imponen rangos numéricos.

La planificación semanal (`weekly_plans`) soporta rotación cíclica multisemana (`weeksCount` de 1 a 12 semanas en cliente, 1 a 52 en reglas). La semana activa rota automáticamente según las semanas transcurridas desde el lunes de `startDate`, a menos que exista un `manualActiveWeek` explícito. Las plantillas (`weekly_templates`) permiten clonar y reutilizar estructuras multisemana, sirviendo además como respaldo para el worker cuando no hay plan activo configurado.

**Destino en el backend**:
- **Rutinas (8.1)**: se normalizan en tablas relacionales estructuradas:
  - `zenith_routines`: cabecera de la rutina, nombre, notas, estado activo y columna `version` (entero, por defecto 1) para control de concurrencia optimista. Límite: `max_routines = 200` en `config/zenith.php`.
  - `zenith_routine_slots`: huecos ordenados por `position`. Límite: `max_slots_per_routine = 50` en `config/zenith.php`.
  - `zenith_routine_slot_options`: opciones de ejercicio en cada hueco. La posición 0 corresponde al ejercicio principal; las posiciones 1 a 4 corresponden a alternativas (máximo 5 opciones en total, validado por `CHECK (position BETWEEN 0 AND 4)` y `max_options_per_slot = 5` en `config/zenith.php`).
  - `zenith_routine_sets`: series planificadas en cada hueco con `position`, `set_type` (`W`, `R`, `F`), `set_kind` (`normal`, `dropset`), `planned_drops` (0–14), `target_weight_kg`, `target_reps`, `target_rpe` (1.0–10.0) y `rest_seconds`. Límite: `max_sets_per_slot = 30` en `config/zenith.php`.
  - El guardado actualiza el documento completo e incrementa `version`; si la versión enviada no coincide con la actual, la API responde HTTP 409 Conflict.
- **Planes semanales y plantillas (Entrega 8.3)**: se implementarán en la entrega 8.3 junto con la lógica de racha y calendario.

### 3. Entrenamientos y series descendentes (dropsets)

Un entrenamiento (`workouts`) en la aplicación actual puede ser de fuerza o cardio:
- **Fuerza**: contiene fecha, hora de inicio/fin, notas, escala de esfuerzo, volumen total calculado y una lista de ejercicios con series realizadas. Cada serie normalizada contiene `id`, `setKind` (`normal` o `dropset`), `setType` (`W`, `R`, `F`), peso, repeticiones, RPE real, RPE objetivo, marca temporal y descensos (`drops`).
- **Dropsets**: cada drop registra ID, peso, repeticiones y RPE, pero carece de timestamp individual. La aplicación limita defensivamente a un máximo de 14 descensos por serie (15 levantamientos contando la serie principal). Si un dropset no tiene descensos, el cliente añade uno vacío. Las series de calentamiento (`W`) no pueden ser dropsets (el cliente las convertía forzosamente a trabajo `R`).
- **Borrador local**: al iniciar un entrenamiento, se genera un identificador UUID y se guarda continuamente el estado en `localStorage` bajo la clave `zenith_workout_draft`. Al reabrir el cliente, el borrador se restaura. Al finalizar, `saveNewWorkout` persiste el documento en Firestore mediante `setDoc`.
- **Cardio**: guarda `sessionType = 'cardio'`, título `Cardio: {tipo}` y mapa `cardioStats` con tipo de actividad (cinta, correr, ciclismo, etc.), duración en minutos, distancia en km, calorías estimadas, frecuencia cardíaca media y pasos.

**Destino en el backend (Entrega 8.2)**:
- Se implementará en la entrega 8.2: modelo de entrenamientos de fuerza y cardio, persistencia de borradores con concurrencia optimista, cálculo de volumen acumulado y series descendentes.
- Las restricciones de dropsets ya están prefijadas en la configuración y base de datos de la 8.1: límite de 14 descensos (`max_drops_per_set = 14` en `config/zenith.php`) y regla de integridad `set_kind = 'normal' OR set_type <> 'W'` (una serie descendente nunca puede ser de calentamiento).

### 4. Marcas personales y volumen acumulado

En ZenithFit:
- El volumen de fuerza se calcula como la suma de `peso × repeticiones` de todas las series principales y drops válidos (aquellos con peso > 0 y repeticiones > 0).
- La estimación de 1RM (marcas personales o PRs) se calcula únicamente sobre series con peso > 0 y repeticiones > 0, excluyendo series de calentamiento (`W`). Aplica la fórmula de Epley:
  $$\text{1RM} = \begin{cases} \text{peso} & \text{si repeticiones} = 1 \\ \text{round}\left(\frac{\text{peso} \times 36}{37 - \min(\text{repeticiones}, 30)}\right) & \text{si repeticiones} > 1 \end{cases}$$
- Discrepancia fundamental: aunque la colección `personalBests` existía en las reglas de seguridad y modelos documentados, **el cliente nunca escribió en ella**. El cálculo de PRs se realizaba al vuelo en memoria marcando `ex.isPR` durante el guardado.
- Los logros de volumen y PRs actualizaban contadores en `users/{uid}/stats/achievements`. La sincronización retroactiva del cliente recalculaba desde cero algunos valores pero reseteaba los PRs y vaciaba los logros desbloqueados.

**Destino en el backend (Entrega 8.2 y 8.3)**:
- En la entrega 8.2, las marcas personales se implementarán como una **proyección derivada y reconstruible** a partir de las series efectivas completadas en los entrenamientos, empleando la fórmula canónica de Epley. No se mantendrá una tabla estática huérfana susceptible de desincronización.
- En la entrega 8.3, los contadores de logros se derivarán de manera determinista desde el histórico verificado.

### 5. Peso corporal

El registro de peso (`weight_logs/{uid}/entries/{YYYY-MM-DD}`) utiliza la fecha ISO local como identificador de documento, garantizando a nivel de almacenamiento un máximo de una entrada por día mediante operaciones `upsert`. El peso se redondea a 1 decimal.

La interfaz calcula derivados al vuelo: peso más reciente, variación respecto al registro previo, días transcurridos desde el último pesaje, primera entrada del mes y variación mensual, media móvil de 7 días, media móvil configurable (14 días por defecto), agregaciones por semana ISO y mes, y valores mínimos/máximos. Ninguno de estos derivados se persistía en base de datos.

**Destino en el backend (8.1)**:
- Tabla `zenith_body_weight_entries` en `database/migrations/2026_10_14_100000_create_zenith_catalogue_and_routines.php`.
- Clave única `[user_id, log_date]`: una única entrada por día local del usuario, evaluada según la zona horaria de `user_preferences` de Platform.
- Columna `weight_kg decimal(6,2)` con validación `CHECK (weight_kg > 0 AND weight_kg <= 1000)`. Los pesos se guardan obligatoriamente en kilogramos.
- Columnas opcionales `measured_at` (marca temporal exacta del pesaje) y `note` (texto descriptivo).

### 6. Racha y justificantes de protección

El cálculo de racha en ZenithFit evalúa semanas de lunes a domingo frente al objetivo semanal (`weeklyTarget`, por defecto 4 días, mínimo efectivo 1):
- Cuenta días únicos con entrenamientos que no sean de tipo cardio.
- Días protegidos (`streak_protections`): el usuario crea justificantes diarios indicando motivo cerrado (`sick`, `vacation`, `personal`, `other`) y nota opcional de hasta 500 caracteres. No se «ganan» por entrenar; son justificaciones manuales.
- Efecto de las protecciones: reducen el objetivo semanal exigido. Si cubren todo el objetivo de la semana y no hubo entrenamientos, la semana actúa como un «puente neutral» que preserva la racha acumulada sumando cero. Si en un mismo día coinciden entrenamiento y protección, prevalece el entrenamiento.
- Días futuros: no cuentan. La semana en curso se considera rota anticipadamente si los días pendientes hasta el domingo no bastan para alcanzar el objetivo restante.
- Discrepancia de fecha: el cálculo cliente de racha agrupa los entrenamientos por `createdAt` (marca temporal de sincronización), mientras que el worker externo de penalizaciones toma prioritariamente `date`, luego `completedAt` y finalmente `createdAt`, interpretando el día según el huso horario `Europe/Madrid`.

**Destino en el backend (Entrega 8.3 y 8.2)**:
- El motor de racha y los justificantes de protección corresponden a la entrega 8.3.
- En la entrega 8.2 se resolverá la fecha rectora: mandará siempre la fecha efectiva de inicio del entrenamiento en la zona horaria del usuario.

### 7. Penalizaciones económicas y relación con Flowt

El servicio `zenith-flowt-worker` evalúa diariamente los días programados en el plan de ZenithFit:
- Un día programado vence a las 23:59:59.999999 de `Europe/Madrid` del día posterior.
- Consulta el plan activo en Zenith, busca entrenamientos válidos (descarta cancelados, borradores, en curso o abandonados) y protecciones de racha.
- En modo semanal flexible (`flexible_weekly`), intenta compensar entrenamientos libres de la semana con días programados incumplidos.
- Si se detecta un déficit insalvable o un día incumplido sin protección, genera una multa económica ejecutando una transferencia entre huchas en el módulo Flowt.
- El importe predeterminado es de 10 EUR (configurable en `penalty_amount`, con máximo de 1000 EUR). Si el usuario aporta posteriormente un justificante válido, el worker puede procesar reembolsos.
- El worker persiste auditorías y el estado en `penalty_status/{uid}` con valores `MULTADO`, `COMPLETADO` o `PROTEGIDO`.

**Destino en el backend (Fase 9)**:
- Las penalizaciones económicas entre Zenith y Flowt **no forman parte del módulo Zenith** (entregas 8.1 a 8.4).
- De acuerdo con la arquitectura de desacoplamiento de satélites establecida en `PROJECT.md`, los módulos satélite no interactúan directamente ni cruzan datos de persistencia. La integración económica entre el cumplimiento de entrenamientos y las huchas de Flowt se desarrollará en la **Fase 9 (Ecosistema)**.

### 8. Ajustes de usuario y perfil de entrenamiento

En ZenithFit, `user_settings` acumulaba preferencias dispares:
- Datos del perfil físico: altura (`height`), peso actual (`weight`), peso objetivo (`targetWeight`), fecha de nacimiento (`birthDate`), objetivo principal (`goal`), historial de lesiones (`injuries`), descripción personal (`description`).
- Preferencias de entrenamiento: días disponibles (`availableDays`), objetivo semanal de sesiones (`weeklyTarget`), escala de esfuerzo preferida (`effortScale`).
- Preferencias de interfaz: unidad de medida (`unit: 'kg' | 'lb'`), tema visual (`theme: 'dark' | 'light'`).
- Recordatorios: hora de notificación (`notificationTime`), días activos (`notificationDays`), activación (`notificationEnabled`).
- Integración externa: credenciales MCP (`mcpKey`, `mcpCreatedAt`, `mcpRevokedAt`).

**Destino en el backend (8.1)**:
- `zenith_user_settings` (8.1): centraliza el perfil deportivo y los parámetros de entrenamiento:
  - `height_cm decimal(5,1)` (0–300 cm).
  - `birth_date date`.
  - `target_weight_kg decimal(6,2)` (0–1000 kg).
  - `goal string(200)`, `injuries text`, `description text`.
  - `available_days smallint[]` y `reminder_days smallint[]` (valores permitidos 0 a 6).
  - `weekly_workout_goal smallint` (por defecto 4, rango 1 a 7).
  - `effort_scale string(20)` (valores permitidos `'rpe'`, `'rir'`).
  - `weight_unit string(10)` (por defecto `'kg'`, valores `'kg'`, `'lb'`) y `distance_unit string(10)` (por defecto `'km'`, valores `'km'`, `'mi'`), como preferencias de presentación.
  - `internal_reminders_enabled boolean` y `reminder_time time`.
- Platform (`user_preferences`): almacena tema, idioma y zona horaria transversal.
- Exclusión: `mcpKey` no se migra.

## Discrepancias y decisiones pendientes

1. **Unidad real de almacenamiento de pesos**:
   - En la aplicación actual, el modelo documenta pesos en kilogramos, pero la interfaz permitía alternar la visualización a libras y el hook de persistencia guardaba directamente el valor numérico del formulario redondeado a 1 decimal sin conversión forzosa explícita.
   - En el backend, todos los pesos se guardan estrictamente en kilogramos (`kg`). La columna `weight_unit` es exclusivamente una preferencia de presentación.
   - Decisión resuelta en el importador (8.4): no se puede deducir programáticamente si un registro histórico de Firebase está en kg o lb sin consultar al propietario; por ello el comando exige `--weight-unit=kg` o `--weight-unit=lb` y avisa si los ajustes de usuario discrepan ([ADR-0012](../decisions/0012-zenith-importador-repetible.md)).
2. **Fecha que rige la sesión de entrenamiento**:
   - Discrepancia legacy: el cálculo cliente de racha agrupaba los entrenamientos por su fecha de creación en servidor (`createdAt`), mientras que el worker tomaba la fecha declarada en el entrenamiento (`date`) interpretada en `Europe/Madrid`.
   - Decisión adoptada para el backend: la fecha rectora será la **fecha efectiva de inicio del entrenamiento** (`started_at`) expresada en la zona horaria local del usuario (preferencias de Platform). Esta diferencia es deliberada y se implementará en las entregas 8.2 y 8.3.
3. **Colección de marcas personales (`personalBests`) sin persistencia**:
   - Pese a estar tipada en modelos y protegida en reglas de Firestore, la aplicación cliente nunca escribió registros en `personalBests`.
   - Decisión adoptada: no existirá una tabla huérfana de récords personales en la base de datos. En la entrega 8.2, las marcas personales serán una proyección determinista y reconstruible desde las series completadas efectivas con la fórmula de Epley.
4. **Contadores de logros mutables e inconsistentes**:
   - En `users/{uid}/stats/achievements`, los contadores se modificaban por incrementos sucesivos, pero la sincronización retroactiva reiniciaba a cero las marcas personales y vaciaba `unlocked_ids`.
   - Decisión adoptada: en la entrega 8.3, los logros y estadísticas se tratarán como datos derivados y reconstruibles, garantizando que el historial de entrenamientos sea la única fuente de verdad.
5. **Normalización de rutinas frente a arrays embebidos**:
   - ZenithFit guardaba rutinas como documentos con arrays anidados no tipados (`exercises`, `alternatives`, `sets`, `drops`).
   - El backend normaliza la estructura en tablas relacionales (`zenith_routines`, `zenith_routine_slots`, `zenith_routine_slot_options`, `zenith_routine_sets`) con restricciones `CHECK` e integridad referencial, asegurando la atomicidad de las ediciones mediante control de versiones optimista (HTTP 409).
6. **Coexistencia de formatos de planes semanales y plantillas**:
   - Coexisten esquemas antiguos (claves directas `"0"` a `"6"`) y esquemas modernos multisemana (`weeks[índice][día]`). El importador de la 8.4 deberá contemplar ambos formatos para normalizarlos al nuevo esquema de la 8.3.
7. **Divergencias en límites de formulario y reglas de validación**:
   - En ejercicios propios, el formulario cliente limitaba el nombre a 60 caracteres mientras que las reglas permitían hasta 200. En el backend, `zenith_exercises.name` admite hasta 160 caracteres y la configuración fija un máximo de 500 ejercicios propios por usuario.
8. **Gestión de zonas horarias**:
   - El cliente legacy calculaba fechas en la zona horaria local del navegador sin almacenar el huso horario; el worker forzaba `Europe/Madrid`. En el backend, la zona horaria se obtiene de forma unificada desde `user_preferences.timezone` en Platform.

## Fuera de alcance del backend

Pertenecen exclusivamente al frontend o quedan fuera del alcance de este repositorio:
- Componentes visuales de React, estilos Tailwind CSS, animaciones, iconos y transiciones.
- Modo de enfoque durante el entrenamiento, temporizadores de descanso de interfaz y reproducción de sonidos.
- Almacenamiento local temporal en `localStorage` (`zenith_workout_draft`), posición de scroll y estado de acordeones de interfaz.
- Gráficos interactivos de evolución de peso y volumen, calendarios visuales y tooltips.
- Servidor MCP integrado y colecciones OAuth de ZenithFit (`mcp_tokens`, `mcp_oauth_*`), dado que el backend no replica este mecanismo en el módulo Zenith.

## Plan de entregas del módulo Zenith

El desarrollo de Zenith se estructura en cuatro entregas incrementales y una fase posterior de integración:

1. **Entrega 8.1 — Ajustes, catálogo de ejercicios, rutinas y peso corporal**:
   - Perfil de entrenamiento y ajustes en `zenith_user_settings`.
   - Catálogo de ejercicios en `zenith_exercises` (35 ejercicios predefinidos del sistema con `system_key`, ejercicios propios por cuenta, normalización en inglés y archivado lógico).
   - Rutinas normalizadas en `zenith_routines`, huecos (`zenith_routine_slots`), opciones (`zenith_routine_slot_options`) y series planificadas (`zenith_routine_sets`), con control de concurrencia optimista (`version`).
   - Registro de peso corporal en `zenith_body_weight_entries` (una entrada por día local, almacenamiento exclusivo en kg).
2. **Entrega 8.2 — Entrenamientos, series descendentes, marcas personales y volumen**:
   - Registro y edición de sesiones de fuerza y cardio.
   - Soporte para borradores con concurrencia optimista.
   - Series descendentes (dropsets) con tope de 14 descensos y exclusión de series de calentamiento.
   - Proyección reconstruible de marcas personales (1RM con fórmula de Epley) y volumen total acumulado.
   - Fecha efectiva canónica del entrenamiento (inicio en zona horaria del usuario).
3. **Entrega 8.3 — Planificación semanal, racha, justificantes y logros**:
   - Planificación semanal rotativa y plantillas multisemana.
   - Motor de cálculo de racha semanal de lunes a domingo con objetivo configurable y justificantes de protección (`streak_protections`).
   - Sistema de logros derivado y reconstruible desde el historial comprobado.
4. **Entrega 8.4 — Importador repetible desde exportación (cubierta)**:
   - Comando Artisan `zenith:import` repetible e idempotente a partir de ficheros de exportación JSON generados con `tools/zenith-export/export.mjs`.
   - Homologación de ejercicios propios e instantáneas, soporte de simulación (`--dry-run`), poda controlada (`--prune`), unidad de peso explícita (`--weight-unit`) y reconstrucción automática de marcas personales. Documentado en la [guía de importación](importacion.md) y [ADR-0012](../decisions/0012-zenith-importador-repetible.md).
5. **Fase 9 — Ecosistema y penalizaciones integradas**:
   - Auditoría cruzada y penalizaciones económicas entre el cumplimiento de Zenith y las huchas de Flowt, aplicando eventos de integración y límites entre módulos satélite.
