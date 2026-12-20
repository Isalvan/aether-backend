# ADR-0008: Deudas entre carteras, subsanar, aportaciones extra y compensaciones de Flowt

- Estado: aceptada
- Fecha: 2026-10-13
- Alcance: `src/Flowt`, persistencia de Flowt (`flowt_wallets`, `flowt_wallet_debt_entries`, `flowt_wallet_extra_applications`, `flowt_transaction_compensations`), API `/api/v1/flowt/*`
- Origen: Entrega 7.3 — Deudas, subsanar, aportaciones extra y compensaciones (PLAN.md, docs/flowt/inventario-legacy.md, docs/database/database.md)

## Contexto

La entrega 7.3 de Flowt incorpora en `aether-backend` los mecanismos de apoyo entre carteras y conciliación de gastos compartidos presentes en la aplicación existente sobre Firebase (`flowt` en React 19 / `mcp-worker/src/financeDomain.js`):
1. **Subsanar déficit de carteras**: transferir fondos desde una cartera prestamista para elevar el saldo de una cartera deudora hasta un umbral mínimo configurado.
2. **Deudas entre carteras**: registrar la obligación de devolución nacida del préstamo y amortizarla en futuras entradas de dinero o mediante liquidación expresa.
3. **Aportaciones extra en nómina**: asignar importes adicionales en meses específicos a ciertas carteras durante el reparto automático de ingresos salariales.
4. **Compensaciones de gastos e ingresos**: vincular devoluciones o reembolsos (bizums, reembolsos de compras) con gastos previos para reflejar el gasto neto real sin mover dinero entre carteras ni alterar saldos contables.

El diseño preliminar de base de datos (`docs/database/database.md`, secciones 6.5, 6.6 y 6.9) contemplaba tablas independientes para reglas de soporte (`flowt_wallet_support_rules`) y deudas con columnas mutables de saldo pendiente (`flowt_wallet_debts`), pero no contemplaba el registro histórico de extras aplicadas por nómina ni la derivada estricta desde movimientos. Además, la paridad con el comportamiento de la aplicación en producción del propietario (`distributeIncome`, `compensationUpdates`, `handleSubsanarHucha`, `handleRevertirDeuda`) requiere alinear exactamente las reglas de negocio.

## Alternativas

1. **Modelado de la deuda: libro derivado vs. fila con saldo pendiente mutable**:
   - *Alternativa A*: Crear la tabla `flowt_wallet_debts` con una columna `outstanding_amount_minor` que se actualiza con cada devolución o préstamo, y un estado `status IN ('open', 'settled', 'voided')` (diseño preliminar 6.6). Descartada: introducir saldos mutables en las deudas reproduce los mismos riesgos de divergencia (*drift*) que tener una columna de saldo en las carteras; anular un movimiento de préstamo o devolución requeriría lógica compleja de marcha atrás sobre saldos mutables, con alto riesgo de inconsistencia ante fallos transaccionales o anulaciones fuera de orden.
   - *Alternativa B*: La deuda como un libro de apuntes inmutable (`flowt_wallet_debt_entries`), donde cada fila representa un préstamo (`amount_minor > 0`) o una devolución (`amount_minor < 0`) vinculado a un movimiento real de transferencia o ingreso. La deuda pendiente es un valor estrictamente derivado (`SUM(amount_minor)`) que filtra exclusivamente movimientos contabilizados (`status = 'posted'`). Aceptada: coherente con el principio contable de Flowt (ADR-0007). Anular un movimiento deshace automáticamente su impacto en la deuda sin alterar ni borrar registros históricos.

2. **Concurrencia de prestamistas: una sola prestamista por cartera vs. múltiples deudas simultáneas**:
   - *Alternativa A*: Permitir que una cartera deudora mantenga deudas pendientes simultáneas con múltiples carteras prestamistas a la vez. Descartada: la aplicación legacy en producción prohíbe deudas concurrentes con distintas prestamistas (`handleSubsanarHucha` exige saldar antes de prestar desde otra cartera; `distributeIncome` solo amortiza frente a la prestamista activa registrada); añadir deudas cruzadas añadiría complejidad innecesaria en la prioridad de amortización y rompería la paridad funcional con la aplicación que usa el propietario.
   - *Alternativa B*: Una cartera solo puede tener deuda pendiente con una única prestamista a la vez. Aceptada: antes de tomar prestado de otra cartera prestamista diferente, la deuda previa debe estar completamente saldada (validado en `TopUpWallet` y `WalletDebts`). Al anular movimientos, se impide restaurar una deuda antigua si la cartera ya tiene otra prestamista pendiente (HTTP 409 `ConflictingWalletDebt`).

3. **Reglas de subsanar: columnas en la cartera vs. tabla independiente de reglas**:
   - *Alternativa A*: Mantener la tabla separada `flowt_wallet_support_rules` con claves ajenas y umbrales `trigger_below_minor` y `restore_to_minor` (diseño preliminar 6.5). Descartada: en la aplicación real cada cartera tiene a lo sumo una regla de subsanar integrada directamente en sus propiedades (`targetBalance`, `sourceWalletId`), y la operación se dispara manualmente a petición del usuario (`top-up`), no como un trigger desatendido con rangos complejos.
   - *Alternativa B*: Integrar la configuración de subsanar como columnas de la propia cartera en `flowt_wallets` (`top_up_source_wallet_id`, `top_up_target_minor`). Aceptada: reduce la fragmentación relacional, simplifica las consultas de cartera y mantiene correspondencia exacta 1:1 con los campos de la hucha en el frontend y en Firestore.

4. **Registro de aplicaciones de aportación extra: tabla de aplicaciones vs. columna de marcador en la cartera**:
   - *Alternativa A*: Almacenar en `flowt_wallets` una columna `last_extra_month` (ej. `'2026-10'`). Descartada: si se anula la nómina que aplicó la aportación extra, recuperar el estado previo requeriría rastrear movimientos anteriores; además, impide que una importación histórica repetible reconstruya qué nómina activó qué extra.
   - *Alternativa B*: Tabla de eventos relacional `flowt_wallet_extra_applications` que asocia `(wallet_id, month, transaction_id)`. Aceptada: "ya aplicada este mes" significa simplemente que existe una fila cuyo movimiento asociado sigue contabilizado (`status = 'posted'`). Al anular el movimiento de nómina, la extra queda automáticamente disponible de nuevo para ese mes sin necesidad de mutaciones manuales.

5. **Compensaciones: enlaces normalizados derivados vs. mutación de movimientos**:
   - *Alternativa A*: Modificar el importe o los asientos de un gasto cuando recibe una compensación, o eliminar filas de compensación cuando se anula un movimiento. Descartada: destruiría el invariante de inmutabilidad contable del movimiento original y distorsionaría los saldos reales de las carteras donde ocurrió el cobro o pago.
   - *Alternativa B*: Tabla `flowt_transaction_compensations` que enlaza un ingreso y un gasto con un importe determinado (`amount_minor > 0`), sin generar asientos contables ni mover dinero entre carteras. El gasto compensado (`compensated_minor`) y el disponible neto (`net_amount_minor`) se derivan en tiempo de lectura únicamente a partir de enlaces cuyos dos movimientos permanezcan en estado `posted`. Al anular cualquiera de los extremos, la compensación deja de computar automáticamente sin borrar la fila; al quitar una compensación manualmente (`DELETE`), se elimina el enlace. Aceptada.

6. **Criterio rector: paridad estricta con la aplicación actual**:
   - Se adopta la paridad con el código de dominio de la aplicación actual en producción (`flowt`):
     - `distributeIncome`: reparto jerárquico de ingresos sin cartera (fijas → extras de nómina del mes local → porcentajes → resto). Como en `financeDomain.js`, el tope recorta la asignación antes de que `give` pueda amortizar deuda. Sin margen para la aportación no hay devolución por esa vía. La aportación fija de suscripciones y el resto se asignan sin ese tope. Las devoluciones no se encadenan.
     - `handleSubsanarHucha`: comprobación de saldo respecto al mínimo, selección de prestamista de respaldo si no hay una fija, transferencia automática `POST /top-up`.
     - `handleRevertirDeuda`: devolución íntegra en un solo paso mediante transferencia automática `POST /debt/settle`.
     - `compensationUpdates`: asociación de reembolsos de compras compartidas sin alterar asientos.

## Decisión

1. **Deuda como libro derivado**: Se implementa `flowt_wallet_debt_entries`. Las deudas pendientes son la suma de apuntes de movimientos contabilizados (`SUM(amount_minor)`). Anular un movimiento deshace su préstamo o devolución. Se impide anular si dejaría la deuda negativa (HTTP 409 `NegativeWalletDebt`).
2. **Prestamista única**: Cada cartera deudora solo puede deber a una prestamista activa a la vez. No se puede subsanar con otra prestamista si hay deuda viva pendiente. Al anular, se rechaza restaurar deuda si existe otra prestamista (HTTP 409 `ConflictingWalletDebt`).
3. **Reglas de subsanar en carteras**: Se añaden las columnas `top_up_source_wallet_id` y `top_up_target_minor` a `flowt_wallets`. Los endpoints `POST /wallets/{wallet}/top-up` y `POST /wallets/{wallet}/debt/settle` gestionan los préstamos y liquidaciones emitiendo transferencias con `source: 'automation'`.
4. **Protección de deuda en carteras**: No se permite archivar (`is_active = false`, HTTP 422) ni eliminar (HTTP 409) una cartera que participe en cualquier deuda pendiente, sea como deudora o como prestamista.
5. **Aportaciones extra por mes de nómina**: Se añaden `extra_allocation_minor` y `extra_allocation_months` a `flowt_wallets`, junto a la tabla `flowt_wallet_extra_applications`. Se aplican automáticamente en ingresos de nómina (detectados por categoría `nomina` o concepto con términos clave) según el mes local del usuario.
6. **Compensaciones normalizadas**: Se implementa `flowt_transaction_compensations`. Conecta ingresos y gastos de la misma divisa y cuenta. Reduce el gasto neto disponible sin mover fondos de carteras. Se gestiona con `POST /transactions/{transaction}/compensations` y `DELETE /transactions/{transaction}/compensations/{other}` y se filtra con `compensable_with`.
7. **Bloqueo ordenado y transaccionalidad**: Todas las mutaciones de carteras y deudas adquieren bloqueos pesimistas ordenados sobre las carteras implicadas. Las operaciones de compensación adquieren bloqueos ordenados sobre todos los movimientos participantes para prevenir interbloqueos concurrentes.
8. **Auditoría higienizada**: Se auditan `flowt.wallet.topped_up`, `flowt.wallet.debt_settled`, `flowt.transaction.compensated` y `flowt.transaction.compensation_removed` registrando el target pero omitiendo importes monetarios, conceptos y nombres en los metadatos.

## Consecuencias

- **Exactitud y coherencia contable**: Los saldos de carteras y las deudas pendientes se mantienen siempre derivables de hechos atómicos inmutables.
- **Idempotencia y resiliencia en anulaciones**: Anular y desanular movimientos no corrompe estados de deuda ni de compensación.
- **Paridad funcional**: Se facilita la futura importación y la reconciliación con la aplicación React de producción al replicar con exactitud sus algoritmos de reparto y amortización.
- **Consultas eficientes**: Tanto las deudas de todas las carteras como las compensaciones de un lote de movimientos paginados se resuelven en una única consulta SQL agregada, sin problemas de N+1 ni pérdida de precisión por redondeo flotante.

## Verificación y documentación

- Pruebas automatizadas en `tests/Feature/Flowt/WalletDebtTest.php` y `tests/Feature/Flowt/CompensationTest.php`.
- Documentación de API actualizada en [docs/API.md](../API.md).
- Esquema de base de datos y diferencias documentadas en [DATABASE.md](../../DATABASE.md).
- Requisitos de seguridad y concurrencia registrados en [docs/SECURITY.md](../SECURITY.md).
- Estado del inventario actualizado en [docs/flowt/inventario-legacy.md](../flowt/inventario-legacy.md).
