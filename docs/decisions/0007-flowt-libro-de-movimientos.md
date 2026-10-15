# ADR-0007: Libro de movimientos, carteras y categorías de Flowt

- Estado: aceptada
- Fecha: 2026-10-13
- Alcance: `src/Flowt`, persistencia de Flowt (`flowt_wallets`, `flowt_categories`, `flowt_transactions`, `flowt_transaction_entries`), API `/api/v1/flowt/*`
- Origen: Fase 7.1 — Carteras, categorías y movimientos manuales (PLAN.md, docs/flowt/inventario-legacy.md, docs/database/database.md)
- Autoridad: decisión del coordinador dentro del alcance aprobado para la Fase 7.1

## Contexto

La entrega 7.1 de Flowt introduce el libro de movimientos y las carteras financieras de uso personal en `aether-backend`. La aplicación existente sobre Firebase (`flowt` en React 19) se encuentra actualmente en producción y continúa en uso por el propietario mientras se construye este backend en paralelo. El diseño previo de base de datos (`docs/database/database.md`, secciones 3.4 y 6.1–6.8) presentaba un modelo de contabilidad simple basado en transacciones y asientos, pero el inventario del sistema legacy (`docs/flowt/inventario-legacy.md`) reveló discrepancias estructurales: la existencia de categorías fijas y personalizadas sin tabla de soporte, importes con decimales en euros, saldos almacenados como totales acumulados en cada hucha, y la necesidad de conciliar importaciones repetibles sin alterar los datos del sistema en producción.

Resulta indispensable definir las decisiones fundamentales sobre cómo modelar el saldo, la inmutabilidad contable, las categorías, las unidades monetarias, los saldos negativos provisionales, la centralización de la contabilización, la política de eventos y la convivencia con Firebase.

## Alternativas

1. **Cálculo y almacenamiento del saldo de carteras**:
   - *Alternativa A*: Mantener una columna canónica de saldo (`balance_minor`) en la tabla `flowt_wallets`, actualizándola mediante disparadores (*triggers*) o en cada operación de escritura. Descartada: genera riesgo de divergencia (*drift*) frente al histórico real de operaciones ante fallos o errores lógicos, complica la auditoría contable y requeriría bloqueos cruzados continuos entre carteras y totales.
   - *Alternativa B*: Saldo reconstruido exclusivamente a partir de los asientos de movimientos contabilizados (`status = 'posted'`) mediante agregación SQL (`SUM(amount_minor)`). Aceptada: garantiza que el saldo sea un dato estrictamente derivable de hechos financieros inmutables, con una única fuente de verdad implementada en `Flowt\Wallets\WalletBalances`.

2. **Modificación y rectificación de movimientos contabilizados**:
   - *Alternativa A*: Permitir la edición directa de importes, divisas y carteras en movimientos existentes, o el borrado físico (`DELETE`) de filas. Descartada: destruye la trazabilidad histórica, imposibilita la conciliación con estados bancarios y rompe la auditoría del libro financiero.
   - *Alternativa B*: Movimientos y asientos inmutables; rectificación mediante anulación (`POST /transactions/{transaction}/void`, fijando `status = 'voided'` y `voided_at`). Si un movimiento requiere corregir importe o carteras, se anula el original y se crea uno nuevo. Aceptada: preserva la integridad del libro diario; los asientos de movimientos anulados se conservan en la base pero quedan excluidos del cómputo de saldo.

3. **Modelo de categorías**:
   - *Alternativa A*: Categorías como texto libre (*string*) en el movimiento, o enumeración estática fija en código PHP sin persistencia relacional. Descartada: impide que los usuarios creen categorías propias o renombre etiquetas sin romper el histórico, y contradice la funcionalidad de la aplicación legacy.
   - *Alternativa B*: Tabla relacional dedicada `flowt_categories` que combina categorías predefinidas del sistema (`user_id IS NULL`, código estable, inmutables) con categorías personalizadas por cuenta (`user_id = auth`, etiqueta única no sensible a mayúsculas, borrado lógico). Aceptada: resuelve la carencia del diseño previo sin alterar la estructura de usuarios y permite asociar movimientos mediante clave ajena nullable `category_id`.

4. **Representación del dinero**:
   - *Alternativa A*: Números de punto flotante (`float`) o campos decimales (`NUMERIC(12,2)`). Descartada: los tipos de punto flotante introducen errores de precisión y redondeo acumulativo inaceptables en finanzas; los decimales presentan discrepancias de serialización entre capas.
   - *Alternativa B*: Enteros en unidades mínimas de la divisa (`*_minor`, céntimos para EUR/USD/GBP: `1250` = 12,50 €) acompañados de código ISO 4217 (`CHAR(3)` en mayúsculas). Aceptada: cálculo aritmético exacto en base de datos (`BIGINT`) y en memoria, sin pérdida de precisión.

5. **Gestión de saldos negativos en esta entrega**:
   - *Alternativa A*: Rechazar cualquier operación que deje una cartera con saldo inferior a cero mediante restricciones estrictas inmediatas. Descartada: bloquearía transferencias o gastos legítimos habituales antes de que estén implementados los subsistemas de cobertura automática de descubierto.
   - *Alternativa B*: Permitir saldos negativos provisionales en la entrega 7.1. Aceptada: las reglas de subsanar déficit (`flowt_wallet_support_rules`) y la deuda entre carteras (`flowt_wallet_debts`) pertenecen a la entrega 7.3 según el plan modular; hasta su despliegue, el libro de movimientos registra la realidad financiera sin bloquear el descubierto.

6. **Punto único de contabilización**:
   - *Alternativa A*: Dispersar la inserción de movimientos y asientos en controladores de API independientes y scripts de importación ad-hoc. Descartada: duplica la lógica de validación de invariantes de partida simple/compuesta y eleva el riesgo de asientos huérfanos o sumas descuadradas.
   - *Alternativa B*: Centralizar toda contabilización en la acción de dominio `PostTransaction`. Aceptada: asegura que tanto los movimientos creados por la API REST como los importados en el futuro desde Firebase o fuentes bancarias ejecuten las mismas garantías transaccionales, bloqueos pesimistas ordenados y comprobaciones de balance.

7. **Emisión de eventos de integración**:
   - *Alternativa A*: Publicar eventos de integración en RabbitMQ para cada cartera creada o movimiento contabilizado en esta entrega. Descartada: no existe actualmente ningún consumidor registrado para eventos financieros (la integración con Zenith corresponde a la Fase 9 y las notificaciones financieras no están modeladas aún); emitir mensajes sin consumidor sobrecargaría el broker innecesariamente.
   - *Alternativa B*: No emitir eventos de integración en la Fase 7.1. Aceptada: se introduce la lógica de dominio y auditoría interna; la conexión con el outbox transaccional se incorporará cuando existan consumidores concretos.

8. **Convivencia y coexistencia con Firebase**:
   - *Alternativa A*: Asumir que la migración a `aether-backend` apaga de inmediato la base de datos Firestore existente. Descartada: la aplicación legacy continúa operativa para el usuario; un corte prematuro impediría validar el backend contra el uso real continuo.
   - *Alternativa B*: Convivencia en paralelo donde Firebase es una fuente de datos de solo lectura, el backend actúa como entorno de prueba y conciliación, y la importación de la entrega 7.2 se diseñará para poder ejecutarse repetidamente sin duplicar registros. Aceptada.

## Decisión

1. **Saldo reconstruido**: El saldo de una cartera no es una columna persistida; se calcula sumando los asientos (`flowt_transaction_entries.amount_minor`) de movimientos con estado `posted` (`flowt_transactions.status = 'posted'`). La clase `Flowt\Wallets\WalletBalances` es la única fuente autorizada para consultar saldos e historial.
2. **Asientos inmutables y anulación**: Los asientos contables son inmutables a nivel de modelo Eloquent (`updating` y `deleting` lanzan `LogicException`). Los movimientos contabilizados no se editan en importe, divisa ni carteras: se anulan (`status = 'voided'`, `voided_at = now()`) de forma idempotente, conservando su registro para auditoría.
3. **Categorías del sistema y personalizadas**: Se implementa `flowt_categories` con 18 categorías sembradas del sistema (inmutables, comunes, con código alfanumérico estable) y soporte de categorías propias por cuenta (con etiqueta única no sensible a mayúsculas y borrado lógico).
4. **Dinero en enteros mínimos**: Toda magnitud monetaria se maneja estrictamente como entero de 64 bits en céntimos (`*_minor`) junto a su código ISO 4217 normalizado (`EUR`, `USD`, `GBP`).
5. **Permisión de saldos negativos**: En la Fase 7.1 los saldos pueden quedar negativos; no se exige cobertura ni se aplican deudas automáticas hasta la Fase 7.3.
6. **`PostTransaction` como punto único de entrada**: La acción `PostTransaction` gobierna de forma exclusiva la contabilización atómica: adquiere bloqueos pesimistas `lockForUpdate` sobre las carteras afectadas en orden ascendente de UUID para prevenir interbloqueos (*deadlocks*), valida coherencia de divisa y propiedad, inserta movimiento y asientos, y verifica el balance antes del commit.
7. **Sin eventos asíncronos preliminares**: No se publican eventos a la bandeja de salida (`outbox_messages`) en esta entrega por ausencia de consumidores.
8. **Coexistencia pasiva con Firebase**: No se realiza ninguna modificación sobre Firebase; el diseño admite ejecuciones sucesivas e idempotentes del futuro importador.

## Consecuencias

- **Consistencia contable**: Imposibilidad de que el saldo de una cartera difiera de la suma de sus movimientos históricos.
- **Auditoría íntegra**: La anulación en lugar de borrado físico preserva la trazabilidad completa de los flujos de dinero.
- **Rendimiento de agregación**: El cálculo de saldos requiere agregaciones SQL (`SUM`), indexadas eficientemente por `(wallet_id, created_at, id)` y `status`.
- **Evolución por entregas**: Las dependencias más complejas de la aplicación legacy (deudas entre carteras, coberturas de descubierto, suscripciones, importaciones de correo y compensaciones) quedan desacopladas para las entregas 7.2 a 7.5 sin condicionar la solidez del núcleo de carteras y movimientos.
- **Aislamiento absoluto**: Toda operación parte del `user_id` de la sesión activa; ningún usuario ni administrador puede acceder ni deducir la existencia de carteras o movimientos ajenos.

## Verificación y documentación

- Pruebas automatizadas en `tests/Feature/Flowt/` comprobando aislamiento de cuentas, cálculo exacto de saldos, inmutabilidad de asientos, transaccionalidad de `PostTransaction` y prevención de interbloqueos.
- Documentación de API en [docs/API.md](../API.md) reflejando todos los endpoints, esquemas y el recorrido manual en consola.
- Documentación de esquema en [DATABASE.md](../../DATABASE.md) detallando las cuatro tablas involucradas y sus restricciones.
- Políticas de seguridad en [docs/SECURITY.md](../SECURITY.md) con el apartado específico de Flowt 7.1.

## Adenda (2026-10-13): asignación automática

Al probar la entrega, el propietario señaló que su aplicación actual no obliga a elegir cartera. Se incorporó `Flowt\Transactions\Actions\AllocateAutomatically`, que reproduce `distributeIncome`, `fallbackHucha` y `expenseHucha` del dominio de la aplicación actual (`mcp-worker/src/financeDomain.js`): un ingreso sin cartera se reparte por las reglas de aportación y un gasto sin cartera va a la principal. El redondeo de porcentajes se comparó con el original en 200.000 casos aleatorios sin diferencias. Quedan fuera, hasta sus entregas, la devolución de deudas entre carteras y las aportaciones extra por meses que el original también aplica.
