# Correos bancarios en Flowt (Fase 7.5a)

Guía de funcionamiento, configuración y operación de la lectura automática de correos bancarios en Flowt implementada en la entrega 7.5a (`src/Flowt/Mail/`).

El inventario de la aplicación original en Firebase y las decisiones previas del propietario se conservan como referencia histórica en [correos-bancarios-inventario.md](correos-bancarios-inventario.md). La justificación arquitectónica se recoge en el [ADR-0015](../decisions/0015-correos-bancarios-gmail-e-ia.md).

---

## 1. Resumen del flujo

1. El usuario conecta su cuenta de Gmail mediante OAuth 2.0 concediendo exclusivamente el permiso de **solo lectura** (`https://www.googleapis.com/auth/gmail.readonly`).
2. El usuario configura en Flowt su propia clave de API de Gemini, la lista de direcciones exactas de los remitentes bancarios autorizados, el umbral de confianza, los días de retención del cuerpo y activa la lectura automática.
3. Cada 5 minutos, la tarea programada `flowt:mail:sync` busca en Gmail los mensajes enviados por esos remitentes a partir del instante en que se conectó la cuenta (`read_from_at`). El backend **no marca los correos como leídos ni modifica etiquetas en Gmail**: lleva su propio registro en la base de datos (`flowt_bank_emails`).
4. Antes de enviar el contenido a la IA, el backend oculta datos sensibles (IBAN, números de tarjeta y DNI/NIE) y recorta el texto a 2.000 caracteres.
5. Gemini extrae los movimientos detectados con un nivel de confianza de 0 a 100.
6. Los correos cuyos movimientos superan todas las comprobaciones de autenticidad (DMARC), importe, fecha, exclusión de palabras dudosas y umbral de confianza se contabilizan solos en el libro de Flowt (`source = 'email'`). Los correos dudosos quedan en estado `needs_review` para que el usuario los revise, edite y apruebe o descarte manualmente.
7. En esta entrega 7.5a la recogida se realiza por consulta periódica cada 5 minutos. El aviso instantáneo desde Gmail (Pub/Sub) queda previsto para la entrega 7.5b.

---

## 2. Conexión con Gmail y permiso de solo lectura

La conexión se gestiona por cuenta de usuario en la tabla `flowt_mail_connections` a través de tres rutas bajo `/api/v1/flowt/mail/gmail`:

- **Inicio (`POST /api/v1/flowt/mail/gmail/connect`)**: genera un parámetro `state` aleatorio de 64 caracteres vinculado al `user_id` autenticado en la sesión del servidor (`flowt.gmail`) con una validez de 10 minutos (`600` segundos) y devuelve la URL de autorización de Google con:
  - `scope`: `https://www.googleapis.com/auth/gmail.readonly`
  - `access_type`: `offline`
  - `prompt`: `consent`
  - `include_granted_scopes`: `false` (evita que Google acumule en el mismo token permisos concedidos previamente en otros flujos)
- **Retorno (`GET /api/v1/flowt/mail/gmail/callback`)**: consume una sola vez el estado de sesión (`session()->pull('flowt.gmail')`), verifica en tiempo constante (`hash_equals`) el parámetro `state`, comprueba que la sesión siga perteneciendo al mismo usuario y no haya expirado, e intercambia el código de autorización con Google.
  - Verifica que el token recibido incluya `https://www.googleapis.com/auth/gmail.readonly` y **rechaza la conexión** si Google devuelve cualquier otro permiso de Gmail (`https://mail.google.com/` o cualquier otro `https://www.googleapis.com/auth/gmail.*`) o si falta el `refresh_token`.
  - Consulta `/gmail/v1/users/me/profile` para obtener la dirección `gmail_account` y el `last_history_id`.
  - Guarda el token (`access_token`, `refresh_token`, `expires_at`) cifrado en base de datos (`encrypted:array`) y redirige a la URL de retorno configurada con `?gmail=connected` (o `?gmail=error` si falla cualquier comprobación).
- **Punto de inicio de lectura (`read_from_at`)**:
  - Al conectar una cuenta de Gmail por primera vez, o al cambiar a una dirección de Gmail distinta de la que estaba registrada, `read_from_at` se fija al instante actual en UTC (`now()->utc()->startOfSecond()`) y `last_read_at` se reinicia a `null`. Así se garantiza que nunca se importen correos históricos anteriores a la conexión.
  - Si el usuario vuelve a conectar la **misma** dirección de Gmail que ya tenía configurada, se conservan `read_from_at` y `last_read_at` para no perder la ventana temporal.
- **Permiso retirado por Google**: si al renovar el token Google responde `invalid_grant` (permiso retirado, contraseña cambiada o, con la pantalla de consentimiento en modo «Testing», a los 7 días de conectar), la conexión pasa sola a `status = 'disconnected'` con `token = null`, se deja un aviso en el log y la app vuelve a pedir «Conectar Gmail». Al reconectar la misma cuenta se recuperan los avisos pendientes desde `last_read_at`. Para que no caduque cada semana, la app de OAuth debe estar publicada («In production»).
- **Desconexión (`DELETE /api/v1/flowt/mail/gmail`)**: marca `status = 'disconnected'`, borra el token cifrado (`token = null`) y limpia la clave de sesión `flowt.gmail`. No elimina los correos registrados en `flowt_bank_emails` ni los enlaces en `flowt_mail_movements`, y no revoca en Google el token del cliente OAuth porque dicho cliente se comparte con el inicio de sesión de la plataforma.
- **Baja de la cuenta de Aether**. Al deshabilitarla o eliminarla, Flowt desactiva la lectura automática y desconecta Gmail. Si el aviso por Pub/Sub está configurado, solicita detener la vigilancia de Gmail y la repone para otras conexiones autorizadas al mismo buzón.

---

## 3. Ajustes de lectura y extracción

Los ajustes residen en `flowt_mail_settings` y se consultan o actualizan mediante `GET /api/v1/flowt/mail/settings` y `PUT /api/v1/flowt/mail/settings`. Si el usuario aún no ha guardado ajustes, `MailSettings::forUser()` devuelve los valores por defecto sin persistir fila.

| Campo | Tipo y límites | Valor por defecto | Comportamiento |
| --- | --- | --- | --- |
| `gemini_api_key` | Cadena nullable, `1..500` caracteres, sin espacios | `null` | Clave personal de Gemini del usuario. Se guarda cifrada (`encrypted`) y nunca se devuelve en respuestas JSON (solo se expone `has_gemini_api_key: bool`). En `PUT`, omitir el campo conserva la clave guardada; enviar `null` la elimina. |
| `model` | Cadena, máx. 100 caracteres, patrón `^gemini-[a-zA-Z0-9._-]+$` | `gemini-3.5-flash-lite` | Modelo de Gemini que invocará el analizador (y el escaneo de tickets). Se elige en Flowt → Ajustes → Correos del banco. |
| `senders` | Lista de hasta 100 correos (`email:rfc`, máx. 254 caracteres) | `[]` | Direcciones de correo exactas de los bancos autorizados, normalizadas a minúsculas y sin duplicados. No admite palabras clave ni operadores de búsqueda de Gmail. |
| `retention_days` | Entero entre `1` y `3650` | `90` | Días durante los cuales se conserva el cuerpo (`body`) del correo antes de que la tarea diaria de poda lo vacíe. |
| `confidence_threshold` | Entero entre `0` y `100` | `90` | Umbral de confianza configurado por el usuario. Para contabilizar automáticamente, el backend aplica siempre `max(90, confidence_threshold)`, por lo que ningún movimiento con confianza inferior a 90 se apunta sin revisión. |
| `enabled` | Booleano | `false` | Activa o detiene la sincronización automática para la cuenta. |

---

## 4. Procesamiento de un correo y estados

### 4.1. Sincronización periódica (`flowt:mail:sync`)

El comando `flowt:mail:sync` se ejecuta cada 5 minutos (`everyFiveMinutes()->withoutOverlapping()`). También acepta `--user=<UUID>` para sincronizar una sola cuenta.

Para cada cuenta con conexión `active` y ajustes con `enabled = true`:
1. Adquiere un bloqueo en caché por usuario (`flowt:mail:sync:{user_id}`) durante 600 segundos para impedir que dos trabajadores procesen la misma bandeja a la vez.
2. Verifica que el usuario esté activo, conserve acceso activo a `flowt`, tenga token OAuth, `gemini_api_key` no vacía y al menos un remitente en `senders`.
3. Construye la consulta para Gmail:
   ```text
   {from:remitente1 from:remitente2 ...} after:<timestamp_unix>
   ```
   El instante `after:` toma como base `last_read_at` restando 1 día (`86400` segundos) para cubrir retrasos de entrega o indexación en Gmail, pero **nunca baja de `read_from_at`** (restando 1 segundo porque el operador `after:` de Gmail es estricto).
4. Recorre hasta 5 páginas de resultados (`maxResults = 50` por página). Por cada identificador de mensaje devuelto por Gmail, crea de forma idempotente (`firstOrCreate` sobre `user_id` y `gmail_message_id`) una fila en `flowt_bank_emails` con estado `pending` y su enlace directo (`https://mail.google.com/mail/u/0/#all/{id}`).
5. Solo cuando la lista completa se ha registrado sin errores se actualiza `last_read_at` en la conexión.
6. A continuación, procesa por orden de antigüedad hasta 25 correos de la cuenta que estén en `pending`, en `failed` con menos de 3 intentos (`attempts < 3`), o atascados en `processing` desde hace más de 10 minutos (`processing_started_at < now()->subMinutes(10)`).

La renovación de la vigilancia de Gmail y la revisión automática de la Renta también requieren una cuenta activa con acceso a Flowt. La revisión de la Renta oculta los datos sensibles de cada concepto antes de enviarlo a Gemini y conserva el concepto guardado.

### 4.2. Estados de un correo (`flowt_bank_emails.status`)

| Estado | Significado |
| --- | --- |
| `pending` | Recibo creado al listar mensajes en Gmail (o tras solicitar un reintento manual), pendiente de descargar y analizar. |
| `processing` | Reclamado por el trabajador actual con un `processing_token` único y `processing_started_at`; incrementa `attempts`. |
| `processed` | Movimientos contabilizados en `flowt_transactions` (`source = 'email'`) y vinculados en `flowt_mail_movements` y `transaction_ids`. |
| `needs_review` | Correo leído cuyos movimientos propuestos requieren confirmación manual antes de contabilizarse. |
| `failed` | Fallo técnico al leer el mensaje en Gmail o al escribir los movimientos (un fallo de Gemini va a revisión, como en Flowt). |
| `discarded` | Correo descartado explícitamente por el usuario; no genera movimientos ni vuelve a procesarse. |

### 4.3. Lectura, verificación DMARC y tapado de datos sensibles

Cuando `ProcessBankEmail` reclama un correo:
1. **Descarga del mensaje**: si el correo aún no tiene `body`, llama a `GET /gmail/v1/users/me/messages/{id}?format=full`.
   - Ignora cualquier parte con nombre de fichero adjunto (`filename !== ''`).
   - Prefiere partes `text/plain` sobre `text/html` (en HTML elimina `<style>` y `<script>`, convierte saltos de bloque en saltos de línea, elimina etiquetas y decodifica entidades).
   - Convierte la codificación a UTF-8 y recorta el cuerpo a 100.000 caracteres, el remitente a 500 y el asunto a 1.000.
2. **Autenticidad DMARC (`authenticated`)**: inspecciona únicamente la **primera** cabecera `Authentication-Results` del mensaje (la que añade el servidor receptor de Google, que empieza por `mx.google.com;`, ignorando cabeceras previas que el remitente pudiera haber falsificado). Descarta los comentarios, incluidos los anidados, y exige una cláusula que empiece por `dmarc=pass` y declare en esa misma cláusula un `header.from` alineado con el dominio del remitente.
3. **Limpieza y tapado (`SanitizeBankEmail::clean`)**, idéntico a `clean_body` y `sanitize_body_for_ai` del lector de Flowt (`tracker-backend/ai_parser.py`): texto visible del cuerpo (sin asunto), solo el bloque entre «Hola, …:» y «Atentamente» si existe, cuentas como `[CUENTA_REDACTADA]`, tarjetas (también enmascaradas, `****1234`) como `[TARJETA_REDACTADA]`, DNI/NIE como `[ID_REDACTADO]` y como mucho **2.000 caracteres**.
4. **Extracción con Gemini (`GeminiBankEmailParser`)**: la misma petición que Flowt. La instrucción de sistema, el catálogo de categorías y el de la Renta están copiados tal cual de `tracker-backend/prompts` en `resources/flowt/mail` (`FlowtMailPrompt` añade las secciones de categorías y Renta igual que `category_instruction()` y `renta_instruction()`), con el esquema en español (`tipo`, `importe`, `moneda`, `fecha`, `descripcion`, `confianza` alta/media/baja, `es_retirada_efectivo`, `categoria_sugerida`, `categoria_confianza`, `renta_tipo`) y el mismo mensaje con `<email_date>` (fecha del correo en RFC 2822, en la zona del usuario) y `<email_content>`. El texto del correo se interpola con los delimitadores internos neutralizados. `temperature: 0`. Regla de producto de Flowt: si el texto menciona Trade Republic, todo es gasto, salvo un ingreso claro: Gemini lo da como `ingreso` y lo marca como intereses, dividendos o venta de inversión para la Renta, o su concepto habla de intereses, dividendos, devolución, reembolso, abono, venta, ingreso o recibido.
   - La respuesta se traduce al formato interno: `alta`/`media`/`baja` = 100/70/40; la categoría sugerida (un código del catálogo de Flowt) pasa a la categoría del sistema con ese código si es de la misma dirección y no es `sin_categorizar`; `renta_tipo` pasa a su `TaxKind` (`ninguno` = `none`).
   - Si Gemini falla (la cuota gratuita se agota pronto) y el remitente es de Unicaja, `UnicajaNoticeParser` intenta las plantillas fijas de sus avisos: compra autorizada con tarjeta, anulación de una autorización, cargo en cuenta (tarjeta, recibo, reintegro), Bizum enviado, traspaso de dinero, ingreso recibido y nómina. Si el aviso encaja entero, el movimiento sale con confianza 100 (70 el traspaso, que va a revisión) y se contabiliza como con la IA, sin categoría salvo en la nómina y la anulación; si no encaja, sigue el respaldo genérico.
   - Si tampoco hay plantilla, `RegexBankEmailParser` propone datos con `confidence: 25` para facilitar la revisión; nunca se contabilizan solos.
   - Diferencias con el prompt de Flowt, tras revisar los avisos reales de Unicaja (2026-12-19): la anulación de una autorización («Se ha anulado la autorización de …») se extrae como ingreso «Anulación [comercio]» porque la compra ya se apuntó como gasto al autorizarse (antes se descartaba y el gasto quedaba vivo); un cargo «en concepto de traspaso de dinero» se extrae como gasto de confianza media para que el usuario confirme adónde fue (antes se descartaba como traspaso propio aunque saliera a otra entidad), y se describen las frases exactas de cargo, Bizum, ingreso y nómina.
   - En `extracted_movements` se guardan únicamente las claves permitidas y acotadas.

### 4.4. Cuándo se contabiliza automáticamente y cuándo pasa a revisión

Igual que el bucle de `tracker-backend/main.py`. Primero, el correo pertenece a la cuenta de Gmail conectada, su remitente figura en `settings->senders`, tiene cuerpo, no es anterior a `read_from_at` y ha superado la verificación DMARC. Después:

- Si no se extrae nada (ni con Gemini ni con el respaldo): `needs_review` con «Fallo total en extracción automática.».
- Más de 10 movimientos: `needs_review` con «Excede máximo de movimientos por correo.».
- Cada movimiento se valida **por separado** (`ValidateMailMovements::branch`, como `validate_parsed_data`) y se descarta si:
  - `kind` no es `income`/`expense`, la divisa no es `EUR`, la descripción pasa de 100 caracteres o la confianza no es válida.
  - El importe no es un número mayor que 0 y menor que 100.000, o no aparece **con ese valor exacto** escrito como número en el texto enviado a la IA (`12,50`, `12.50`, `1.234,56`, `1 234,56`, `1,234.56` o `30`). Se compara en céntimos, no por subcadena de dígitos como Flowt: un saldo de `1.312,50 EUR` ya no valida un importe de 12,50, ni `1.250,00` uno de 125, ni la fecha `19.12.2026` uno de 19,12.
  - La fecha queda a más de 7 días naturales (en la zona del usuario) de la del correo. Se admite ISO con hora (sin desfase cuenta como hora local del usuario, no UTC), `AAAA-MM-DD` (inicio del día local) o `DD/MM/AAAA`; lo que no se entiende toma la fecha del correo. Al contar por días del calendario, una fecha sola de hace justo siete días ya no se rechaza por la hora a la que llegó el correo.
  - La confianza es menor que `max(90, confidence_threshold)`: solo la `alta` se apunta sola (`MIN_CONFIDENCE=alta` de Flowt).
- **Posibles duplicados entre correos**: con la conexión bloqueada (dos avisos no se contabilizan a la vez sin verse), un movimiento se aparta si otro correo del usuario recibido a 30 minutos o menos ya apuntó un movimiento vigente (no anulado) del mismo tipo e importe; los bancos mandan a veces dos avisos por un pago (autorización y cargo). No se descarta: el correo queda en `needs_review` con «Posible duplicado: …» y los demás movimientos del correo se apuntan. Avisos alejados en el tiempo, de otro importe o de otro tipo no se tocan. La aprobación manual no hace esta comprobación.
- Los movimientos válidos se contabilizan. Si se descartó alguno, el correo queda además en `needs_review` («Extracción parcial: …») para que el usuario apunte a mano lo que falte; al aprobarlo se conservan los ya apuntados. Si se descartaron todos: «Movimiento descartado por baja confianza o datos inválidos.».
- La conexión de Gmail y los ajustes no se han desconectado ni desactivado mientras corría la IA, y el usuario dispone de una cartera principal (`wallet_type = 'primary'`) activa en `EUR`.

Si alguna de las comprobaciones del correo no se cumple, el correo no crea movimientos contables y queda en `status = 'needs_review'` con el motivo explicativo en `error_reason` y las propuestas guardadas en `extracted_movements`.

Cuando el correo sí es claro y se contabiliza automáticamente:
- **Ingresos (`income`)**: se registran mediante `RecordTransaction` sin asientos manuales, aplicando el reparto automático configurado en las carteras del usuario (FLOWT-REPARTO-1). Cuentan como nómina (extras del mes y cuotas de deuda) si la categoría, elegida o propuesta por el lector, es la de nómina; sin categoría, si el concepto dice nómina, salario o sueldo. Al aprobar a mano un correo se reparte igual, salvo que se elija una cartera. Si los porcentajes suman más del 100 %, el correo queda en revisión.
- **Gastos (`expense`)**: `PostMailMovements` comprueba primero si el gasto corresponde sin ambigüedad a una suscripción activa del usuario en `EUR` (con cartera activa y fecha de inicio anterior o igual a la fecha local del movimiento):
  1. Busca suscripciones cuyo nombre (de al menos 3 caracteres) esté contenido en el concepto del movimiento. Si coincide exactamente una, usa su `wallet_id`; si coinciden varias, no elige ninguna por nombre.
  2. Si ninguna coincidió por nombre, busca suscripciones cuyo coste para el usuario (`userAmountMinor()`) coincida exactamente con `amount_minor`. Si coincide exactamente una, usa su `wallet_id`.
  3. En cualquier otro caso, carga el gasto en la cartera `primary` activa en `EUR`.
- **Bizum y transferencias salientes**: un Bizum o una transferencia saliente completados a otra persona o empresa se apuntan como gasto aunque no indiquen el propósito (sin categoría si no lo dicen); su confianza depende de que el dinero se moviera, no del motivo. Siguen fuera los traspasos entre cuentas propias, las solicitudes sin pagar y lo devuelto o rechazado. Como Unicaja envía dos avisos por cada transferencia saliente («Transferencia realizada» y «Nuevo pago y cargo en tu cuenta»), el primero se descarta sin pasar por la IA (`status = 'discarded'`) y se contabiliza el de cargo. Igual que la app Flowt desde su PR #144.
- **Reintegros en cajero (`cash_withdrawal: true`)**: un reintegro, retirada o disposición de efectivo completada en un cajero no es un gasto. La IA (y el respaldo por expresiones regulares) lo extrae como `expense` con `cash_withdrawal: true`, y `PostMailMovements` lo contabiliza como una transferencia (`kind = 'transfer'`, concepto `Retirada de efectivo: …`, sin categoría) desde la cartera `primary` a la cartera de efectivo (`wallet_type = 'cash'`) activa en `EUR`. Si no hay ninguna, crea una llamada «Efectivo». No cuenta como gasto ni como ingreso. Mismo comportamiento que la app Flowt desde su PR #142.
- **Idempotencia**: cada movimiento registrado inserta su recibo en `flowt_mail_movements` (`bank_email_id`, `movement_index`, `transaction_id`) dentro de la misma transacción de base de datos que actualiza el estado del correo. Si un intento previo hubiera llegado a crear movimientos, se reutilizan sin duplicarlos.

---

## 5. Revisión manual: aprobar y descartar

Desde la vista de correos o mediante la API, el usuario puede resolver los correos que han quedado pendientes de decisión:

- **Consultar el detalle (`GET /api/v1/flowt/mail/emails/{email}`)**: devuelve el correo completo incluyendo `body` (si aún no ha caducado por retención), `authenticated` y la lista `extracted_movements` propuesta por el analizador. (El listado paginado `GET /api/v1/flowt/mail/emails` omite `body`, `authenticated` y `extracted_movements` para aligerar la respuesta).
- **Aprobar (`POST /api/v1/flowt/mail/emails/{email}/approve`)**:
  - Solo se admite si el correo está en `needs_review` (si ya está en `processed`, responde de forma idempotente con el correo ya procesado; en cualquier otro estado devuelve HTTP 409).
  - Recibe `{ "movements": [ ... ] }` con entre 1 y 20 movimientos editados o confirmados por el usuario (`kind`, `concept`, `amount_minor`, `currency: "EUR"`, `occurred_at`, y opcionalmente `wallet_id`, `category_id` y `cash_withdrawal`). Con `cash_withdrawal: true` el movimiento debe ser `expense` y `wallet_id`, si se indica, es la cartera de origen (no de efectivo) del paso a Efectivo.
  - A diferencia del alta automática, en la aprobación manual **no se exige** que el importe aparezca escrito en el cuerpo del correo (el usuario puede corregir un importe mal leído o aprobar un correo cuyo cuerpo ya haya sido vaciado por retención).
  - Contabiliza los movimientos con `source = 'email'`, registra los enlaces en `flowt_mail_movements`, guarda los UUID en `transaction_ids` y pasa el correo a `processed`.
- **Descartar (`POST /api/v1/flowt/mail/emails/{email}/discard`)**:
  - Admitido cuando el correo está en `needs_review`, `failed` o `pending` (idempotente si ya está en `discarded`; devuelve HTTP 409 si está en `processing` o `processed`).
  - Cambia el estado a `discarded` y limpia `error_reason`. El correo se conserva como recibo para que futuras sincronizaciones no lo vuelvan a importar.

---

## 6. Retención y limpieza de cuerpos (`flowt:mail:prune`)

La tarea programada `flowt:mail:prune` se ejecuta diariamente a las `03:20` (`routes/console.php`):

- Recorre los usuarios y calcula la fecha de corte restando `retention_days` (por defecto 90 días) al instante actual en UTC.
- En todos los correos de la cuenta con `body IS NOT NULL` cuya fecha (`COALESCE(received_at, created_at)`) sea anterior a la fecha de corte, actualiza `body = null`.
- **Conservación de recibos**: nunca se elimina la fila de `flowt_bank_emails` ni las filas de `flowt_mail_movements`. De este modo se libera el texto de los correos antiguos respetando la retención elegida por el usuario sin perder la trazabilidad ni volver a descargar esos mismos `gmail_message_id`.

---

## 7. Errores y reintentos

- **Hasta 3 intentos automáticos**: cuando falla la lectura de Gmail o la contabilización, el correo pasa a `status = 'failed'` y conserva el contador `attempts`. En las siguientes ejecuciones de `flowt:mail:sync`, los correos en `failed` con `attempts < 3` se vuelven a intentar automáticamente.
- **Recuperación de bloqueos huérfanos**: si un trabajador muere mientras un correo está en `processing`, pasados 10 minutos (`processing_started_at < now()->subMinutes(10)`) la siguiente sincronización lo recupera (si `attempts < 3`) o lo marca definitivamente como `failed` con el motivo `"Se interrumpió el último intento."` (si ya había consumido los 3 intentos).
- **Fallos de la cuenta en el log**: cuando el sondeo, el lector o la renovación de la vigilancia no pueden consultar Gmail, se registra un aviso con el id de la conexión y la clase del error (nunca el mensaje, que podría llevar tokens). La salida del `scheduler` no se guarda, así que este aviso es lo que explica un `exit code 1` de `flowt:mail:sync`.
- **Mensajes de error acotados**: el campo `error_reason` solo almacena mensajes genéricos según la etapa en la que se produjo el fallo (`"No se pudo leer el correo de Gmail."`, `"No se pudo analizar el correo con la IA."`, `"No se pudieron registrar los movimientos del correo."`, `"Se interrumpió el último intento."`) o el motivo de validación por el que requiere revisión. Nunca se guardan ni exponen trazas internas, respuestas crudas de Google/Gemini ni claves.
- **Reintento manual (`POST /api/v1/flowt/mail/emails/{email}/retry`)**: disponible únicamente para correos con `status = 'failed'` (en otro estado responde HTTP 409). Reinicia `status = 'pending'`, `attempts = 0`, `error_reason = null`, `processing_token = null` y `processing_started_at = null`, otorgando hasta 3 nuevos intentos en la siguiente sincronización.

---

## 8. Cómo probarlo en local con la consola

1. Abrir `http://localhost:8000/console` e iniciar sesión con una cuenta que tenga la aplicación `flowt` concedida y activada, y al menos una cartera principal activa en `EUR`.
2. En el menú lateral, abrir **Flowt · Correos bancarios**.
3. En la tarjeta **Ajustes de lectura y extracción**:
   - Introducir la clave de API de Gemini (si ya hay una guardada, el indicador muestra `Configurada`; dejar el campo en blanco al guardar conserva la clave existente, o pulsar **Borrar clave** para eliminarla).
   - Indicar el modelo (por defecto `gemini-3.5-flash-lite`), las direcciones de correo de los remitentes bancarios (separadas por coma o salto de línea), los días de retención (`90`), el umbral de confianza (`90`) y marcar **Activar lectura automática de correos**.
   - Pulsar **Guardar ajustes**.
4. En la tarjeta **Conexión con Gmail**:
   - Pulsar **Conectar Gmail** para redirigir a la pantalla de autorización de Google y conceder el permiso de solo lectura. Al volver a `/console?gmail=connected`, la tarjeta mostrará la cuenta conectada, el estado `Conectado` y la marca `Lee desde`.
5. Para lanzar inmediatamente la sincronización en local sin esperar al ciclo de 5 minutos, ejecutar en el contenedor `app`:
   ```bash
   docker compose exec app php artisan flowt:mail:sync
   ```
6. En la tarjeta **Correos bancarios**, filtrar por estado (`En revisión`, `Procesados`, `Fallidos`, etc.) y pulsar **Ver** sobre cualquier correo:
   - Se mostrará el remitente, asunto, verificación DMARC, motivo (`error_reason`), enlace a Gmail, cuerpo del correo y la tabla editable de movimientos extraídos.
   - Si el correo está en `needs_review`, se pueden ajustar las filas (tipo, concepto, importe, fecha, cartera, categoría), añadir o quitar filas y pulsar **Aprobar movimientos**, o bien **Descartar correo**.
   - Si el correo está en `failed`, se puede pulsar **Reintentar** o **Descartar correo**.

---

## 9. Puesta en marcha con un Gmail real

El flujo de correos bancarios reutiliza las credenciales del cliente OAuth de Google que ya emplea la plataforma para el inicio de sesión (`GOOGLE_CLIENT_ID` y `GOOGLE_CLIENT_SECRET`), pero solicita un permiso distinto y vuelve a una ruta de callback propia.

Para utilizarlo con una cuenta de Gmail real, sigue estos pasos en el proyecto de Google Cloud y en la configuración del entorno:

1. **Activar la API de Gmail en Google Cloud**:
   - Entra en la consola de Google Cloud y selecciona el mismo proyecto donde está configurado el cliente OAuth de inicio de sesión de Aether.
   - Ve al catálogo o biblioteca de APIs y servicios del proyecto, busca **Gmail API** y actívala.
2. **Añadir el permiso de solo lectura en la pantalla de consentimiento OAuth**:
   - Dentro de la configuración de la pantalla de consentimiento OAuth del proyecto, edita los permisos (scopes) configurados para la aplicación y añade el alcance de solo lectura de Gmail:
     ```text
     https://www.googleapis.com/auth/gmail.readonly
     ```
   - No añadas permisos de lectura/escritura ni de acceso completo al buzón: el backend rechaza en el callback cualquier token que traiga otros alcances de Gmail distintos de `gmail.readonly`.
   - Si la pantalla de consentimiento está publicada en modo de prueba (no verificada públicamente por Google), asegúrate de que la dirección de Gmail que vayas a conectar figure en la lista de usuarios de prueba autorizados del proyecto.
3. **Autorizar el URI de redirección del callback de correos**:
   - En la sección de credenciales del proyecto, edita el cliente OAuth 2.0 de aplicación web existente (`GOOGLE_CLIENT_ID`) y añade en la lista de URI de redirección autorizados la ruta de callback de Flowt:
     - En local: `http://localhost:8000/api/v1/flowt/mail/gmail/callback`
     - En un dominio propio: `https://<tu-dominio>/api/v1/flowt/mail/gmail/callback`
4. **Variables de entorno en `.env`**:
   - Comprueba que `GOOGLE_CLIENT_ID` y `GOOGLE_CLIENT_SECRET` estén definidos.
   - Opcionalmente, ajusta las dos variables específicas de `config/flowt.php` (también documentadas en `.env.example`):
     - `FLOWT_GMAIL_REDIRECT_URI`: URI exacto registrado en Google Cloud para el callback de Gmail (si se omite, toma `<APP_URL>/api/v1/flowt/mail/gmail/callback`).
     - `FLOWT_GMAIL_RETURN_URL`: URL del frontend o consola a la que el backend redirige al navegador tras completar el callback con `?gmail=connected` o `?gmail=error` (si se omite, usa `AETHER_GOOGLE_RETURN_URL`, que por defecto es `/console`).
5. **Ejecución de las tareas programadas**:
   - Asegúrate de que el planificador de Laravel esté activo para que se ejecuten `flowt:mail:sync` (cada 5 minutos) y `flowt:mail:prune` (todos los días a las `03:20`).
