# Fase 9 — Plan de trabajo: penalizaciones entre Zenith y Flowt

Plan del coordinador (2026-10-14), con las decisiones del propietario del mismo día (apartado 5). La 9.1 es solo de Zenith y va apilada sobre la 8.4; de la 9.2 en adelante hace falta la fusión de los dos stacks (Flowt y Zenith).

## 1. Qué hace hoy la aplicación antigua

El servicio `zenith-flowt-worker` de ZenithFit (Python, programado en GitHub Actions) multa los días de entrenamiento incumplidos con un traspaso entre dos huchas de Flowt. Inventario con referencias de fichero y línea en la tarea de delegación `20261014-180309-c893`; resumen:

- **Cuándo**: una vez al día (02:00 UTC), revisando los últimos 7 días. Cada día programado vence a las 23:59:59 del día siguiente en `Europe/Madrid`; antes no se multa.
- **Qué cuenta**: entrenamientos completados (se descartan cancelados, borradores, en curso y abandonados). Cada entrenamiento cubre un solo día, asignando primero el más antiguo que encaje. Si hay un entrenamiento dudoso en el rango, la evaluación entera se bloquea sin escribir nada.
- **Modo semanal flexible** (activo por defecto): un entrenamiento libre de la misma semana (lunes a domingo) o un justificante sin usar pueden cubrir otro día programado. En la semana en curso solo se multa cuando ya es imposible cumplir; en semanas pasadas se multan los días que falten. Sin modo flexible, cada día incumplido se multa por separado.
- **Justificantes**: un justificante del día evita la multa. Si llega después de multar, la multa se reembolsa.
- **Plan**: semanal plano o de varias semanas (`startDate` + `weeks`). Solo se evalúa desde una fecha de vigencia (`plan_effective_from`). Los días sin plan no se multan.
- **La multa**: 10,00 EUR por defecto (máximo 1000,00), de una hucha de origen a una de destino fijadas por id en la configuración del worker. Concepto «Multa ZenithFit: Entrenamiento no realizado (AAAA-MM-DD)». No comprueba saldo.
- **Idempotencia**: auditoría por usuario y día (`MULTADO`, `COMPLETADO`, `PROTEGIDO`) y movimientos con id determinista; repetir no duplica.
- **Reembolso**: borra físicamente los dos movimientos y marca la auditoría como `PROTEGIDO`.
- **Estado visible**: un espejo de solo lectura (`penalty_status`) que la aplicación muestra. No envía notificaciones.
- **Configuración**: global del worker (variables de entorno), no por usuario.

## 2. Cómo encaja en el backend

Sigue el diseño de `PROJECT.md` (apartado 12) y la infraestructura de la fase 5 (ADR-0005: outbox transaccional, RabbitMQ, `consumed_messages` para idempotencia, notificaciones internas):

1. **Zenith** evalúa el cumplimiento de cada día y publica hechos: día cumplido, incumplido o justificado. No sabe nada de dinero.
2. **Automation** (módulo nuevo) guarda la regla de penalización de cada usuario y, al recibir un día incumplido, pide a Flowt la multa. Si el día pasa a justificado, pide el reembolso.
3. **Flowt** ejecuta la multa como un traspaso normal del libro (`PostTransaction`), con una clave idempotente por usuario y día. El reembolso es una **anulación** del movimiento, no un borrado (regla del libro). Publica el resultado.
4. **Notifications** avisa al usuario de la multa y del reembolso.

Ningún módulo lee tablas de otro: todo pasa por eventos y comandos con sobre (`Envelope`).

## 3. Entregas propuestas

Cada entrega con su PR, apiladas, y probable desde la consola y la API.

### 9.1 Cumplimiento semanal en Zenith (sin dinero)

- Objetivo semanal de la cuenta (`weekly_workout_goal`) fijado en una instantánea el lunes a las 00:00; cualquier cambio cuenta desde la semana siguiente.
- Evaluación por semana: entrenamientos completados por `local_date` (uno por día, como la racha), justificantes que rebajan el objetivo efectivo como en la racha, déficit declarado cuando ya es imposible cumplir o al vencer la semana (lunes siguiente, 23:59:59), y resolución retroactiva sin límite de tiempo.
- Publica en el outbox `zenith.compliance.shortfall_declared` y `zenith.compliance.shortfall_resolved`, sin importes ni nombres.
- Comando programado cada hora y reevaluación inmediata al tocar entrenamientos o justificantes; API con las últimas semanas.

### 9.2 Reglas de penalización (Automation)

- Módulo `src/Automation` con la regla de cada usuario, configurable desde la API: activada o no, importe por entrenamiento que falte (10,00 EUR por defecto, máximo 1000,00), divisa y carteras de origen y de destino. **Desactivada por defecto.**
- Consumidor de los eventos de Zenith que registra cada penalización (pedida, aplicada, reembolsada, rechazada) y envía el comando a Flowt.
- Validación de las carteras mediante un comando o consulta publicada por Flowt, nunca leyendo sus tablas.
- **Estado**: implementada y verificada con pruebas locales (2026-10-15).

### 9.3 Multa y reembolso en Flowt

- Consumidor del comando: traspaso con `PostTransaction`, clave idempotente por usuario, semana y unidad de déficit, y un concepto equivalente al de hoy. El reembolso anula ese movimiento, sin límite de tiempo.
- Rechazo explícito (y evento) si la cartera ya no existe, no es del usuario o la divisa no cuadra.
- Publica `flowt.penalty.posted`, `flowt.penalty.voided` y `flowt.penalty.rejected`.
- **Estado**: implementada y verificada con pruebas locales (2026-10-15).

### 9.4 Avisos, historial y puesta en marcha

- Notificación interna al multar y al reembolsar, y en tiempo real por el canal de la cuenta (ADR-0013).
- Aviso previo antes de que venza la semana y recordatorios de entrenamiento configurables por el usuario.
- Importación del historial `penalty_audit_logs` (ampliando el importador de Flowt), para que el backend no vuelva a multar días que ya multó el worker.
- La puesta en marcha la decide el propietario: primero usa la aplicación nueva en pruebas manteniendo el worker antiguo y, si todo va bien, lo retira. La importación de los datos reales se hace completa y al final, cuando todo esté preparado.
- **Estado**: implementada y verificada con pruebas locales (2026-11-28). Lo que hace:
  - La notificación al multar y al reembolsar ya venía de la 9.3 (`ApplyPenaltyResult`).
  - **Aviso previo** (`zenith.compliance.at_risk`): `EvaluateWeek` avisa una sola vez por semana cuando aún queda tiempo pero cada día disponible hace falta para cumplir (faltan tantos entrenamientos como días quedan). Se marca en `zenith_weekly_compliance.at_risk_notified_at`. No depende de tener multas activadas.
  - **Recordatorios** (`zenith.training_reminder`): `zenith:reminders:send`, cada cuarto de hora, usa los ajustes que ya existían (`internal_reminders_enabled`, `reminder_time`, `reminder_days`, 0 domingo). Avisa a la hora local de la cuenta, con un margen de dos horas, como mucho una vez al día y solo si ese día no hay ningún entrenamiento completado.
  - **Historial del worker**: no está en el importador de Flowt sino en Automation, porque es quien guarda las multas. `tools/zenith-export/export.mjs` añade `penalty_days` (espejo `penalty_status/{uid}/days`: fecha, `MULTADO`/`COMPLETADO`/`PROTEGIDO` e importe) y `automation:penalties:import-history <fichero> --user=<cuenta> [--dry-run]` convierte cada día multado en una unidad `imported` de su semana. El worker multaba por día y el backend por unidad de déficit semanal: si el worker ya multó dos días de una semana y el backend declara tres unidades, solo cobra la tercera. El dinero ya llega a Flowt con la importación de movimientos; una multa importada no se reembolsa desde aquí.
  - La lectura de `penalty_status` no se ha probado contra Firebase en este entorno: el esquema sale de las reglas y pruebas de ZenithFit.

## 4. Diferencias deliberadas con la aplicación antigua

| Antes | Ahora | Motivo |
|---|---|---|
| Reembolso borrando los movimientos | Anulación del movimiento | El libro de Flowt no borra movimientos |
| Importes con decimales | Unidades menores enteras | Convención de dinero del backend |
| `Europe/Madrid` fijo | Zona horaria del usuario en Platform | Misma regla de día local que el resto del backend |
| Día del entrenamiento por `date` | `local_date` del entrenamiento | Igual que la racha de Zenith en el backend |
| Configuración global del worker | Regla por usuario, desactivada por defecto | Varios usuarios; nada se cobra sin activarlo. Al migrar, `automation:penalties:import-history … --activate` la activa con las mismas huchas e importe de la última multa del worker importada en Flowt |
| Evaluación y cobro en un solo proceso | Eventos entre Zenith, Automation y Flowt | Arquitectura de `PROJECT.md` |

Iguales que el worker (2026-11-30): el concepto de cada multa es `Multa ZenithFit: Entrenamiento no realizado (AAAA-MM-DD)` con el día del plan multado (los últimos días programados sin cubrir, como al asignar los entrenamientos libres primero a los días más antiguos), y un reembolso anulado desaparece de las listas de Flowt y devuelve el saldo, como el borrado de antes.

## 5. Decisiones del propietario (2026-10-14)

1. Nada se fija en código ni para un solo usuario: la regla de multas se configura por cuenta desde la API.
2. 10,00 EUR por defecto y máximo 1000,00, modificables.
3. Un día vence a las 23:59:59 del día siguiente.
4. La regla es semanal: si te has propuesto N entrenamientos a la semana, haces N; el día exacto no importa.
5. Un justificante tardío devuelve la multa, sin límite de tiempo.
6. El objetivo de cada semana se fija el lunes a las 00:00; cualquier cambio (subir o bajar) cuenta desde la semana siguiente.
7. Aviso antes de multar y recordatorios que funcionen.
8. El corte del worker antiguo y el periodo de pruebas los decide el propietario cuando toque.

## 6. Qué no entra

- Otras automatizaciones entre módulos (el «hub» del criterio 3 de la fase 9 en `PLAN.md`): se planifican cuando esta esté en marcha.
- Correo o notificaciones push: siguen fuera por ADR-0001 y ADR-0005.
