# Flowt: tickets y reparto entre personas

Paridad con la función de tickets de la aplicación Flowt (repositorio `flowt`, PR #122): el detalle de un ticket se guarda junto a un gasto y, si se comparte, se calcula cuánto le toca a cada persona.

## Qué hay

- `PUT /api/v1/flowt/transactions/{id}/receipt`: guarda o sustituye el ticket de un gasto propio contabilizado (comercio, líneas y, opcionalmente, personas). El reparto se calcula en el servidor sobre el importe del gasto.
- `GET` y `DELETE` sobre la misma ruta: consultar y quitar el ticket (el borrado es idempotente).
- `POST /api/v1/flowt/receipts/split`: calcula un reparto sin guardar nada, para previsualizar mientras se asignan líneas.

Contrato completo en Swagger (`Flowt · Tickets`).

## Reglas del reparto (`Flowt\Receipts\ReceiptSplit`)

- Importes en unidades mínimas (céntimos), siempre enteros.
- Una línea con varias personas se divide a partes iguales; una línea sin personas se reparte entre todas, así el caso «a partes iguales» no exige asignar nada.
- La diferencia entre el total y la suma de las líneas (descuentos globales, redondeos) se reparte en proporción al subtotal positivo de cada persona; si nadie tiene subtotal positivo, a partes iguales.
- Los céntimos sobrantes se dan por mayor resto, con desempate por orden de persona. La suma de las partes es exactamente el total.
- Mismos casos de prueba que `src/utils/ticketSplit.test.ts` de la aplicación.

## Límites

- Solo gastos contabilizados; un movimiento anulado devuelve 409. El ticket no cambia importes ni saldos.
- Hasta 150 líneas (cada una entre −10 000 € y 10 000 €), descripciones y comercio de hasta 120 caracteres, hasta 12 personas con nombres distintos y como máximo una marcada como «yo».
- Al anular o corregir un gasto, su ticket se queda en el movimiento anulado.
