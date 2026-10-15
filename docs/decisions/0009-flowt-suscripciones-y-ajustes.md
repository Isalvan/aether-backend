# ADR-0009: Suscripciones, ajustes y PIN de privacidad de Flowt

- Estado: aceptada
- Fecha: 2026-10-13
- Alcance: `src/Flowt`, persistencia de Flowt (`flowt_subscriptions`, `flowt_user_settings`, `flowt_transactions.subscription_id`), API `/api/v1/flowt/*`
- Origen: Entrega 7.4 — Suscripciones, ajustes y PIN de privacidad (PLAN.md, docs/flowt/inventario-legacy.md, docs/database/database.md)

## Contexto

La entrega 7.4 de Flowt incorpora en `aether-backend` la gestión de suscripciones recurrentes, las preferencias financieras de la cuenta y el bloqueo de privacidad mediante PIN presentes en la aplicación existente sobre Firebase (`flowt` en React 19 / Firestore):
1. **Suscripciones recurrentes**: registro de servicios periódicos (streaming, música, software, etc.), costes completos o compartidos, frecuencias de pago (mensual, trimestral, semestral, anual), días de cobro y bajas programadas en fecha futura.
2. **Cartera de suscripciones automática**: reserva mensual destinada a cubrir los cobros de suscripciones que no dispongan de una cartera asignada específicamente.
3. **Preferencias financieras de usuario**: divisa base, inicio del periodo contable (día fijo o nómina), horas semanales para cálculo de valor del tiempo, umbral de compras pequeñas y cifra destacada del panel.
4. **PIN de privacidad de la interfaz**: código numérico para ocultar saldos y cifras frente a miradas indiscretas.
5. **Enlace de gastos a suscripciones**: vinculación opcional de transacciones reales a suscripciones dadas de alta.

El diseño preliminar de base de datos (`docs/database/database.md`, secciones 6.10 y 6.11) contemplaba tablas para suscripciones y ajustes de usuario, pero difería en el tratamiento multivariable de divisas, en el algoritmo de cálculo de próximos cobros, en la sincronización horaria de bajas efectivas y en los mecanismos de seguridad y auditoría del PIN.

## Alternativas

1. **Cálculo de totales mensuales de suscripciones**:
   - *Alternativa A*: Redondear cada suscripción a su equivalente mensual de forma independiente y sumar los importes resultantes. Descartada: acumula errores sistemáticos de redondeo en suscripciones trimestrales o anuales con céntimos no divisibles entre 12 o 4 (p. ej., 3 suscripciones anuales de 10 € sumarían 3 × 0,83 € = 2,49 € en vez de 30 € / 12 = 2,50 €).
   - *Alternativa B*: Sumar los equivalentes en doceavos enteros de todas las suscripciones activas de la divisa y redondear una sola vez al final mediante `intdiv(2 * $sum + 12, 24)`. Aceptada: minimiza el sesgo de redondeo aritmético en unidades mínimas enteras (`SubscriptionMath`). Solo computan suscripciones efectivamente activas (`is_active = true` y sin baja efectiva en la fecha actual de la zona horaria del usuario).

2. **Cartera de suscripciones y soporte multidivisa**:
   - *Alternativa A*: Una única cartera global "Suscripciones" compartida entre todas las divisas, convirtiendo importes con tipos de cambio. Descartada: Flowt rechaza mezclar divisas o aplicar tipos de cambio flotantes implícitos en el libro contable (ADR-0007).
   - *Alternativa B*: Una cartera de suscripciones independiente de tipo `subscriptions` por cada divisa que tenga suscripciones activas. La cartera se crea automáticamente si no existe al registrar una suscripción en dicha divisa sin cartera específica. Su aportación fija (`fixed_allocation_minor`) y su objetivo (`goal_amount_minor`) se ajustan automáticamente a la suma mensual de las suscripciones de esa divisa imputadas a ella, pero su saldo contable (`balance_minor`) **nunca** se altera. Aceptada: respeta el principio contable de saldo derivado exclusivamente de asientos reales.

3. **Totales del listado de suscripciones**:
   - *Alternativa A*: Sumar todas las suscripciones en una única cifra total convirtiendo divisas. Descartada: no existe tasa de cambio oficial ni estática en el backend.
   - *Alternativa B*: `meta.monthly_total_minor` y `meta.yearly_total_minor` corresponden exclusivamente a la divisa base del usuario (`meta.currency`), mientras que `meta.totals` expone el desglose independiente por cada divisa activa. Aceptada: garantiza exactitud monetaria sin mezcla de monedas.

4. **Cálculo del próximo cobro (`next_charge_date`)**:
   - *Alternativa A*: Replicar la heurística de la aplicación legacy, que ante ciertas frecuencias o fechas pasadas podía devolver una fecha de cobro anterior a `start_date` o recurrir a una fecha ficticia a 10 años vista. Descartada: induce a error en la planificación financiera del usuario.
   - *Alternativa B*: `next_charge_date` nunca es anterior a `start_date`. Si el próximo cobro calculado es igual o posterior a `cancel_effective_date` (o si la suscripción no está efectivamente activa), se devuelve `null`. Aceptada: modelado limpio y predecible de los ciclos futuros de facturación (`SubscriptionCalendar`).

5. **Efectividad de bajas programadas y sincronización periódica**:
   - *Alternativa A*: Evaluar la baja solo en tiempo de lectura HTTP y no reajustar las carteras hasta que el usuario interactúe con la API. Descartada: el reparto automático de nómina o consultas en segundo plano operarían con carteras desactualizadas tras vencer una suscripción.
   - *Alternativa B*: Tarea programada `flowt:subscriptions:sync` ejecutada cada 15 minutos en el scheduler de Laravel. Recalcula las carteras de suscripciones de todos los usuarios activos comprobando la fecha local de cada cuenta frente a `cancel_effective_date`. Omite usuarios con borrado lógico. Aceptada: cubre todos los husos horarios del mundo (incluyendo desvíos de 30 y 45 minutos) con un desfase temporal máximo asumido de 15 minutos.

6. **PIN de privacidad**:
   - *Alternativa A*: Almacenar el PIN en texto plano o cifrado reversible y devolverlo al cliente para validación local en el frontend. Descartada: riesgo inaceptable de filtración y vulnerabilidad ante inspección de memoria o tráfico.
   - *Alternativa B*: PIN numérico de 4 a 8 dígitos, almacenado solo como hash irreversible (`privacy_pin_hash`), con bloqueo de 5 minutos tras 5 fallos consecutivos (HTTP 423), contador compartido entre verificación, cambio y borrado, confirmación del PIN actual para cambios y límite de peticiones `throttle:sensitive`. El PIN es una barrera de interfaz y no sustituye la autenticación de Aether. Aceptada.

## Decisión

1. **Cálculo de totales en doceavos enteros**: Los totales mensuales se calculan sumando los doceavos de cada suscripción activa y redondeando una sola vez al final (`SubscriptionMath::monthlyTotalMinor`). Solo computan suscripciones efectivamente activas en la fecha local del usuario.
2. **Cartera de suscripciones por divisa**: Existe como máximo una cartera de tipo `subscriptions` por usuario y divisa (`flowt_wallets_one_subscriptions_index`). Su aportación fija y objetivo se recalculan automáticamente; su saldo no se modifica. Se crea de forma transparente si el usuario da de alta una suscripción sin cartera.
3. **Totales sin mezclar divisas**: La respuesta de listado (`GET /subscriptions`) separa los totales de la divisa base de la cuenta (`meta.monthly_total_minor`, `meta.yearly_total_minor`) del desglose de todas las divisas en `meta.totals`.
4. **Próximo cobro estricto**: `next_charge_date` nunca es anterior a la fecha de inicio (`start_date`) y devuelve `null` si el cobro coincide o supera la fecha de baja efectiva programada (`cancel_effective_date`).
5. **Sincronización desatendida cada 15 minutos**: Se implementa el comando `flowt:subscriptions:sync` en `routes/console.php` con frecuencia `everyFifteenMinutes()->withoutOverlapping()`.
6. **Política y seguridad del PIN**: PIN de 4–8 dígitos numéricos, solo su hash, 5 intentos fallidos consecutivos bloquean durante 5 minutos (HTTP 423), contador compartido entre operaciones de PIN, exigencia de PIN actual para modificar o retirar y tasa de peticiones limitada (`throttle:sensitive`).
7. **Auditoría higienizada**: Se auditan altas, bajas, programaciones de cancelación y cambios de PIN registrando actor y objetivo sin incluir importes, nombres de servicios ni el valor del PIN.
8. **Enlace de gastos a suscripciones**: La columna `flowt_transactions.subscription_id` permite ligar gastos propios a una suscripción; suscripciones ajenas o inexistentes responden HTTP 422.

## Consecuencias

- **Exactitud aritmética**: Se elimina la deriva de céntimos en carteras de suscripciones multianuales o trimestrales.
- **Soporte multidivisa coherente**: Los usuarios pueden gestionar suscripciones en divisas secundarias con carteras dedicadas por moneda sin mezclas espurias.
- **Privacidad protegida**: El PIN protege la visualización en la interfaz sin debilitar ni suplantar la seguridad de la sesión.
- **Riesgos aceptados documentados**:
  1. *Auditoría visible para administradores*: Un administrador puede verificar en `audit_entries` que hubo actividad de suscripciones o PIN, aunque no los importes, nombres ni el secreto.
  2. *Desfase de hasta 15 minutos en la cartera*: Entre el cambio de medianoche local del usuario y la ejecución del cron cada 15 minutos, la aportación fija y meta de la cartera de suscripciones pueden diferir de las suscripciones activas como máximo 15 minutos.

## Verificación y documentación

- Pruebas automatizadas en `tests/Feature/Flowt/Subscription*Test.php` y `tests/Feature/Flowt/SettingsTest.php`.
- Documentación de API y recorrido interactivo en [docs/API.md](../API.md).
- Esquema de base de datos e índices en [DATABASE.md](../../DATABASE.md).
- Medidas de seguridad y riesgos aceptados en [docs/SECURITY.md](../SECURITY.md).
- Comando programado documentado en [docs/OPERATIONS.md](../OPERATIONS.md).
- Inventario legacy actualizado en [docs/flowt/inventario-legacy.md](../flowt/inventario-legacy.md).
