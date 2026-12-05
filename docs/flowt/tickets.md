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

## Escanear un ticket

`POST /api/v1/flowt/receipts/scan` (multipart, campo `image`: JPEG, PNG o WebP de hasta 2 MB) lee la foto con Gemini y devuelve comercio, fecha, total, líneas, categoría sugerida y, si existe, el gasto ya registrado al que corresponde (`match`). No guarda nada: el cliente guarda con `PUT /transactions/{id}/receipt`, sobre `match.id` o sobre el gasto que cree.

- **Clave**: la de Gemini de la propia cuenta, la misma de los correos bancarios (`PATCH /api/v1/flowt/mail/settings`). Sin clave responde 409. Modelo: el elegido por la cuenta en los ajustes de correo; si no hay, `FLOWT_RECEIPT_AI_MODEL` (por defecto `gemini-3.5-flash-lite`).
- **Privacidad**: la foto solo viaja a Gemini en la petición; no se guarda ni se registra.
- **Validación**: la respuesta del modelo no es confiable. Importes a céntimos (mitad lejos de cero), total entre 0,01 € y 10 000 €, hasta 150 líneas, textos de hasta 120 caracteres, fecha futura o ilegible a null, categoría solo si es una categoría de gasto de la cuenta. Si no es un ticket, 422 con «No he podido leer el ticket. Prueba con más luz y el ticket entero.». Si Gemini falla, 503.
- **Gasto ya registrado**: gasto propio contabilizado, misma divisa, importe igual ±1 céntimo, fecha local a tres días o menos y sin ticket. Gana el que nombra al comercio en el concepto; después, el más cercano en fecha.
- **Límite**: 10 lecturas por minuto y cuenta.
- **Imagen Docker**: GD se compila con JPEG y WebP en las dos imágenes (desarrollo y producción); las pruebas del escaneo generan fotos JPEG falsas. Tras actualizar, reconstruir con `docker compose build app`.

## Quién ha devuelto su parte

- En el ticket guardado, cada persona lleva `paid`: el gasto está compensado por un ingreso por su importe exacto. Un ingreso salda a una sola persona; si su concepto la nombra, gana.
- `GET /api/v1/flowt/transactions/{id}/receipt/payments` propone los ingresos (los Bizum de vuelta) del día del gasto a 30 días después, compensables con él, cuyo importe es la parte de alguien que aún no ha pagado. Confianza alta si el concepto nombra a la persona, media si su importe es único y baja si varias personas deben lo mismo. Para aceptar, se usa la compensación de siempre: `POST /transactions/{id}/compensations`.
