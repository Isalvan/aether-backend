# ADR-0011: Importador repetible de Flowt desde exportación de Firestore

- Estado: aceptada
- Fecha: 2026-10-13
- Alcance: `src/Flowt/Imports`, comando Artisan `flowt:import`, persistencia (`migration_runs`, `migration_id_mappings`, `flowt_financial_accounts`, `flowt_transactions`), `tools/flowt-export/export.mjs`
- Origen: Entrega 7.2 — Flowt: importador repetible desde una exportación de Firebase (issue #31, PLAN.md, docs/flowt/inventario-legacy.md, docs/database/database.md)

## Contexto

La entrega 7.2 de Flowt incorpora en `aether-backend` el mecanismo para importar los datos históricos de los usuarios desde la aplicación existente sobre Firebase (`flowt` en React 19 / Firestore):
1. **Convivencia y continuidad de Firebase**: El propietario continúa utilizando la aplicación sobre Firebase en su operativa real diaria. Firebase permanece en modo de solo lectura para este proyecto y no se apagará hasta una decisión explícita y posterior.
2. **Repetibilidad e idempotencia**: La importación debe poder repetirse indefinidamente mientras se sigan produciendo datos en Firebase. Cada ejecución debe actualizar lo ya existente, incorporar lo nuevo sin duplicar datos ni alterar saldos, y no introducir cambios cuando los documentos de origen permanezcan idénticos.
3. **Desacoplamiento de red y credenciales**: El backend no debe conectarse directamente a Firebase ni requerir credenciales de servicio en el servidor de producción.
4. **Reconstrucción contable de saldos y deudas**: En Aether, los saldos de carteras y deudas no se persisten como valores mutables, sino que se derivan de los asientos de movimientos contabilizados (`flowt_transaction_entries` y `flowt_wallet_debt_entries`). En Firestore, cada hucha guarda un `saldo_acumulado` y `deuda_pendiente`. Es necesario un proceso riguroso de conciliación que verifique la reconstrucción y registre ajustes explícitos si existen desfases.
5. **Mapeo de identificadores**: El diseño preliminar de base de datos (`docs/database/database.md`, sección 12.2) definía la unicidad de `migration_id_mappings` por `(migration_run_id, source_entity, source_id)`. Ese diseño crearía filas duplicadas en cada reejecución.

## Alternativas

1. **Conexión directa frente a exportación intermedia**:
   - *Alternativa A*: Conectar el backend directamente a Firestore mediante el SDK de Google Cloud. Descartada: introduce dependencias pesadas en el contenedor `app`, exige conectividad de red saliente hacia Firebase y almacena credenciales de servicio en el entorno de la aplicación.
   - *Alternativa B*: Desacoplar el proceso mediante un script Node.js de solo lectura (`tools/flowt-export/export.mjs`) ejecutado por el propietario en su equipo personal con sus propias credenciales, generando un fichero JSON estructurado. El backend procesa el fichero en local sin acceso a red. Aceptada: garantiza el principio de no escritura en Firebase, simplifica la auditoría y mantiene la infraestructura privada.

2. **Unicidad e idempotencia en `migration_id_mappings`**:
   - *Alternativa A*: Mantener la unicidad por `(migration_run_id, source_entity, source_id)`. Descartada: impide la repetibilidad al no poder relacionar ejecuciones sucesivas con las mismas filas de destino.
   - *Alternativa B*: Unicidad por `(source, source_entity, source_id, user_id)` acompañada de un hash SHA-256 normalizado (`source_hash`). Aceptada: una entidad de origen siempre enlaza a la misma fila de destino. Si el hash coincide, no se escribe en la base de datos (`unchanged`); si hay cambios descriptivos, se actualiza la fila (`updated`); si hay cambios contables en movimientos, se anula la transacción anterior y se registra una nueva (`reposted`).

3. **Reconstrucción contable frente a importación de saldos declarados**:
   - *Alternativa A*: Sobrescribir las carteras con el saldo de origen (`saldo_acumulado`) como saldo inicial. Descartada: viola el invariante de partida doble y libro inmutable de Flowt (ADR-0007).
   - *Alternativa B*: Reconstruir los saldos sumando los asientos de los movimientos contabilizados y comparar con el saldo de origen en una tabla de conciliación. Si se solicita `--adjust`, registrar un movimiento de ajuste contable explícito (`kind: 'adjustment'`) por la diferencia exacta. Si el saldo de origen no viene, reportarlo como no determinable sin suponer cero; si la deuda de origen no viene, leerla como cero (`deuda_pendiente || 0`) por paridad con la aplicación actual. Aceptada.

4. **Tratamiento de transferencias y compensaciones**:
   - *Alternativa A*: Tratar cada movimiento de forma aislada. Descartada: en Firestore una transferencia son dos documentos vinculados por `transfer_id`, lo que generaría registros desconectados.
   - *Alternativa B*: Fusionar parejas válidas de gasto e ingreso con el mismo `transfer_id`, importe y divisa en una única transacción de tipo `transfer` con dos asientos contables. Emparejar compensaciones respetando el saldo disponible y con un límite máximo de 50 compensaciones por movimiento. Aceptada.

## Decisión

1. **Extracción desacoplada mediante `export.mjs`**: Script de Node.js que ejecuta solo `get()` en Firestore, excluye campos de PIN y genera un JSON con cabecera versionada y colecciones (`huchas`, `movimientos`, `suscripciones`, `categorias`, `bancos`, `settings`).
2. **Modelo de correspondencia persistente**: Tabla `migration_id_mappings` única por `(source, source_entity, source_id, user_id)` con `source_hash` SHA-256 sobre documentos normalizados.
3. **Transaccionalidad atómica y simulación**: Todo el proceso se ejecuta dentro de `DB::transaction`. El parámetro `--dry-run` ejecuta toda la lógica y revierte la transacción al terminar (`DryRunCompleted`), emitiendo el mismo informe sin alterar PostgreSQL.
4. **Conciliación de saldos y deudas**: Comparativa entre saldos y deudas declarados y reconstruidos. Discrepancias emiten código de salida 2. La opción `--adjust` emite transacciones de ajuste contable compensatorias. Saldo ausente es no determinable; deuda ausente es 0.
5. **Apertura de deudas sin efecto en saldo**: Si una hucha declara deuda o si existieron devoluciones históricas en repartos de ingresos, se registra una transacción de ajuste de saldo cero con apuntes en `flowt_wallet_debt_entries` (`debt_openings`).
6. **Depuración explícita (`--prune`)**: Las entidades desaparecidas en origen se notifican como incidencias; únicamente con `--prune` se desactivan carteras (`is_active = false`), se anulan movimientos (`status = 'voided'`) y se eliminan lógicamente categorías y suscripciones (`softDeletes`).
7. **Privacidad del informe y auditoría**: El informe en consola, el guardado en `--report` y el resumen en `migration_runs.summary` contienen exclusivamente recuentos cuantitativos agregados y contadores de incidencias, sin conceptos ni importes individuales. Se registra auditoría `flowt.import.completed` con `actor_type: system`.

## Consecuencias

- **Idempotencia garantizada**: La importación puede ejecutarse repetidamente sin duplicar filas, sin alterar marcas de tiempo en registros idénticos y sin distorsionar los saldos contables.
- **Aislamiento y seguridad**: El backend no almacena credenciales de Firebase ni requiere acceso a Internet. El PIN no se exporta y el resumen de ejecución no expone datos financieros personales.
- **Transparencia operativa**: La tabla de conciliación expone cualquier diferencia entre el saldo declarado en el sistema anterior y el saldo resultante de los movimientos reales.
- **Riesgos aceptados y límites**:
  - La importación se ha verificado exclusivamente mediante pruebas automatizadas con datos sintéticos; la importación de datos reales es decisión del propietario y no se ha llevado a cabo.
  - El script de exportación no ha sido ensayado contra Firebase en este entorno.
  - El PIN no se importa debido a diferencias de diseño y debe configurarse de nuevo en Aether.
  - No se realiza conversión entre divisas.

## Verificación y documentación

- Pruebas automatizadas en `tests/Feature/Flowt/ImportFlowtTest.php` (conjunto completo, repetibilidad, simulación, rollback ante fallos, aislamiento entre usuarios, gestión de incidencias, prune y conciliación).
- Guía operativa paso a paso en [docs/flowt/importacion.md](importacion.md).
- Esquema relacional documentado en [DATABASE.md](../../DATABASE.md).
- Requisitos de seguridad en [docs/SECURITY.md](../SECURITY.md).
- Entrada operativa en [docs/OPERATIONS.md](../OPERATIONS.md).
- Inventario legacy actualizado en [docs/flowt/inventario-legacy.md](../flowt/inventario-legacy.md).
