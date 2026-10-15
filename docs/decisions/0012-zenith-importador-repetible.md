# 0012 — Importador repetible de Zenith desde exportación de Firebase

- Estado: aceptada
- Fecha: 2026-10-14
- Alcance: Zenith (importación, trazabilidad de migraciones y entrega 8.4)
- Origen: Zenith 8.4 — Importador repetible de ZenithFit

## Contexto

El módulo Zenith sustituye a la aplicación ZenithFit (React 19 + Firebase Firestore). Durante el desarrollo de las entregas 8.1, 8.2 y 8.3 se implementaron las tablas relacionales del catálogo, rutinas, entrenamientos, marcas, planes semanales, racha y logros en PostgreSQL.

Para la entrega 8.4 (importador) se identificaron varios condicionantes críticos:
1. **Convivencia prolongada**: ZenithFit sigue en uso activo por parte del propietario. No existe una ventana de corte inmediata ni autorización para apagar la base de datos de origen. La migración de datos debe poder ejecutarse múltiples veces a medida que se generen nuevos entrenamientos en Firebase.
2. **Sin acceso directo a Firebase**: integrar el SDK de Firebase Admin en el backend de Laravel introduciría dependencias externas innecesarias, credenciales de Google Cloud en el servidor de la API y riesgo de escrituras o lecturas accidentales sobre Firestore en producción.
3. **Ambigüedad en unidades de peso históricas**: en la aplicación original, el modelo documentaba kilogramos, pero la interfaz permitía alternar a libras y el cliente guardaba directamente el valor numérico del formulario sin conversión forzosa. No es posible deducir con certeza algorítmica si un registro histórico está en kilogramos o libras sin confirmación del propietario.
4. **Logros provisionales y marcas no persistidas**: la colección `personalBests` de Firestore nunca tuvo escrituras cliente reales (se calculaban al vuelo), y los contadores de logros en `users/{uid}/stats` sufrían reseteos e inconsistencias durante sincronizaciones retroactivas.
5. **Seguimiento común de migraciones**: tanto Flowt (en su propia rama) como Zenith requieren tablas para registrar las ejecuciones de importación y el mapeo de identificadores de origen a claves primarias UUID de destino.

## Alternativas

1. **Conexión directa en tiempo real con corte inmediato**:
   - Conectar el backend de Laravel directamente a la API de Firestore mediante credenciales de servicio y ejecutar una migración única con parada del sistema original.
   - *Costes y descarte*: ZenithFit no se puede apagar aún; requiere credenciales de Firebase en el entorno del backend; y cualquier fallo interrumpe el servicio del usuario.

2. **Importador simple de un solo uso sin control de repetición**:
   - Crear un script que lea un fichero JSON e inserte filas en las tablas de Zenith sin guardar correspondencias entre IDs de Firestore y UUIDs de Aether.
   - *Costes y descarte*: no permite reimportar sin duplicar datos o requerir un vaciado previo destructivo de la base de datos de destino; inviable para una convivencia prolongada.

3. **Importador desacoplado, repetible y transaccional con script de exportación dedicado**:
   - Exportación mediante un script Node.js independiente (`tools/zenith-export/export.mjs`) que extrae los datos de Firestore en solo lectura desde el entorno del propietario y sin exportar secretos (`mcpKey`).
   - Importación en Aether mediante comando Artisan (`zenith:import`) que procesa el JSON en una única transacción atómica, apoyándose en tablas comunes de seguimiento (`migration_runs` y `migration_id_mappings`) con hashes de contenido SHA-256 para garantizar idempotencia.
   - Unidad de peso explícita por comando (`--weight-unit=kg|lb`) con aviso de discrepancias en el informe.
   - Soporte de simulación (`--dry-run`) y poda controlada (`--prune`).
   - Regeneración automática de marcas personales al concluir y descarte de logros mutables de origen.
   - *Aceptada*.

## Decisión

Se aprueba formalmente la implementación del importador de Zenith bajo los siguientes principios:

1. **Desacoplamiento estricto de Firebase**: el backend de Aether jamás se conecta a Firebase ni almacena claves de Google Cloud. El propietario extrae sus datos con `tools/zenith-export/export.mjs` en su máquina local. El script garantiza permisos restrictivos (`0600`), creación exclusiva (`flag: 'wx'`) y exclusión de claves MCP.
2. **Repetibilidad e idempotencia por correspondencia de identidades**: se crea la tabla `migration_id_mappings`, compartida conceptualmente con Flowt, para asociar cada identificador de Firestore (`source_id`) con su UUID en PostgreSQL (`target_id`). Cada documento almacena un `source_hash` SHA-256; reimportar el mismo fichero resulta en cero inserciones y cero modificaciones (`Sin cambios`).
3. **Tablas de seguimiento comunes y coexistencia con Flowt**: las tablas `migration_runs` y `migration_id_mappings` se gestionan mediante migraciones condicionales (`if (! Schema::hasTable(...))`). Dado que el importador de Flowt vive en una rama separada, da igual cuál de las dos migraciones se ejecute primero al integrar; ambas comparten la misma estructura.
4. **Unidad de peso explícita obligatoria**: se establece el parámetro `--weight-unit=kg` o `--weight-unit=lb` como obligatorio en el comando. Todos los pesos se normalizan a kilogramos en base de datos. Si los ajustes de Firestore indican una unidad distinta, el proceso no se detiene pero emite un aviso en el informe.
5. **Atomicidad transaccional y simulación**: toda la importación se ejecuta dentro de una sola transacción de base de datos (`DB::beginTransaction()` / `DB::commit()`). Si ocurre cualquier fallo o si se activa `--dry-run`, se realiza un rollback íntegro (`DB::rollBack()`), dejando la base de datos intacta.
6. **Reconstrucción de marcas y exclusión de logros**: los logros de Firestore no se importan; se consideran provisionales y se derivan del historial. Al terminar la importación de sesiones, se invoca `RebuildPersonalBests` para regenerar las mejores marcas (1RM por Epley) de forma consistente.
7. **Poda explícita y lápidas (*tombstones*)**: los documentos desaparecidos en exportaciones posteriores se notifican como `missing` pero solo se eliminan o archivan si se pasa explícitamente `--prune`. La correspondencia en `migration_id_mappings` se conserva con `source_hash = null` para permitir que una entidad que reaparezca sea reimportada sin colisión.
8. **Seguridad y privacidad en informes**: el informe emitido por consola y fichero (`--report`) y la columna `summary` de `migration_runs` contienen únicamente métricas agregadas e identificadores de origen (máximo 5 ejemplos por tipo en el fichero de informe; ninguno en base de datos). No contienen nombres de ejercicios, notas personales ni datos de salud.

## Consecuencias

- **Operación segura y progresiva**: el propietario puede ensayar la importación tantas veces como desee en modo `--dry-run`, verificar los recuentos con el informe y realizar la importación definitiva sin interrumpir el uso diario de ZenithFit.
- **Trazabilidad completa**: cada fila importada tiene su correspondencia registrada en `migration_id_mappings` y cada ejecución queda auditada en `migration_runs` y `audit_entries` (`zenith.import.completed`).
- **Compatibilidad con Flowt**: el esquema de seguimiento de migraciones queda unificado para todos los módulos satélite de Aether.
- **Límite de verificación**: el importador y el script de exportación están probados con datos sintéticos exhaustivos en la suite de pruebas automatizadas; el comportamiento final frente a la exportación real de producción de Firebase se evaluará en el primer ensayo del propietario.

## Verificación y documentación

- Pruebas automatizadas en Pest:
  - `tests/Feature/Zenith/ImportTest.php`: importación exacta, conversión de libras, zonas horarias, anclaje de planes antiguos y recálculo de marcas.
  - `tests/Feature/Zenith/ImportRepeatabilityTest.php`: idempotencia completa en repetición, actualizaciones parciales, poda selectiva y aislamiento multiusuario.
  - `tests/Feature/Zenith/ImportValidationTest.php`: rechazo de sobres malformados, simulación `--dry-run`, rollback ante fallos intermedios e higienización de informes.
- Documentos asociados:
  - `docs/zenith/importacion.md` (guía paso a paso de exportación e importación).
  - `DATABASE.md` (documentación de `migration_runs` y `migration_id_mappings`).
  - `docs/SECURITY.md` (sección sobre seguridad de la importación).
  - `docs/OPERATIONS.md` (referencia operativa al comando).
  - `docs/zenith/inventario-legacy.md` (actualización del estado de la entrega 8.4).
  - `docs/decisions/README.md` (registro del ADR-0012).
