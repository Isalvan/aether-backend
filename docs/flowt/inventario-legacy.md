# Flowt: inventario de la aplicación actual y diferencias con el diseño

Fecha: 2026-10-12. Estado: inventario de solo lectura; no es un diseño aprobado.

## Alcance y límites de este inventario

Fuente: repositorio vecino `flowt` (React 19 + Firebase), en su commit `1a9fb0c`. Se han leído `src/types/index.ts`, `firestore.rules` y los listados de `src/`, `tracker-backend/` y `mcp-worker/`.

No se ha leído ningún dato real de Firestore, ni el código interno de `tracker-backend` (su carpeta contiene ficheros de credenciales que no deben abrirse), ni la lógica de cálculo del frontend (`src/utils/`, `src/hooks/useFinanceData.ts`). Por tanto este documento describe **la forma de los datos**, no su volumen, su calidad ni las reglas de cálculo. Esas tres cosas hay que comprobarlas antes de cada entrega que dependa de ellas.

## Convivencia con Firebase

Decisión del propietario (2026-10-12): la aplicación actual sobre Firebase sigue en uso y no se apaga. El backend se construye y se prueba en paralelo, y cerrar Firebase será una decisión posterior y explícita. Consecuencias para el diseño:

- Firebase es de solo lectura para este proyecto: nada de lo que se haga aquí escribe, borra ni modifica el origen.
- La importación debe poder repetirse indefinidamente mientras Firebase siga cambiando: cada ejecución actualiza lo ya importado y añade lo nuevo, sin duplicar.
- `migration_id_mappings` (diseño 12.2) define hoy la unicidad por `(migration_run_id, source_entity, source_id)`. Para repetir importaciones debe ser única por `(source, source_entity, source_id)`, con independencia de la ejecución; de lo contrario cada ejecución crearía filas nuevas.
- Mientras convivan, los datos del backend son una copia para validar, no la fuente de verdad. No debe haber escritura en los dos lados a la vez sobre los mismos datos.
- Adaptar el frontend de Flowt a esta API es un trabajo aparte, en su repositorio, y no forma parte de este plan.

## Colecciones actuales

| Colección de Firestore | Contenido | Destino en el diseño (`docs/database/database.md`) |
| --- | --- | --- |
| `huchas` | Carteras: nombre, saldo acumulado, objetivo, tipo de aportación (fija, porcentaje, resto), orden, marcas de principal, suscripciones, metálico e interna, deuda con otra hucha, regla de subsanar, aportación extra por meses | `flowt_wallets`, `flowt_wallet_debts`, `flowt_wallet_support_rules` |
| `movimientos` | Gastos e ingresos: concepto, importe, fecha, hucha, banco y cuenta de origen, categoría, suscripción, transferencia interna, compensaciones, reparto aplicado, procedencia de cada campo | `flowt_transactions`, `flowt_transaction_entries`, `flowt_transaction_compensations` |
| `suscripciones` | Nombre, importe, frecuencia, día de pago, categoría, color, parte propia si es compartida, baja programada | `flowt_subscriptions` (cubierto en la entrega 7.4) |
| `bancos/{usuario}/items` | Nombre del banco y un saldo de referencia con su fecha y último desfase | `flowt_financial_accounts` (parcial; cubierto en la entrega 7.2) |
| `categorias/{usuario}/items` | Categorías propias (etiqueta y tipo), además de una lista fija de categorías | **Sin tabla en el diseño** |
| `settings/{usuario}` | Tema, notificaciones, divisa, PIN, horas semanales, umbral de compra pequeña, inicio de periodo, cifra destacada | `flowt_user_settings` y `user_preferences` de Platform (cubierto en la entrega 7.4) |
| `stats/{usuario}` | Totales de ingresos y gastos | Dato derivado: no se importa |
| `correos_pendientes`, `correos_historico`, `email_processing` | Correos bancarios, su estado y los movimientos que generaron | `flowt_email_imports`, `flowt_email_import_transactions` |
| `review_configuration`, `review_jobs`, `review_history`, `review_questions`, `review_handoffs` | Revisión asistida de movimientos: propuestas, preguntas e historial, y qué categoría va a qué hucha | **Sin tablas en el diseño** |
| `oauth_clients`, `oauth_codes`, `oauth_grants`, `oauth_tokens`, `mcp_operations` | Acceso de un asistente externo mediante el servidor MCP (`mcp-worker`) | **Sin diseño**; relacionado con `integration_credentials` de Platform |

## Diferencias que afectan al diseño

1. **Categorías.** Cada movimiento actual tiene categoría elegida, categoría sugerida y confianza de la sugerencia, sobre una lista fija (12 de gasto y 8 de ingreso) más categorías propias. En el diseño, `flowt_transactions` no tiene categoría y no existe tabla de categorías. Hay que añadirlas: afecta a la primera entrega de movimientos.
2. **Importes.** Hoy son números con decimales en euros. El diseño exige enteros en la unidad mínima con divisa. La conversión es directa, pero la conciliación debe hacerse sobre los importes ya convertidos y vigilar redondeos de valores con más de dos decimales.
3. **Saldo de las huchas.** Hoy cada hucha guarda su saldo acumulado. En el diseño el saldo es la suma de los asientos. Al importar, la diferencia entre el saldo guardado y el reconstruido es el dato principal de la conciliación: es esperable que no cuadre a la primera y hay que decidir caso por caso cómo se corrige (asiento de ajuste explícito, nunca en silencio).
4. **Aportación extra de las huchas** (importe extra en ciertos meses). No existe en `flowt_wallets`. Resuelto en la entrega 7.3 (ADR-0008).
5. **Bancos.** El banco actual guarda un saldo de referencia con fecha para medir desfases; `flowt_financial_accounts` no lo contempla. Además, cada movimiento guarda el banco como texto, no como referencia.
6. **Ajustes propios de Flowt.** Horas semanales, umbral de compra pequeña, inicio de periodo (día fijo o día de nómina), cifra destacada y PIN de privacidad. Resuelto en la entrega 7.4 (ADR-0009) en `flowt_user_settings`.
7. **Procedencia y protección de campos.** Cada movimiento recuerda qué campos editó el usuario a mano para que una propuesta automática no los pise, y conserva el concepto original del banco. El diseño solo tiene `source` y `notes`.
8. **Descartes.** Los movimientos guardan qué compensaciones y qué duplicados propuestos descartó el usuario. No hay equivalente.
9. **Compensaciones.** Conviven un formato antiguo (uno a varios) y el actual (varios a varios con importes). El diseño cubre el actual; el importador debe normalizar el antiguo. Resuelto en la entrega 7.3 (ADR-0008).
10. **Nómina.** Existe una pantalla y cálculos de nómina y de reparto del ingreso entre huchas. El diseño recoge el resultado (asientos) y las reglas de aportación, pero no un modelo de nómina.
11. **Revisión asistida y servidor MCP.** Son dos subsistemas completos de la aplicación actual sin diseño en este backend. No son necesarios para carteras y movimientos; hay que decidir si entran en el alcance de la fase 7 o se dejan fuera.
12. **Diferencias deliberadas en suscripciones (entrega 7.4, ADR-0009)**:
    - **Próximo cobro (`next_charge_date`)**: En la aplicación legacy, el cálculo podía devolver fechas de cobro anteriores a la fecha de inicio (`start_date`) o asignar una fecha ficticia a diez años vista. En `aether-backend`, `next_charge_date` nunca es anterior a la fecha de inicio y devuelve `null` si el cobro coincide o supera la fecha de baja efectiva programada (`cancel_effective_date`).
    - **Cartera de suscripciones por divisa**: La aplicación legacy asumía una única cartera global "Suscripciones" sin soporte multidivisa. En el backend se mantiene una cartera de suscripciones independiente por cada divisa que tenga suscripciones activas, cuyo objetivo y aportación fija se recalculan automáticamente sin mezclar importes ni tocar nunca su saldo contable.

## Lo que el diseño ya cubre bien

Carteras con sus tipos (principal, suscripciones, metálico, interna) y reglas de aportación; libro de movimientos con asientos y transferencias; deudas entre carteras; reglas de subsanar; compensaciones con importes; suscripciones compartidas (importe total y parte propia) y baja programada; correos bancarios con cuerpo cifrado; bloqueo de privacidad con PIN; trazabilidad de la importación.

## Orden de entregas propuesto

Cada entrega termina en su Pull Request, con pantalla en la consola de pruebas, y no toca Firebase.

1. **Carteras, categorías y movimientos manuales**: tablas, saldos reconstruidos desde asientos, ingresos, gastos y transferencias, anulación en lugar de borrado, aislamiento entre usuarios. Cubierto en la entrega 7.1 (ADR-0007).
2. **Importador de solo lectura desde Firebase, repetible**: usuarios, carteras, categorías, bancos, suscripciones, movimientos, compensaciones y deudas, con informe de conciliación (recuentos, incidencias y saldos por cartera). Cubierto en la entrega 7.2 (ADR-0011; ver [guía de importación](importacion.md)).
3. **Compensaciones, deudas y reglas de subsanar.** Cubierto en la entrega 7.3 (ADR-0008).
4. **Suscripciones** y ajustes propios de Flowt (periodo, umbrales). Cubierto en la entrega 7.4 (ADR-0009).
5. **Correos bancarios**, con las credenciales de integración de Platform.
6. **Revisión asistida y acceso MCP**, solo si se decide incluirlos.

## Decisiones pendientes del propietario

- Si la revisión asistida y el servidor MCP forman parte de la fase 7.
- Cómo leerá el importador los datos de Firebase: resuelto en la entrega 7.2 (ADR-0011) mediante exportación previa en local del propietario con `tools/flowt-export/export.mjs`, sin credenciales de Firebase en el backend.
- Dónde vivirán los datos reales importados mientras no haya copias fuera de su equipo.
