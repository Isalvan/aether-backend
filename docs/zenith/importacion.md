# Zenith: guía de importación repetible desde Firebase

Guía técnica y operativa para ejecutar la importación repetible de datos desde ZenithFit (React + Firestore) hacia `aether-backend` (entrega 8.4, [ADR-0012](../decisions/0012-zenith-importador-repetible.md)).

## 1. Principios y convivencia con Firebase

- **Sin conexión directa con Firebase**: el backend de Aether nunca habla con Firestore ni almacena credenciales de servicio de Google Cloud. La importación lee exclusivamente un fichero JSON generado previamente por el propietario mediante el script `tools/zenith-export/export.mjs`.
- **ZenithFit sigue en uso**: la aplicación legacy continúa activa; el backend convive con ella en paralelo. La importación es idempotente y puede repetirse tantas veces como sea necesario. No hay fecha de corte hasta que el propietario lo decida formalmente.
- **Unidad de peso explícita**: la aplicación actual no garantiza en qué unidad persistió los pesos históricos (el cliente permitía alternar entre kg y lb y guardaba el valor del formulario). La unidad no se puede deducir programáticamente; por ello se exige indicar `--weight-unit=kg` o `--weight-unit=lb`. El informe advierte si los ajustes del usuario en Firestore indican una unidad distinta.
- **Logros y marcas personales**: los logros no se importan desde Firestore (en la aplicación original eran contadores mutables e inconsistentes; en Aether se derivan del historial con el catálogo y el motor de la aplicación). Las marcas personales (1RM por fórmula de Epley) se reconstruyen automáticamente para toda la cuenta al finalizar la importación.
- **Estado de verificación**: el importador y el script de exportación han sido verificados exclusivamente con datos sintéticos representativos en pruebas automáticas. El script no se ha ejecutado contra la base de datos de producción de Firebase.

## 2. Requisitos previos

1. **Entorno Node.js del propietario** (Node.js 18+ o 20+) con el paquete `firebase-admin` instalado en su entorno global o en la ruta de ejecución.
2. **Credenciales de Firebase**: fichero JSON de clave de cuenta de servicio de Google Cloud con permisos de lectura sobre Firestore, referenciado mediante la variable de entorno `GOOGLE_APPLICATION_CREDENTIALS`.
3. **Identificador del usuario en Firebase (`uid`)**: el UID de la cuenta en Firestore cuyos datos se van a extraer.
4. **Contenedor `app` de Aether en marcha**: los servicios de persistencia (PostgreSQL) y el contenedor de la aplicación deben estar operativos (`docker compose up -d`).
5. **Cuenta de destino en Aether**: la cuenta identificada por `--user` debe existir, tener estado activo (`users.status = 'active'`) y contar con acceso concedido y activado a la aplicación Zenith (`user_applications` con clave `zenith`).
6. **Unidad de peso confirmada**: acordar con el propietario si los datos de pesaje y cargas del usuario en Firebase se introdujeron en kilogramos (`kg`) o en libras (`lb`).

## 3. Generación de la exportación

El script `tools/zenith-export/export.mjs` es de solo lectura sobre Firestore. Excluye explícitamente las claves de integración MCP (`mcpKey`, `mcpCreatedAt`, `mcpRevokedAt`), escribe el fichero con creación exclusiva (`flag: 'wx'`, impidiendo sobrescribir un fichero previo) y aplica permisos restrictivos (`0600` en sistemas POSIX).

> [!WARNING]
> El fichero de exportación contiene datos personales del usuario (fechas de nacimiento, pesajes, notas de entrenamiento). Debe custodiarse de forma segura y **nunca debe subirse al repositorio Git**.

### Comando de exportación

Ejecutar en la máquina del propietario donde residan las credenciales:

```bash
GOOGLE_APPLICATION_CREDENTIALS=/ruta/credenciales.json node tools/zenith-export/export.mjs --uid <UID_DE_FIREBASE> --out export.json
```

Opciones admitidas por `export.mjs` (analizadas estrictamente mediante `parseArgs` de Node.js):
- `--uid <cadena>`: identificador único del usuario en Firebase (obligatorio; no puede contener barras `/` ni estar vacío).
- `--out <cadena>`: ruta del fichero JSON de salida (obligatorio; el destino no debe existir previamente).
- Variable de entorno `GOOGLE_APPLICATION_CREDENTIALS`: ruta al fichero JSON de credenciales de Google Cloud (obligatoria).

### Colecciones extraídas en el fichero

El script genera un único objeto JSON con la estructura:

```json
{
  "format": "zenith-firestore-export",
  "version": 1,
  "exported_at": "2026-10-14T17:00:00.000Z",
  "owner_uid": "<UID_DE_FIREBASE>",
  "collections": {
    "user_settings": { ... },
    "custom_exercises": [ ... ],
    "routines": [ ... ],
    "weekly_plan": { ... },
    "weekly_templates": [ ... ],
    "workouts": [ ... ],
    "weight_entries": [ ... ],
    "streak_protections": [ ... ]
  }
}
```

- Documentos únicos: `user_settings` (documento `user_settings/{uid}`) y `weekly_plan` (documento `weekly_plans/{uid}`). Pueden ser un objeto JSON o `null`.
- Colecciones de documentos: `custom_exercises`, `routines`, `weekly_templates`, `workouts`, `weight_entries` (subcolección `weight_logs/{uid}/entries`) y `streak_protections` (subcolección `streak_protections/{uid}/entries`). Deben ser listas JSON de documentos, cada uno con un campo `id` de tipo cadena no vacía (máximo 512 caracteres) y único en su colección.
- Opcional: `weekly_plan_versions` (subcolección `weekly_plans/{uid}/versions`, un documento por lunes de entrada en vigor). Si está, sustituye el historial del plan de la cuenta; las exportaciones anteriores, sin ella, lo dejan como está. Las rutinas que no se importaron conservan su id de Firestore en el historial.
- Del plan se importan también las semanas de descarga (`weeks[i].deload`) y `pendingPlan`: si su `effectiveFrom` ya llegó se importa como plan vigente; si es futuro queda como cambio pendiente. Una exportación sin `pendingPlan` borra el pendiente de la cuenta.
- Opcional: `achievements_seen` (documento `users/{uid}/stats/achievements`, objeto o `null`). Su mapa `seen` (logro → nivel ya celebrado) se fusiona con el de la cuenta conservando el mayor nivel; las entradas no válidas se ignoran con la incidencia `logro visto no válido`. De `user_settings` se importa también `restPushEnabled`.
- Opcional: `push_devices` (subcolección `push_subscriptions/{uid}/devices`). Los dispositivos válidos se dan de alta con sus claves y siguen recibiendo avisos sin suscribirse otra vez (si las claves VAPID son las mismas). Un endpoint repetido se actualiza. Los dispositivos no válidos se ignoran con la incidencia `dispositivo push no válido`. Las claves nunca aparecen en el informe.
- Opcional: `health_days` (subcolección `health_daily/{uid}/days`, un documento por día con id `YYYY-MM-DD`). Se fusiona por día en `zenith_health_days` con origen `import`, así que importar dos veces no duplica. Una métrica fuera de rango se descarta sin perder el resto del día; un día con id no válido se omite con la incidencia `health_days: día no válido`.
- De los entrenos se importan `routineId` (si la rutina se importó), `routineName` y el id del documento como `client_id`. De los justificantes, el motivo `injury` y su `zone`.

## 4. Comando de importación en Aether

La importación se ejecuta dentro del contenedor `app` mediante el comando Artisan `zenith:import`:

```bash
docker compose exec app php artisan zenith:import {file} --user={email} [opciones]
```

### Argumentos y opciones

| Parámetro | Tipo | Obligatorio | Descripción |
| --- | --- | --- | --- |
| `file` | Argumento | Sí | Ruta al fichero JSON de exportación dentro del contenedor. |
| `--user` | Opción | Sí | Correo electrónico de la cuenta activa en Aether que recibirá los datos. Debe tener Zenith disponible. |
| `--weight-unit` | Opción | No | Unidad de peso del origen: `kg` o `lb`. Por defecto `kg`. Si los ajustes del usuario en Firestore difieren, el informe lo avisa. |
| `--dry-run` | Opción | No | Modo simulación. Ejecuta la validación y transformación completa dentro de una transacción y emite el informe, pero revierte todos los cambios al final (`ROLLBACK`). No persiste ninguna fila. |
| `--prune` | Opción | No | Modo poda. Elimina o archiva registros de la base que fueron creados en importaciones previas pero ya no aparecen en el fichero de exportación actual. Sin esta opción, lo desaparecido se avisa en el informe pero se conserva intacto. |
| `--report` | Opción | No | Ruta donde escribir una copia del informe completo en formato JSON estructurado. Se escribe de forma atómica (`tempnam` y `rename`). No puede coincidir con el fichero de entrada ni sobrescribirlo. |

### Códigos de salida del comando

- **`0`**: Importación completada con éxito sin ninguna omisión de datos pertenecientes al propietario (`omissions = 0`).
- **`1`**: Error de validación o fallo de persistencia. Argumentos inválidos, fichero malformado, cuenta inexistente/inactiva, o excepción de base de datos. Se revierte la transacción completa (`ROLLBACK`) y no se modifica ningún dato.
- **`2`**: Importación completada, pero con incidencias que provocaron la **omisión de algún dato del propietario** (`omissions > 0`), como series incompletas, sesiones sin ejercicios válidos o límites de configuración alcanzados. Los datos válidos se conservaron o persistieron.

## 5. Orden recomendado de ejecución

Para realizar una importación limpia y segura, seguir este orden de pasos:

1. **Copia de seguridad previa de la base de datos**:
   ```bash
   docker compose exec app php artisan aether:backup # o volcado manual con pg_dump
   ```
2. **Ensayo de simulación (`--dry-run`) con generación de informe**:
   ```bash
   docker compose exec app php artisan zenith:import /ruta/export.json \
     --user=usuario@ejemplo.com \
     --weight-unit=kg \
     --dry-run \
     --report=/ruta/informe-simulacion.json
   ```
3. **Lectura e inspección del informe**:
   - Comprobar que los totales de origen coinciden con los esperados por el usuario.
   - Revisar las incidencias y el número de omisiones (`omissions`). Si hay discrepancia de unidades, evaluar si corresponde repetir con `--weight-unit=lb`.
4. **Importación real inicial (sin `--prune`)**:
   ```bash
   docker compose exec app php artisan zenith:import /ruta/export.json \
     --user=usuario@ejemplo.com \
     --weight-unit=kg \
     --report=/ruta/informe-final.json
   ```
5. **Verificación en la aplicación**:
   - Acceder a Zenith con la cuenta del usuario y comprobar historial de entrenamientos, catálogo de ejercicios propios, rutinas y proyecciones de marcas personales.
6. **Repeticiones posteriores y sincronizaciones incrementales**:
   - Si el usuario continúa usando ZenithFit y genera una exportación más reciente, se vuelve a ejecutar el comando con el nuevo fichero.
   - Si se desea que entrenamientos o rutinas eliminados en ZenithFit se eliminen o archiven en Aether, añadir `--prune`.

## 6. Cómo leer el informe

Al terminar la ejecución, el comando imprime dos tablas y un resumen de incidencias en consola, y opcionalmente escribe el fichero JSON especificado en `--report`.

### Tabla 1: Resumen por colección

```text
+--------------------+--------+---------+--------------+-------------+-----------------------+------------------+---------------+----------------------+
| Colección          | Leídos | Creados | Actualizados | Sin cambios | Omitidos (documentos) | Otro propietario | Desaparecidos | Eliminados/archivados|
+--------------------+--------+---------+--------------+-------------+-----------------------+------------------+---------------+----------------------+
```

Significado exacto de cada columna:
- **Colección**: nombre de la colección evaluada (`user_settings`, `custom_exercises`, `routines`, `weekly_plan`, `weekly_templates`, `workouts`, `weight_entries`, `streak_protections`, `exercise_snapshots`).
- **Leídos**: documentos presentes en el fichero JSON de entrada.
- **Creados**: nuevas entidades insertadas en la base de datos de Aether.
- **Actualizados**: entidades ya existentes cuya correspondencia previa cambió en el origen (distinto hash) y fueron modificadas.
- **Sin cambios**: entidades idénticas entre origen y destino (mismo hash de contenido y ajustes).
- **Omitidos (documentos)**: documentos del fichero que no se pudieron importar (por validación, límites de cuota o por pertenecer a otro propietario).
- **Otro propietario**: documentos cuyo campo `userId` no coincide con el `owner_uid` de la cabecera. Se ignoran defensivamente y no suman al contador de omisiones del usuario.
- **Desaparecidos**: entidades previamente importadas que ya no aparecen en el fichero de exportación actual.
- **Eliminados/archivados**: entidades desaparecidas que fueron eliminadas o archivadas tras solicitar la poda con `--prune`.

### Tabla 2: Conciliación de totales

```text
+---------------------------------+-------------------------+----------------------------+
| Total                           | Origen del propietario  | Destino (cuenta completa)  |
+---------------------------------+-------------------------+----------------------------+
| Sesiones de fuerza              | ...                     | ...                        |
| Sesiones de cardio              | ...                     | ...                        |
| Series principales completadas  | ...                     | ...                        |
| Entradas de peso                | ...                     | ...                        |
+---------------------------------+-------------------------+----------------------------+
```

- **Origen del propietario**: recuento bruto de elementos válidos encontrados en el fichero pertenecientes al `owner_uid`.
- **Destino (cuenta completa)**: recuento real consolidado en las tablas de Aether para esa cuenta al terminar la transacción (sesiones completadas, series principales con repeticiones mayores que cero y entradas de peso).

### Lista de incidencias (`issues`)

Cada incidencia se imprime con su tipo, número de ocurrencias y hasta 5 identificadores de origen de ejemplo:

`{tipo}: {cuenta}; ejemplos de id de origen: {id1}, {id2}...`

Relación exhaustiva de incidencias posibles en el código:

#### Documentos y estructura general
- `{coleccion}: documento de otro propietario ignorado`: documento con `userId` ajeno al `owner_uid`.
- `{entidad}: desaparecido de la exportación`: la entidad fue importada en una ejecución anterior pero ya no figura en la exportación actual.
- `{entidad}: destino compartido conservado`: entidad desaparecida que no se eliminó durante `--prune` porque su fila de destino sigue referenciada por otra entidad activa.

#### Ajustes (`user_settings`)
- `unidad de ajustes distinta de la unidad de importación`: el documento tiene `unit` (ej. `lb`) y el comando se ejecutó con `--weight-unit` opuesta (ej. `kg`).
- `ajuste inválido: {campo}`: valor corrupto, tipo incorrecto o fallo de validación en el ajuste indicado (`unit`, `effortScale`, `availableDays`, `notificationDays`, `notificationEnabled`, `restPushEnabled`, `notificationTime`, `birthDate`, `goal`, `injuries`, `description`, `height`, `targetWeight`).
- `objetivo semanal acotado`: el valor `weeklyTarget` estaba fuera del rango 1–7 y se ajustó a los límites.

#### Ejercicios y catálogo (`custom_exercises` y `exercise_snapshots`)
- `custom_exercises: instantánea ausente`: el documento carece de nombre, grupo muscular o equipamiento.
- `custom_exercises: colisión exacta con otro ejercicio propio`: coincide en nombre normalizado, músculo y equipamiento con otro ejercicio propio ya existente pero con distinto identificador.
- `custom_exercises: límite de ejercicios propios`: se alcanzó el límite máximo configurado (`config('zenith.max_custom_exercises')`, 500 por cuenta).
- `alias de ejercicio ambiguo`: dos ejercicios de origen intentan registrar el mismo `exerciseId` alternativo.
- `nombre de ejercicio excede límite; no se recorta para resolver`: el nombre supera los 160 caracteres; no se recorta para evitar resolver erróneamente una coincidencia de catálogo.
- `músculo desconocido`: valor anatómico no reconocido en la tabla de mapeo; se normaliza al código `'other'`.
- `equipamiento desconocido`: tipo de material no reconocido; se normaliza al código `'other'`.
- `instantánea incompleta completada desde ejercicio resuelto`: un entrenamiento antiguo tenía campos vacíos en el ejercicio y se completaron a partir del catálogo resuelto.
- `referencia sin ejercicio ni instantánea`: una rutina o entrenamiento referencia un ejercicio inexistente sin aportar datos para reconstruirlo.
- `coincidencia exacta múltiple; se usa catálogo del sistema`: coincidencia ambigua entre catálogo del sistema y ejercicios propios; se prioriza el ejercicio del sistema.
- `ejercicio creado desde instantánea`: se dio de alta un nuevo ejercicio propio a partir de la instantánea histórica de una sesión o rutina.
- `límite de ejercicios desde instantánea`: no se pudo crear el ejercicio desde la instantánea por superar el cupo máximo de ejercicios propios.

#### Rutinas (`routines`)
- `routines: nombre ausente`: rutina sin nombre válido.
- `routines: límite de rutinas`: se alcanzó el límite máximo de rutinas (`config('zenith.max_routines')`, 200).
- `alternativas inválidas`: el campo `alternatives` no es una lista válida.
- `alternativa inválida`: un elemento de la lista de alternativas no es válido.
- `límite de opciones de rutina`: se supera el máximo de opciones por hueco (5 opciones: 1 principal y 4 alternativas).
- `opción de rutina repetida`: el mismo ejercicio aparece más de una vez en el mismo hueco.
- `hueco de rutina sin opciones`: ningún ejercicio del hueco pudo ser resuelto.
- `lista inválida: routine.drops`: la lista de descensos de una serie no es válida.
- `límite: routine.drops`: se descartan descensos que superan el límite de 14 por serie (`max_drops_per_set`).
- `descensos de serie planificada normal descartados`: una serie con `setKind = 'normal'` contenía descensos; se descartaron.
- `tipo de serie desconocido`: valor distinto de `W`, `R` o `F`; se normaliza a `R`.
- `clase de serie desconocida`: valor distinto de `normal` o `dropset`; se normaliza a `normal`.
- `dropset de calentamiento convertida a trabajo`: una serie combinaba calentamiento (`W`) y serie descendente (`dropset`); se convierte a serie de trabajo (`R`).

#### Plan semanal y plantillas (`weekly_plan` y `weekly_templates`)
- `{entidad}: semanas inválidas`: la estructura de semanas no es un array o lista válida.
- `{entidad}: número de semanas inválido`: el número de semanas no es un entero válido.
- `número de semanas acotado`: el número de semanas supera el límite permitido (1–12) y se ajustó.
- `semana fuera del plan descartada`: semana con índice superior al número de semanas acotado.
- `semana inválida convertida en descanso`: semana no formateable convertida en días de descanso.
- `día de plan inválido`: clave de día distinta de 0 a 6.
- `rutina no importada convertida en descanso`: la rutina programada no existe o no pudo importarse; el día queda como descanso.
- `weekly_templates: límite de plantillas`: se superó el límite de plantillas guardadas (`config('zenith.max_schedule_templates')`, 50).
- `weekly_templates: nombre ausente`: plantilla sin nombre.
- `plan antiguo anclado al lunes de la exportación`: plan legacy sin fecha de inicio explícita; se ancla al lunes de la fecha de exportación.
- `weekly_plan: fecha inicial inválida`: fecha inicial no válida en el plan activo.

#### Entrenamientos (`workouts`)
- `workouts: fecha u horas inválidas`: fecha o marcas horarias inexistentes o con formato incorrecto.
- `workouts: sesión futura`: entrenamiento con fecha de inicio o fin posterior al instante actual.
- `workouts: tipo de sesión desconocido`: tipo distinto de `strength` o `cardio`.
- `escala de esfuerzo inválida; se usa ajuste de cuenta`: escala distinta de `rpe` o `rir`; se adopta la preferencia configurada en la cuenta.
- `workouts: nombre ausente`: sesión sin título ni nombre.
- `workouts: duración de cardio inválida`: sesión de cardio sin duración válida o menor a 1 minuto.
- `workouts: sin series completadas importables`: sesión de fuerza que no contiene ninguna serie con repeticiones efectivas mayores que cero.
- `ejercicio de sesión omitido`: ejercicio de un entrenamiento que no pudo resolverse en el catálogo ni crearse por instantánea.
- `duración de sesión acotada`: la duración entre inicio y fin supera el máximo configurado (`config('zenith.max_workout_hours')`); se acota el fin de sesión.
- `serie incompleta omitida`: serie sin repeticiones válidas (nulas o no numéricas).
- `hora de serie acotada al intervalo`: la marca temporal de una serie quedaba fuera del intervalo inicio–fin del entrenamiento; se acotó al extremo más próximo.
- `hora de serie inválida; se usa fin de sesión`: timestamp de serie malformado; se asigna la hora de finalización del entrenamiento.
- `descenso incompleto omitido`: descenso de dropset sin repeticiones válidas.
- `descensos de serie normal descartados`: serie normal con descensos en Firestore; se ignoran los descensos.
- `duración de cardio acotada`: la duración de cardio excede el límite de horas configurado.
- `tipo de cardio desconocido`: actividad cardiovascular no reconocida; se asigna `'other'`.
- `campos de cardio contradictorios: {campo}`: el documento contiene variantes con valores numéricos distintos (ej. `duration` frente a `durationMinutes`); se omite el dato ambiguo.
- `alias de campo de cardio usado: {alias}`: se utilizó un campo alternativo documentado (ej. `durationMinutes`).

#### Pesaje y justificantes (`weight_entries` y `streak_protections`)
- `weight_entries: fecha o peso inválido`: identificador no corresponde a fecha `YYYY-MM-DD` o valor de peso inválido/negativo.
- `hora de pesaje inválida`: hora con formato distinto de `HH:MM`.
- `streak_protections: fecha inválida`: identificador no corresponde a una fecha `YYYY-MM-DD` válida.
- `motivo de justificante desconocido`: motivo distinto de `sick`, `vacation`, `personal` o `other`; se normaliza a `'other'`.

#### Genéricas de validación de campos
- `valor inválido: {campo}`, `entero inválido: {campo}`, `peso inválido`, `texto inválido: {campo}`, `lista inválida: {campo}`, `elemento inválido: {campo}`, `límite: {campo}`.
- `precisión ajustada: {campo}`: decimal redondeado a los decimales admitidos.
- `texto recortado: {campo}`: texto que superaba la longitud máxima y fue truncado al límite permitido.
- `hora local inexistente`: hora coincidente con el salto primaveral de horario de verano en la zona del usuario.
- `hora local ambigua`: hora coincidente con la repetición otoñal de cambio de hora; no se adivina el huso.

### Estructura del fichero JSON de informe (`--report`)

El fichero generado por `--report` contiene un objeto con las siguientes claves:
- `weight_unit`: unidad utilizada (`kg` o `lb`).
- `dry_run`: booleano indicando si fue simulación.
- `prune`: booleano indicando si se solicitó poda.
- `collections`: mapa de contadores por colección (`read`, `created`, `updated`, `unchanged`, `omitted`, `foreign`, `missing`, `pruned`).
- `issues`: mapa ordenado por tipo de incidencia, conteniendo `count` y `examples` (lista de hasta 5 identificadores de origen).
- `omissions`: entero con el recuento total de omisiones de datos del propietario.
- `source_totals`: mapa con los totales calculados en el origen (`strength_sessions`, `cardio_sessions`, `completed_sets`, `weight_entries`).
- `destination_totals`: mapa con los totales reales consolidados en la base de datos de la cuenta.

> [!NOTE]
> En la tabla `migration_runs.summary`, las incidencias se persisten con `examples: []` para evitar almacenar identificadores o cadenas de usuario en la base de datos de auditoría técnica. El fichero emitido por `--report` sí incluye los ejemplos para facilitar la depuración al operador.

## 7. Reglas de transformación por colección

### 7.1. Ajustes de usuario (`user_settings`)
- Mapea a la tabla `zenith_user_settings` de la cuenta.
- Convierte `height` aceptando formatos textuales (ej. `"175 cm"`) a `height_cm` decimal (máximo 300 cm, 1 decimal).
- Convierte `targetWeight` aplicando el factor de conversión según `--weight-unit` (si es `lb`, multiplica por `0.45359237` y redondea a 2 decimales con redondeo half-up).
- Valida fechas de nacimiento (`birthDate`) entre `1900-01-01` y la fecha actual en la zona horaria del usuario.
- Acota `weeklyTarget` al rango 1 a 7 en `weekly_workout_goal`.
- `mcpKey`, `mcpCreatedAt`, `mcpRevokedAt` y `theme` se descartan y nunca se almacenan.
- Esta colección nunca se elimina con `--prune`.

### 7.2. Catálogo y ejercicios propios (`custom_exercises`)
- Mapea a `zenith_exercises` con `owner_user_id = user->id` y `system_key IS NULL`.
- Nombre: trim, sin recortar silenciosamente si excede 160 caracteres (se descarta para evitar colisiones erróneas).
- Normalización anatómica: `PECHO` -> `chest`, `ESPALDA` -> `back`, `PIERNAS` -> `legs`, `HOMBROS` -> `shoulders`, `BRAZOS` -> `arms`, `CORE` -> `core`, otros -> `other`.
- Normalización de equipamiento: `BARRA` -> `barbell`, `MANCUERNA` -> `dumbbell`, `CABLE` -> `cable`, `MÁQUINA`/`MAQUINA` -> `machine`, `PESO CORPORAL` -> `bodyweight`, otros -> `other`.
- Control de colisiones: si ya existe un ejercicio propio con el mismo nombre normalizado, músculo y equipamiento, se reutiliza su ID sin duplicar. Si colisiona con otro ejercicio distinto, se omite.
- Soporte de instantáneas (`exercise_snapshots`): si un entrenamiento o rutina hace referencia a un ejercicio que no existe en el catálogo ni en ejercicios propios pero aporta instantánea (`name`, `muscle`, `type`), se crea automáticamente un ejercicio propio para conservar la integridad histórica.

### 7.3. Rutinas (`routines`)
- Mapea a `zenith_routines`, `zenith_routine_slots`, `zenith_routine_slot_options` y `zenith_routine_sets`.
- Descompone la lista de ejercicios de Firestore en huecos ordenados (`position`).
- Cada hueco resuelve su ejercicio principal y hasta 4 alternativas (máximo 5 opciones). Si un ejercicio se repite dentro del mismo hueco, se deduplica.
- Las series planificadas se normalizan a `set_type` (`W`, `R`, `F`) y `set_kind` (`normal`, `dropset`).
- Las dropsets de calentamiento (`W`) se convierten forzosamente a trabajo (`R`).
- Los pesos objetivo se convierten a kilogramos según `--weight-unit`.
- En caso de reimportación, se actualiza el documento completo incrementando `version` y reemplazando huecos y series.

### 7.4. Plan semanal y plantillas (`weekly_plan` y `weekly_templates`)
- Mapea a `zenith_training_schedules` (`kind = 'active'` para el plan y `kind = 'template'` para plantillas) y `zenith_training_schedule_days`.
- Admite tanto el formato plano antiguo (claves de día `"0"` a `"6"`) como el formato moderno multisemana (`weeksCount` y matriz de semanas).
- Acota las semanas entre 1 y 12 (`max_schedule_weeks`).
- Los días con rutinas no importadas o inexistentes se convierten de forma segura en días de descanso (`null`).
- En el plan activo, si no existe fecha de inicio (`startDate`), se ancla al lunes de la semana de exportación. En importaciones repetidas, se conserva el primer anclaje inferido para no desplazar el ciclo de semanas.
- El plan activo nunca se elimina con `--prune`.

### 7.5. Entrenamientos (`workouts`)
- Mapea a `zenith_workouts`, `zenith_workout_exercises`, `zenith_workout_sets` y `zenith_cardio_details`.
- Estado siempre consolidado como `completed`. No se admiten sesiones futuras.
- La fecha local (`local_date`) y los instantes UTC (`started_at`, `completed_at`) se calculan a partir de la fecha y horas locales evaluadas en la zona horaria del usuario (`user_preferences.timezone`). Si una sesión cruza la medianoche (`endTime < startTime`), el fin de sesión se sitúa en el día posterior.
- Fuerza: cada ejercicio guarda instantáneas inmutables (`exercise_name_snapshot`, `muscle_code_snapshot`, `equipment_code_snapshot`). Solo se importan series con repeticiones completadas (`reps > 0`). Los descensos de dropsets se vinculan jerárquicamente con `parent_set_id`.
- Cardio: guarda duración en segundos (mínimo 60 s), distancia en metros, calorías, pulsaciones medias y pasos. Mapea actividades (`CINTA` -> `treadmill`, `CORRER` -> `running`, `CICLISMO` -> `cycling`, `BICI ESTÁTICA` -> `stationary_bike`, `REMO` -> `rowing`, `ELÍPTICA` -> `elliptical`, `CAMINAR` -> `walking`). Soporta alias numéricos (`durationMinutes`, `distanceKm`, `avgHeartRate`).
- Al terminar la importación de todas las sesiones, se invoca `RebuildPersonalBests` para regenerar las mejores marcas (1RM) de toda la cuenta.

### 7.6. Peso corporal (`weight_entries`)
- Mapea a `zenith_body_weight_entries`.
- El ID de documento es la fecha local `YYYY-MM-DD`. Clave única `[user_id, log_date]`: una sola entrada por día.
- El peso se convierte a kilogramos con redondeo a 2 decimales (`weight_kg`).
- La hora (`time`), si está presente, se combina con la fecha en la zona horaria del usuario para fijar `measured_at` en UTC.

### 7.7. Justificantes de racha (`streak_protections`)
- Mapea a `zenith_streak_protections`.
- El ID de documento es la fecha `YYYY-MM-DD`.
- Motivo normalizado a `sick`, `vacation`, `personal` u `other`.

## 8. Qué pasa al repetir la importación

La repetición está garantizada mediante la tabla común `migration_id_mappings`:
1. Cada entidad importada almacena un hash SHA-256 de su contenido canónico (`source_hash`).
2. Al ejecutar el comando por segunda vez con el mismo fichero:
   - Se recalculan los hashes.
   - Al coincidir con la fila de mapeo existente y encontrarse el registro de destino, la entidad se cuenta como **`Sin cambios` (`unchanged`)**.
   - No se ejecuta ninguna consulta de inserción ni actualización (`created = 0`, `updated = 0`).
   - Los identificadores UUID de las tablas de Aether se conservan exactamente iguales.
3. Si un documento cambió en Firebase:
   - El hash difiere; se ejecuta una actualización en base de datos (`updated + 1`).
   - Se conserva el UUID cabecera de la entidad (ej. el `workout_id` o `routine_id`) y se incrementa su contador `version`.
   - Sus filas hijas (series, ejercicios de sesión o huecos de rutina) se reemplazan atómicamente bajo el mismo padre.
4. Si se añade una nueva entidad en Firebase:
   - No existe correspondencia previa; se inserta como nueva fila (`created + 1`) y se registra en `migration_id_mappings`.
5. Comportamiento ante documentos que desaparecen de Firebase:
   - **Sin `--prune` (comportamiento predeterminado)**: la entidad se cuenta en la columna `Desaparecidos` (`missing`) y se notifica con la incidencia `{entidad}: desaparecido de la exportación`. Los datos en Aether permanecen intactos.
   - **Con `--prune`**:
     - `workouts`, `weight_entries` y `streak_protections` desaparecidos se eliminan de la base de datos (`pruned + 1`).
     - `routines` y `weekly_templates` desaparecidas se archivan (`is_active = false`) y se marcan como borradas lógicamente (`deleted_at`). En rutinas, también se eliminan sus asignaciones en planes semanales.
     - `custom_exercises` desaparecidos se desactivan (`is_active = false`). Si no están en uso en ningún entrenamiento o rutina activa, se borran lógicamente (`deleted_at`); si están en uso histórico, se conservan archivados para preservar la integridad referencial.
     - La correspondencia en `migration_id_mappings` no se destruye: se conserva como lápida (*tombstone*) con `source_hash = null`. Si el documento reapareciese en una exportación futura, podrá volver a importarse limpiamente.
     - `user_settings` y `weekly_plan` nunca se eliminan con `--prune`.

## 9. Límites conocidos y consideraciones operativas

1. **Datos sintéticos vs. producción**: el importador ha sido probado exhaustivamente con casos de borde sintéticos. Hasta que no se ejecute una simulación con la exportación real de Firestore del propietario, pueden aparecer cadenas o formatos imprevistos en campos libres de notas o nombres.
2. **Memoria y tamaño de exportación**: el comando decodifica el JSON completo en memoria. Para exportaciones con miles de entrenamientos a lo largo de varios años, el contenedor `app` debe disponer del límite de memoria adecuado en PHP CLI (mínimo 256 MB o 512 MB).
3. **Bloqueo pesimista de cuenta**: la importación bloquea la fila del usuario (`lockForUpdate()`) durante toda la transacción para evitar colisiones con peticiones HTTP simultáneas del mismo usuario. Se recomienda realizar la importación cuando el usuario no esté registrando sesiones activas en el frontend.
4. **Logros**: como los contadores de logros en ZenithFit eran inconsistentes, `zenith_achievements` no se toca durante la importación. Si se desea recalcular logros tras importar el historial completo, el usuario o el operador pueden invocar la sincronización correspondiente desde la API (`POST /api/v1/zenith/achievements/sync`) o consola.

## Riesgos aceptados tras la revisión de seguridad

- **Claves JSON duplicadas**: si el fichero tuviera dos veces la misma clave dentro de un objeto (por ejemplo dos `workouts` en `collections`), solo se leería la última, y con `--prune` lo que solo estuviera en la primera se trataría como desaparecido. El script de exportación no puede producirlo; no edites el fichero a mano y haz siempre una simulación antes de usar `--prune`. Es el mismo riesgo aceptado en el importador de Flowt.
- **La poda nunca borra lo que no creó el importador**: si al importar se reutilizó un pesaje, un justificante o un ejercicio que ya existía en Zenith (creado desde la aplicación), `--prune` no lo elimina aunque desaparezca de la exportación; solo lo informa.
- **Verificación**: el importador solo se ha probado con datos sintéticos y el script de exportación no se ha ejecutado contra Firebase.
