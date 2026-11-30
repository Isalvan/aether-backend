# ADR-0014: Multas automáticas por eventos entre Zenith y Flowt

- Estado: aceptada
- Fecha: 2026-10-15
- Alcance: Automation, Flowt/Penalties, Zenith/Compliance
- Origen: Fase 9 — Ecosistema (entregas 9.2 y 9.3; PLAN.md, docs/ecosistema/plan-fase-9.md)
- Autoridad: decisiones del propietario (2026-10-14) y arquitectura modular del backend

## Contexto

En la arquitectura anterior, el servicio `zenith-flowt-worker` (un script Python ejecutado periódicamente mediante GitHub Actions) evaluaba los entrenamientos de ZenithFit y realizaba traspasos de penalización entre dos huchas fijas de Flowt ante días de entrenamiento no realizados. Dicho worker operaba con variables de entorno globales, borrado físico de movimientos en caso de justificantes tardíos, y un acoplamiento directo entre la lógica deportiva y la financiera.

Al integrar esta funcionalidad en el backend unificado (`aether-backend`), el diseño de `PROJECT.md` (apartados 12 y 13) exige mantener el aislamiento estricto entre módulos:
- **Zenith** evalúa el cumplimiento deportivo (sesiones completadas de fuerza frente al objetivo semanal fijado el lunes) y publica hechos objetivos (`zenith.compliance.shortfall_declared`, `zenith.compliance.shortfall_resolved`), sin conocimiento sobre dinero, cuentas ni carteras.
- **Automation** orquesta las reglas de automatización de cada cuenta, almacena las preferencias de penalización del usuario y reconcilia los déficits declarados con órdenes de cargo o reembolso.
- **Flowt** gestiona la contabilidad de fondos y ejecuta traspasos idempotentes o anulaciones contables a través de su libro de movimientos, sin conocimiento sobre rutinas, rachas ni calendarios deportivos.
- **Platform** proporciona la infraestructura de transporte asíncrono con Transactional Outbox y RabbitMQ (ADR-0005), las notificaciones internas canónicas y la difusión en tiempo real vía WebSockets (ADR-0013).

## Alternativas

1. **Comunicación entre módulos: acoplamiento directo vs. eventos y contrato de consulta**:
   - *Alternativa A*: Permitir que Automation consulte directamente las tablas de Flowt (`flowt_wallets`) y ejecute llamadas sincrónicas a sus modelos, o que Zenith llame a Flowt. Descartada: quiebra el aislamiento modular de `PROJECT.md`, acopla los esquemas relacionales y genera dependencias circulares.
   - *Alternativa B*: Comunicación asíncrona exclusiva mediante eventos duraderos sobre RabbitMQ encapsulados en el sobre neutral `Envelope` (v1) para la declaración de déficit, solicitud de penalización, ejecución del traspaso y reembolso. Para la validación síncrona previa de carteras en la API de configuración, Flowt expone un contrato desacoplado de lectura (`Flowt\Contracts\WalletDirectory`). Aceptada: garantiza desacoplamiento absoluto y preserva la autonomía de cada dominio.

2. **Comprobación de saldo en la cartera de origen**:
   - *Alternativa A*: Verificar que la cartera de origen disponga de saldo suficiente antes de emitir la multa, cancelando o posponiendo el cobro si no hay fondos. Descartada: debilita el propósito motivacional y coercitivo de la penalización acordada por el usuario, e introduce estados mutables complejos de deuda financiera externa no previstos.
   - *Alternativa B*: Contabilizar el traspaso sin comprobar el saldo de la cartera de origen, permitiendo descubierto contable (saldo negativo provisional). Aceptada: es coherente con el libro de doble entrada de Flowt (ADR-0007) y reproduce el comportamiento del worker de la aplicación original.

3. **Mecanismo de reembolso ante justificación o cumplimiento tardío**:
   - *Alternativa A*: Borrado físico (`DELETE`) de los registros de movimientos y asientos contables generados por la multa. Descartada: viola el invariante de inmutabilidad del libro contable de Flowt; los asientos (`flowt_transaction_entries`) no admiten borrado.
   - *Alternativa B*: Anulación contable del movimiento mediante `VoidTransaction` (`status = 'voided'`), liberando los saldos de forma auditable e inmutable sin borrar asientos y sin límite de tiempo para la aportación de justificantes tardíos. Aceptada.

4. **Activación de la regla y retroactividad**:
   - *Alternativa A*: Activar la regla cobrando retrospectivamente las semanas incompletas previas a la fecha de activación. Descartada: produciría cobros imprevistos no consentidos sobre semanas anteriores.
   - *Alternativa B*: La regla está desactivada por defecto. Al activarse, se fija como frontera temporal el lunes de la semana local de la cuenta (`activation_week_start`); las semanas o unidades previas a dicha activación se marcan como omitidas (`skipped`) y nunca se cobran. Aceptada.

5. **Tratamiento de la reaparición de un déficit tras reembolso**:
   - *Alternativa A*: Reabrir multas reembolsadas o generar nuevos cobros si un justificante se elimina posteriormente o el déficit vuelve a aumentar. Descartada: genera incertidumbre sobre cobros reiterados de una misma unidad ordinal.
   - *Alternativa B*: Limitación aceptada: una unidad de penalización que ya ha sido reembolsada o marcada como omitida (`skipped`) jamás se vuelve a cobrar, incluso si el déficit regresa en esa misma semana. Aceptada por simplicidad, determinismo e invariante de negocio.

## Decisión

1. **Regla desactivada por defecto y sin cobro de semanas anteriores**: La regla de penalización de cada usuario (`automation_penalty_rules`) se crea desactivada por defecto con valores estándar (10,00 EUR por omisión, de 1 a 100000 unidades menores). Al activarse por primera vez o reactivarse (`enabled = true`), se registra el instante de activación en UTC (`activated_at`) y se fija como límite el lunes de la semana local del usuario (`activation_week_start`). Cualquier déficit de semanas anteriores al lunes de activación queda registrado con estado `skipped` y nunca se traslada a Flowt.
2. **Cálculo semanal y una multa por cada entrenamiento que falte**: Zenith fija el objetivo semanal (`effective_target`) el lunes a las 00:00 locales a partir de los entrenamientos de fuerza programados en el plan activo. Solo computan los entrenamientos completados de fuerza (`strength`). Cada entrenamiento de déficit respecto al objetivo genera una unidad ordinal independiente de penalización (unidades 1 a 7 por semana).
3. **Reembolso como anulación sin límite de tiempo**: La resolución de un déficit (por registro de un justificante o sesión retroactiva) anula el traspaso original en Flowt llamando a `VoidTransaction::execute()`. La transacción pasa a estado `voided` y la multa a `refunded`. Este reembolso es realizable en cualquier momento, sin plazo de caducidad temporal, incluso si la regla ya ha sido desactivada o una de las carteras ha sido eliminada lógicamente.
4. **Sin comprobación de saldo**: La contabilización del traspaso de multa (`PostPenalty` llamando a `PostTransaction`) nunca verifica el saldo disponible de la cartera de origen, admitiendo un saldo contable negativo.
5. **Limitación aceptada: no recobro tras devolución**: Si una unidad ya alcanzó el estado `refunded` o `skipped`, la reaparición de déficit en esa misma semana no vuelve a cobrar dicha unidad ordinal.
6. **Aislamiento absoluto de comunicación**: Los módulos no leen tablas cruzadas:
   - Zenith emite `zenith.compliance.shortfall_declared` y `zenith.compliance.shortfall_resolved`.
   - El consumidor `automation.compliance` (`ZenithComplianceConsumer`) evalúa la regla y registra las unidades en `automation_penalties`. Si la regla está activa y la semana está dentro de vigencia, emite `automation.penalty.requested`. Ante descensos de déficit, solicita la devolución en orden descendente de unidades emitiendo `automation.penalty.refund_requested`.
   - El consumidor `flowt.penalties` (`PenaltiesConsumer`) recibe las solicitudes y ejecuta `PostPenalty` o `RefundPenalty`. Emite `flowt.penalty.posted`, `flowt.penalty.voided` o `flowt.penalty.rejected`.
   - El consumidor `automation.penalty_results` (`FlowtPenaltyResultsConsumer`) actualiza el estado en `automation_penalties`, emite la notificación interna canónica de Platform (`SendNotification`) con el importe exacto formateado y difunde el aviso de cambio en tiempo real (`NotifyChange`).
   - Para la validación síncrona en la API de configuración (`PUT /api/v1/automation/penalty-rule`), Automation consulta la existencia, estado activo y divisa de las carteras mediante la interfaz `Flowt\Contracts\WalletDirectory`, sin acceder directamente a los modelos ni tablas de Flowt.

## Consecuencias

- **Autonomía de módulos**: Zenith desconoce la existencia del dinero y de las carteras. Flowt desconoce los calendarios deportivos. Automation contiene exclusivamente la política de integración.
- **Trazabilidad contable estricta**: Los cobros y reembolsos respetan el libro contable de Flowt: cada multa genera un traspaso con concepto identificador claro igual al del worker antiguo (`Multa ZenithFit: Entrenamiento no realizado (AAAA-MM-DD)`, con el día del plan incumplido que Zenith envía en `missed_dates`); las devoluciones anulan el movimiento sin borrar asientos históricos.
- **Idempotencia transaccional**: El procesamiento de eventos en todos los consumidores utiliza la deduplicación por `consumed_messages` y las restricciones relacionales de unicidad `UNIQUE (user_id, week_start, unit)` en `automation_penalties` y `UNIQUE (penalty_id)` en `flowt_penalty_transactions`, impidiendo duplicidades ante reentregas del broker.
- **Comportamiento determinista**: El orden descendente de reembolso (anulando primero la unidad más alta) asegura coherencia en la reducción progresiva del déficit.

## Verificación y documentación

- Pruebas automatizadas de ciclo de vida e integración en `tests/Feature/Automation/PenaltyRuleTest.php` y `tests/Feature/Automation/PenaltyLifecycleTest.php`, cubriendo aumentos de déficit, disminuciones escalonadas de déficit, órdenes descendentes de reembolso, omisión de semanas previas a la activación, rechazos por alteración de carteras, y reembolsos atemporales.
- Contrato OpenAPI de las rutas documentado en `docs/API.md` y respaldado por esquemas en `Automation\Penalties\Http\OpenApi\PenaltySchemas`.
- Esquema relacional documentado en `DATABASE.md` (`automation_penalty_rules`, `automation_penalties`, `flowt_penalty_transactions`).
- Directrices de aislamiento y seguridad registradas en `docs/SECURITY.md`.
- Plan de fase registrado en `docs/ecosistema/plan-fase-9.md`.
