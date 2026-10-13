# 0010 — Catálogo, rutinas y unidades de Zenith

- Estado: aceptada
- Fecha: 2026-10-14
- Alcance: Zenith (ajustes, catálogo, rutinas, peso corporal, entregas 8.1 a 8.4 y Fase 9)
- Origen: Zenith 8.1 (D) — Inventario de la aplicación actual y decisiones de diseño

## Contexto

El módulo Zenith de `aether-backend` sustituye a la aplicación existente ZenithFit (React 19 + Firebase Firestore y worker Python de penalizaciones). El inventario funcional y de datos de dicha aplicación (`docs/zenith/inventario-legacy.md`) identificó divergencias estructurales frente a los estándares de arquitectura de `aether-backend`:

1. La aplicación actual acumula rutinas y entrenamientos en documentos desnormalizados con arrays heterogéneos y anidados, carentes de validación de esquema e integridad referencial en Firestore.
2. Los pesos carecen de unidad canónica garantizada en persistencia; aunque el modelo documentaba kilogramos, la interfaz permitía alternar a libras y el hook persistía el número introducido sin conversión explícita.
3. El catálogo combina 35 ejercicios estáticos con ejercicios personalizados en colecciones independientes, utilizando cadenas en español en mayúsculas (`PECHO`, `MÁQUINA`) y claves efímeras.
4. Las marcas personales no se guardan en la colección `personalBests` prevista en reglas, sino que se calculan al vuelo en la interfaz, mientras que los contadores de logros en `users/{uid}/stats` sufren inconsistencias y pérdidas de datos durante sincronizaciones retroactivas.
5. El cliente y el worker discrepan en la fecha que rige un entrenamiento para el cálculo de rachas (`createdAt` de sincronización frente a `date` textual en `Europe/Madrid`).
6. El worker ejecuta transferencias directas sobre las huchas de Flowt para cobrar multas por entrenamientos no realizados, vulnerando el principio de aislamiento modular e independencia de satélites (`PROJECT.md`).

Para implementar la entrega 8.1 sobre bases sólidas (`database/migrations/2026_10_14_100000_create_zenith_catalogue_and_routines.php` y `config/zenith.php`), se hace necesario resolver formalmente la división de entregas, la normalización del modelo relacional, las unidades de almacenamiento y las reglas de negocio esenciales.

## Alternativas

1. **Estrategia y alcance de entregas**:
   - *Alternativa A*: Construir todo el módulo Zenith en un único bloque monolítico, incluyendo entrenamientos, racha, logros, penalizaciones con Flowt y el importador. Descartada: inmanejable en verificación, riesgo de regresiones y contraria al principio de entregas pequeñas y verificables (`PLAN.md`, `CONTRIBUTING.md`).
   - *Alternativa B*: Descomponer Zenith en cuatro entregas incrementales (8.1 a 8.4), posponiendo las penalizaciones económicas con Flowt a la Fase 9 (Ecosistema). Aceptada.

2. **Unidades de almacenamiento de peso**:
   - *Alternativa A*: Guardar cada peso en la unidad activa del usuario (`kg` o `lb`) e incluir una columna indicativa de unidad en cada tabla o registro. Descartada: añade sobrecarga innecesaria en consultas agregadas, distorsiona cálculos de volumen y marcas personales (1RM), y propicia errores por mezclas de unidades.
   - *Alternativa B*: Almacenar todos los pesos en una unidad canónica del dominio (`kg`) en base de datos y tratar `weight_unit` exclusivamente como preferencia de presentación visual del cliente. Aceptada.

3. **Estructura y gestión del catálogo de ejercicios**:
   - *Alternativa A*: Mantener ejercicios predefinidos en ficheros de configuración estáticos y fusionar automáticamente ejercicios con nombres parecidos introducidos por usuarios. Descartada: impide referencias relacionales por clave foránea y fusionar nombres puede desvirtuar ejercicios con biomecánica, agarre o rango de movimiento distintos.
   - *Alternativa B*: Tabla unificada `zenith_exercises` con `system_key` inmutable para los 35 ejercicios del sistema, propiedad estricta por cuenta (`owner_user_id`) en ejercicios propios, prohibición de fusiones automáticas, archivado lógico en lugar de borrado físico, y normalización a códigos estables en inglés (`chest`, `barbell`...). Aceptada.

4. **Modelado de rutinas**:
   - *Alternativa A*: Mantener la estructura legacy de arrays JSON embebidos dentro de un único registro de rutina. Descartada: impide integridad referencial con el catálogo de ejercicios, dificulta restricciones a nivel de base de datos y complica consultas analíticas.
   - *Alternativa B*: Normalización relacional estricta en huecos (`zenith_routine_slots`), opciones (`zenith_routine_slot_options`: posición 0 principal y hasta 4 alternativas) y series planificadas (`zenith_routine_sets`), protegiendo el guardado de la rutina completa mediante control de versiones optimista (`version` en `zenith_routines`). Aceptada.

5. **Series descendentes (dropsets)**:
   - *Alternativa A*: Permitir número indefinido de descensos en estructuras dinámicas no acotadas. Descartada: riesgo de degradación de rendimiento y datos malformados.
   - *Alternativa B*: Tipado explícito mediante `set_kind` (`normal`, `dropset`) y `planned_drops` con tope máximo de 14 descensos (`max_drops_per_set`), restringiendo que una serie de calentamiento (`W`) no pueda ser dropset. Aceptada.

6. **Periodicidad y zona horaria del peso corporal**:
   - *Alternativa A*: Permitir múltiples pesajes intradiarios con timestamps arbitrarios. Descartada: rompe la serie temporal de seguimiento diario consolidada en la aplicación original.
   - *Alternativa B*: Una única entrada por día local del usuario (`log_date`) según la zona horaria de Platform (`user_preferences.timezone`), siempre en kilogramos. Aceptada.

7. **Perfil de entrenamiento y ajustes de usuario**:
   - *Alternativa A*: Duplicar ajustes de apariencia (tema, idioma) en Zenith y migrar la clave de integración MCP heredada (`mcpKey`). Descartada: viola la centralización de identidad de Platform y propaga mecanismos de integración ad-hoc obsoletos.
   - *Alternativa B*: Aislar las métricas deportivas y de entrenamiento en `zenith_user_settings` (con objetivo semanal por defecto en 4, escala RPE/RIR y datos físicos) y delegar preferencias globales a Platform; no migrar `mcpKey`. Aceptada.

8. **Marcas personales (PRs)**:
   - *Alternativa A*: Crear una tabla `zenith_personal_bests` alimentada por el cliente. Descartada: la aplicación legacy nunca escribió en esa colección, y almacenar tablas estáticas de PRs genera desincronizaciones si se corrigen o eliminan entrenamientos pasados.
   - *Alternativa B*: Definir las marcas personales como proyecciones deterministas reconstruibles a partir de series completadas que no sean de calentamiento, aplicando la fórmula de Epley. Queda para la entrega 8.2. Aceptada.

9. **Fecha canónica del entrenamiento**:
   - *Alternativa A*: Mantener la discrepancia actual entre cliente (`createdAt`) y worker (`date`). Descartada: provoca desajustes en el cómputo de racha ante sincronizaciones offline o tardías.
   - *Alternativa B*: Fijar como fuente de verdad la fecha efectiva de inicio del entrenamiento en la zona horaria local del usuario. Aplazada a 8.2 y 8.3. Aceptada.

10. **Persistencia de logros**:
    - *Alternativa A*: Contadores mutables en una tabla agregada como única fuente de verdad. Descartada: propensa a corrupción y reseteos inadvertidos.
    - *Alternativa B*: Contadores y estados derivados y reconstruibles desde las fuentes de verdad de dominio. Aplazada a 8.3. Aceptada.

## Decisión

Se aprueban formalmente las diez decisiones siguientes para el módulo Zenith:

1. **Plan de entregas de Zenith**:
   - **8.1**: Ajustes y perfil de entrenamiento, catálogo de ejercicios, rutinas y peso corporal.
   - **8.2**: Entrenamientos (fuerza y cardio, borrador con concurrencia optimista), series descendentes, marcas personales y volumen total.
   - **8.3**: Planificación semanal rotativa y plantillas, motor de racha y justificantes, y sistema de logros.
   - **8.4**: Importador repetible e idempotente desde una exportación de Firebase.
   - **Fase 9 (Ecosistema)**: Las penalizaciones económicas entre Zenith y Flowt no pertenecen a Zenith; se trasladan a la fase de integración entre aplicaciones.
   *Porqué*: Permite construir el módulo de forma acumulativa y verificable: 8.1 sienta los cimientos de catálogo y plantillas que los entrenamientos de la 8.2 necesitan; la racha y logros de la 8.3 requieren entrenamientos ya persistidos; y la importación de la 8.4 exige que el esquema completo esté congelado y probado. Aislar las penalizaciones respeta el desacoplamiento estricto exigido en `PROJECT.md` y `AGENTS.md`, donde los satélites (Flowt y Zenith) nunca acceden directamente entre sí ni comparten base de datos.

2. **Unidades de peso canónicas en kilogramos**:
   Los pesos se guardan **siempre en kilogramos** (`kg`) en todas las tablas (`zenith_user_settings`, `zenith_routine_sets`, `zenith_body_weight_entries` y futuras tablas de entrenamiento). La columna `weight_unit` en `zenith_user_settings` es únicamente una preferencia de presentación para la interfaz (`kg` o `lb`). Debido a que la aplicación actual no garantiza en qué unidad persistió los datos históricos de cada usuario, el importador (8.4) no asumirá una unidad por defecto y deberá consensuar la regla de conversión con el propietario antes de procesar la exportación.
   *Porqué*: Garantiza coherencia en análisis, sumatorios de volumen, proyecciones de 1RM y series temporales sin conversiones mixtas en la base de datos, evitando pérdidas de precisión por redondeos acumulativos.

3. **Catálogo de ejercicios y estabilidad**:
   - Los 35 ejercicios predefinidos del sistema conservan un identificador estable (`system_key`, por ejemplo `bench-press`), con `owner_user_id IS NULL`.
   - Los ejercicios propios pertenecen de forma estricta a la cuenta que los creó (`owner_user_id`).
   - Queda prohibido fusionar nombres parecidos de forma automática.
   - Un ejercicio en uso se archiva lógicamente (`is_active = false`, `deleted_at`) en lugar de eliminarse físicamente de la base de datos.
   - Los grupos musculares y tipos de equipamiento se normalizan a códigos estables en inglés: músculos `chest`, `back`, `legs`, `shoulders`, `arms`, `core`, `other`; equipamiento `barbell`, `dumbbell`, `cable`, `machine`, `bodyweight`, `other`.
   *Porqué*: Las claves del sistema aseguran estabilidad para seeds y migraciones; el aislamiento por cuenta previene contaminación de bibliotecas personales; no fusionar nombres preserva la especificidad del ejercicio elegido por el atleta; el borrado lógico mantiene la integridad histórica de rutinas y entrenamientos previos; y los códigos en inglés estandarizan el contrato técnico frente a cadenas arbitrarias de la interfaz legacy.

4. **Normalización de rutinas y control de concurrencia**:
   Las rutinas se estructuran en tablas relacionales normalizadas: `zenith_routines`, huecos (`zenith_routine_slots`), opciones (`zenith_routine_slot_options`: posición 0 ejercicio principal y hasta cuatro alternativas en posiciones 1 a 4) y series planificadas (`zenith_routine_sets`). La modificación de una rutina se realiza enviando el documento completo; la cabecera incluye una columna `version` (entero, por defecto 1) que se incrementa en cada guardado, respondiendo HTTP 409 Conflict si la versión aportada por el cliente no coincide con la de base de datos.
   *Porqué*: Permite validar claves foráneas contra `zenith_exercises`, aplicar restricciones `CHECK` a nivel de base de datos e impide sobrescrituras accidentales (lost updates) si el usuario edita la misma rutina desde dispositivos o sesiones concurrentes.

5. **Modelado de series descendentes (dropsets)**:
   Se modelan en `zenith_routine_sets` mediante la clase de serie (`set_kind`: `'normal'` o `'dropset'`) y el número de descensos planificados (`planned_drops`), con un tope máximo de 14 descensos (`max_drops_per_set = 14` en `config/zenith.php`, idéntico al límite defensivo del cliente legacy). Se impone la restricción de que una serie descendente no puede ser de calentamiento (`set_type <> 'W'`).
   *Porqué*: Se ajusta a la práctica deportiva real (los dropsets son series de alta intensidad dirigidas a fatiga metabólica, incompatibles con series de aproximación o calentamiento) y previene estructuras desproporcionadas manteniendo compatibilidad con la experiencia original.

6. **Periodicidad y zona horaria del peso corporal**:
   Se permite exactamente una entrada por día local del usuario (`zenith_body_weight_entries`, con restricción única sobre `[user_id, log_date]`), evaluada de acuerdo con la zona horaria de Platform (`user_preferences.timezone`). El peso se almacena obligatoriamente en kilogramos (`weight_kg`).
   *Porqué*: El peso corporal presenta fluctuaciones circadianas y su control exige una serie temporal diaria limpia para estimar deltas y medias móviles sin duplicidades intradiarias ni distorsiones por cambios de huso horario.

7. **Aislamiento de perfil de entrenamiento y ajustes**:
   Los parámetros deportivos (`height_cm`, `birth_date`, `goal`, `injuries`, `description`, `available_days`, `target_weight_kg`, `effort_scale` con valores `'rpe'` o `'rir'`, y `weekly_workout_goal` con valor por defecto 4) residen en `zenith_user_settings`. El tema, el idioma y la zona horaria pertenecen a `user_preferences` de Platform. La clave MCP heredada de ZenithFit (`mcpKey`) no se migra al backend.
   *Porqué*: Preserva la frontera de dominios entre identidad transversal (Platform) y negocio atlético (Zenith), descartando credenciales de asistentes no reguladas por la arquitectura actual.

8. **Marcas personales como proyecciones reconstruibles**:
   Dado que la aplicación actual nunca persistió datos en la colección `personalBests`, en el backend las marcas personales no serán un registro estático mutable, sino una proyección determinista y reconstruible a partir de las series completadas que no sean de calentamiento (`set_type <> 'W'`), utilizando la fórmula de Epley observada en el cliente: `round(peso × 36 / (37 − min(repeticiones, 30)))` (o el peso directo si repeticiones = 1). Su desarrollo queda para la entrega 8.2.
   *Porqué*: Elimina tablas huérfanas desincronizadas y garantiza que los récords reflejen en todo momento los entrenamientos realmente ejecutados, permitiendo recálculos automáticos ante ediciones o anulaciones de sesiones.

9. **Fecha efectiva del entrenamiento como fuente canónica**:
   Frente a la divergencia legacy (el cliente agrupaba la racha por `createdAt` y el worker evaluaba por `date`), en el backend la fecha rectora del entrenamiento será la **fecha efectiva de inicio** en la zona horaria del usuario. Esta diferencia deliberada se implementará en las entregas 8.2 (persistencia) y 8.3 (racha).
   *Porqué*: La fecha y hora de inicio físico de la sesión representa el hecho real del entrenamiento, eliminando discrepancias debidas a demoras de sincronización, conectividad intermitente o sesgos de husos horarios arbitrarios.

10. **Contadores de logros derivados y reconstruibles**:
    Los contadores y estados de logros (equivalentes a `users/{uid}/stats`) se tratarán como datos derivados y reconstruibles a partir del histórico de sesiones, pesajes y rachas, no como la única copia de la verdad. Su implementación corresponde a la entrega 8.3.
    *Porqué*: Evita la corrupción y desincronización observadas en la aplicación actual durante las sincronizaciones retroactivas, garantizando auditoría e integridad permanente.

## Consecuencias

- **Esquema de base de datos fijado (8.1)**: La migración `database/migrations/2026_10_14_100000_create_zenith_catalogue_and_routines.php` materializa íntegramente las tablas `zenith_user_settings`, `zenith_exercises`, `zenith_routines`, `zenith_routine_slots`, `zenith_routine_slot_options`, `zenith_routine_sets` y `zenith_body_weight_entries`.
- **Configuración y límites de dominio**: `config/zenith.php` formaliza las cuotas del módulo:
  - `max_custom_exercises = 500`
  - `max_routines = 200`
  - `max_slots_per_routine = 50`
  - `max_options_per_slot = 5` (principal y 4 alternativas)
  - `max_sets_per_slot = 30`
  - `max_drops_per_set = 14`
- **Desacoplamiento arquitectónico**: Se elimina la dependencia directa entre Zenith y Flowt; la evaluación económica de multas pasa a diseñarse en la Fase 9 a través de eventos de integración o servicios orquestadores del ecosistema.
- **Preparación de la migración (8.4)**: El importador de la 8.4 dispondrá de especificaciones claras para mapear ejercicios, descartar `mcpKey`, acordar la unidad de pesajes con el usuario y normalizar planes y plantillas.
- **Concurrencia segura**: El cliente deberá manejar respuestas HTTP 409 Conflict en la edición de rutinas si otro dispositivo actualizó la versión previamente.

## Verificación y documentación

- Comprobación estática de coherencia entre este ADR, `docs/zenith/inventario-legacy.md`, la migración `2026_10_14_100000_create_zenith_catalogue_and_routines.php` y `config/zenith.php`.
- Documentos actualizados:
  - `docs/zenith/inventario-legacy.md` (creado).
  - `docs/decisions/0010-zenith-catalogo-rutinas-y-unidades.md` (creado).
  - `docs/decisions/README.md` (enlace al ADR incorporado).
  - `docs/README.md` (enlace al inventario de Zenith incorporado).
