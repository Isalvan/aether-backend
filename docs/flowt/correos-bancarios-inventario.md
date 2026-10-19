# Inventario del procesado actual de correos bancarios de Flowt

Inventario de solo lectura de `../flowt/tracker-backend` (2026-10-14), base de la entrega 7.5. Las rutas `../flowt/...` son del repositorio de la aplicación actual. Las decisiones del propietario sobre la 7.5 están en el apartado final.

**Alcance y método.** Revisé documentación y código fuente de `../flowt` y de su backend, además de las pantallas pertinentes. No ejecuté código ni accedí a credenciales, registros o carpetas excluidas. Las referencias señalan líneas del código consultado; “confirmado” describe lo que el código o la interfaz muestran, y “deducido” indica consecuencias o límites inferidos de ese comportamiento.

## 1. Flujo: activación, búsqueda y marcado

- **Programado:** el workflow de GitHub Actions tiene un cron cada 30 minutos y permite también iniciar el workflow manualmente. [`.github/workflows/run_tracker.yml`](../flowt/.github/workflows/run_tracker.yml:4-6)
- **Manual en local:** `python main.py` aparece como comando de ejecución en el README; `start.bat` ejecuta `main.py --verbose`, y `actualizar_gastos.bat` también lo invoca. [README.md](../flowt/tracker-backend/README.md:100-105), [start.bat](../flowt/tracker-backend/start.bat:13-15), [actualizar_gastos.bat](../flowt/actualizar_gastos.bat:5-9)
- **Webhook:** existe un endpoint HTTP POST que llama a `process_emails()`. Exige `WEBHOOK_TOKEN` en `Authorization: Bearer …`; el código no permite otros métodos. [main.py](../flowt/tracker-backend/main.py:899-931)
- **Consulta:** Gmail busca mensajes con `is:unread` y, cuando se configuran remitentes, añade `from:<remitente>` o una expresión OR. Limita cada búsqueda a `MAX_EMAILS_PER_RUN` (por defecto, 10). No se ve filtro por etiqueta bancaria; la selección es por no leído y remitente. [gmail_client.py](../flowt/tracker-backend/gmail_client.py:60-94), [main.py](../flowt/tracker-backend/main.py:71-79)
- **Contenido leído:** carga el mensaje completo, toma asunto, remitente, fecha, resultados de autenticación y `Message-ID`, y extrae texto plano si está disponible. [gmail_client.py](../flowt/tracker-backend/gmail_client.py:96-127)
- **Marcado:** al terminar, elimina la etiqueta `UNREAD`. El backend registra que el correo está procesado; si no puede marcarlo, registra un error. [gmail_client.py](../flowt/tracker-backend/gmail_client.py:134-151), [main.py](../flowt/tracker-backend/main.py:883-897)
- **Conclusión:** la frecuencia de 30 minutos está confirmada para GitHub Actions; no encontré una configuración de periodicidad en la ruta local. El marcado como leído depende de permisos `gmail.modify`, no de `gmail.readonly`. [`.github/workflows/run_tracker.yml`](../flowt/.github/workflows/run_tracker.yml:4-6), [gmail_client.py](../flowt/tracker-backend/gmail_client.py:12-14)

## 2. Bancos y formatos reconocidos

El catálogo identifica por fragmentos del remitente: Revolut, Unicaja, BBVA, Santander, CaixaBank, ING, Sabadell, N26 y Trade Republic. La coincidencia busca el texto del remitente sin distinguir mayúsculas; cualquier remitente no reconocido se etiqueta como `Banco`. [prompts/banks.json](../flowt/tracker-backend/prompts/banks.json:1-11), [main.py](../flowt/tracker-backend/main.py:56-61)

La extracción principal no implementa un parser específico por banco: envía el cuerpo a Gemini con reglas comunes y algunas reglas explícitas para notificaciones de Unicaja. Extrae tipo, importe, moneda, fecha, descripción y confianza; no hay campo de tarjeta en el esquema runtime consultado. Para Unicaja, las reglas mencionan compras autorizadas, recargas excluidas, anulaciones, ingresos y Bizum salientes con concepto explícito. [ai_parser.py](../flowt/tracker-backend/ai_parser.py:71-106), [ai_parser.py](../flowt/tracker-backend/ai_parser.py:109-124)

**Importante:** hay una diferencia entre esquemas. `schema.json` define `es_interno` y admite valores nulos para algunos campos, mientras el esquema que realmente carga `ai_parser.py` es `prompts/response_schema.json` si existe, o el esquema incorporado en el código. Este último exige los campos básicos y no incluye `es_interno` entre los campos declarados. `load_prompt_configuration()` puede ampliar el esquema runtime con los dos campos de categoría. [schema.json](../flowt/tracker-backend/schema.json:1-40), [ai_parser.py](../flowt/tracker-backend/ai_parser.py:109-147)

El respaldo por regex es genérico: busca importes junto a EUR/€, infiere ingreso mediante palabras clave, intenta obtener la descripción con patrones de “en”, “concepto” o “comercio”, y busca fecha `DD/MM/YY(YY)`; si no la encuentra, usa la fecha del correo. Excluye textos que contengan “SISTEMA DE RECARGAS” o “RECARGA”. Devuelve confianza baja. [fallback_logic.py](../flowt/tracker-backend/fallback_logic.py:61-163)

## 3. Análisis con IA y fallback

- **Proveedor y modelo:** Google Gemini mediante el SDK `google.genai`. El modelo se lee de `AI_MODEL`, con valor por defecto `gemini-3.5-flash`; la temperatura se lee de `AI_TEMPERATURE`, con valor por defecto 0. [ai_parser.py](../flowt/tracker-backend/ai_parser.py:6-18), [ai_parser.py](../flowt/tracker-backend/ai_parser.py:150-181)
- **Protección previa:** antes de enviar contenido a Gemini, se sustituyen patrones de IBAN, tarjetas y DNI/NIE, y se limita el texto a 2.000 caracteres. [ai_parser.py](../flowt/tracker-backend/ai_parser.py:21-44)
- **Prompt:** pide extraer movimientos confirmados, priorizar precisión, excluir operaciones pendientes o fallidas, recargas y transferencias internas, interpretar cantidades europeas, usar fecha del correo cuando falta fecha de operación, no inventar datos y tratar el email como contenido no confiable. También incluye reglas particulares de Unicaja y define niveles de confianza. [ai_parser.py](../flowt/tracker-backend/ai_parser.py:71-106)
- **Salida:** una lista JSON de movimientos con tipo gasto/ingreso, importe positivo, EUR, fecha, descripción breve y confianza; categorías se agregan como campos opcionales al esquema runtime. [ai_parser.py](../flowt/tracker-backend/ai_parser.py:109-147)
- **Cuándo se usa fallback:** `main.py` lo invoca cuando la extracción con Gemini no devuelve movimientos; si tampoco hay resultado válido, manda el correo a revisión. [main.py](../flowt/tracker-backend/main.py:712-721)
- **Validación y diferencias:** se exige tipo, importe positivo inferior a 100.000, EUR, descripción de hasta 100 caracteres y confianza válida; se comprueba que los dígitos del importe aparezcan en el cuerpo. [main.py](../flowt/tracker-backend/main.py:131-170)
- **Regla adicional:** el código cambia a `gasto` el tipo de todos los resultados cuando detecta “trade republic” en el texto sanitizado. Es una regla temporal explícita del parser. [ai_parser.py](../flowt/tracker-backend/ai_parser.py:183-190)
- **Riesgo confirmado:** si falla Gemini o el JSON, `extract_with_gemini()` devuelve `None`; `main.py` intenta rescatarlo con regex. El fallback puede inferir tipo a partir de palabras clave y usa confianza baja, por lo que su resultado puede necesitar revisión. [ai_parser.py](../flowt/tracker-backend/ai_parser.py:172-193), [fallback_logic.py](../flowt/tracker-backend/fallback_logic.py:93-120), [main.py](../flowt/tracker-backend/main.py:712-721)

## 4. Categorías y cartera/hucha

La IA recibe un catálogo de categorías de gasto e ingreso y reglas para sugerir una categoría con confianza independiente de la confianza de extracción. La instrucción recalca que es una propuesta, no una decisión confirmada, y limita inferencias basadas solo en nombres o descriptores genéricos. [category_suggestions.py](../flowt/tracker-backend/category_suggestions.py:20-34), [prompts/categories.json](../flowt/tracker-backend/prompts/categories.json:1-21)

El backend valida que la categoría exista y corresponda al tipo de movimiento. Una categoría inválida o `sin_categorizar` no descarta el movimiento: simplemente no añade campos de sugerencia. [category_suggestions.py](../flowt/tracker-backend/category_suggestions.py:8-17)

La asignación de hucha no la decide el catálogo de categorías. El código busca coincidencias con suscripciones configuradas por nombre de concepto o importe; si una suscripción coincide, usa su `hucha_id` si está disponible; en ciertos casos recurre a la hucha predeterminada. [main.py](../flowt/tracker-backend/main.py:190-221) La lógica financiera adicional consulta `suscripciones` y `huchas` del propietario. [main.py](../flowt/tracker-backend/main.py:271-283)

**Límite:** no hay evidencia en el flujo de que una categoría sugerida determine automáticamente la cartera del movimiento. Las reglas detalladas de selección de hucha dependen de configuración financiera existente y de más código de `main.py`; no conviene tratar la sugerencia de categoría como una asignación financiera confirmada.

## 5. Revisión, estados y persistencia en Firestore

Hay dos circuitos que conviene distinguir:

1. **Revisión inicial del correo:** correos con autenticación no satisfactoria, extracción fallida, exceso de movimientos, datos inválidos o baja confianza pueden guardarse en `correos_pendientes`. [main.py](../flowt/tracker-backend/main.py:635-754), [main.py](../flowt/tracker-backend/main.py:841-897) La pantalla “Revisión manual” muestra pendientes, permite editar tipo, concepto, importe, fecha y hucha, y aprobar o descartar. [ManualReviewView.tsx](../flowt/src/components/manual/ManualReviewView.tsx:17-28), [ManualReviewView.tsx](../flowt/src/components/manual/ManualReviewView.tsx:120-166), [ManualReviewView.tsx](../flowt/src/components/manual/ManualReviewView.tsx:170-200)
2. **Revisión posterior de movimientos:** cuando `FLOWT_REVIEW_ENABLED` está activo, el sistema crea trabajos `review_jobs` para movimientos compatibles. Estados consultados por la cola incluyen `pending`, `retryable_error` y `waiting_evidence`; hay otros estados de procesamiento, por ejemplo `completed` y `needs_user_input`. [reviews/processing.py](../flowt/tracker-backend/reviews/processing.py:19-20), [reviews/processing.py](../flowt/tracker-backend/reviews/processing.py:64-101), [reviews/service.py](../flowt/tracker-backend/reviews/service.py:77-82), [reviews/service.py](../flowt/tracker-backend/reviews/service.py:379-380)

En el circuito inicial, el código guarda una entrada pendiente con identificador derivado del ID de Gmail, propietario, cuerpo y fecha del correo, motivo y marcas de tiempo; el código que escribe esos campos está en `save_to_pending_review`. [main.py](../flowt/tracker-backend/main.py:564-590) La pantalla da al usuario la opción de aprobar con los datos corregidos o descartar definitivamente. [ManualReviewView.tsx](../flowt/src/components/manual/ManualReviewView.tsx:120-166)

**Colecciones relacionadas observables en el código:**

- `movimientos`: movimiento creado; incluye propietario, banco inferido, tipo, concepto, importe, moneda, fecha, confianza, versión del prompt, `email_id` y, cuando procede, campos de categoría. [main.py](../flowt/tracker-backend/main.py:810-825)
- `correos_pendientes`: cola de revisión inicial; el campo exacto y motivo se escriben en `save_to_pending_review`. [main.py](../flowt/tracker-backend/main.py:564-590)
- `correos_historico`: correo procesado, cuerpo limpiado, fecha, IDs de movimientos, propietario y expiración a 90 días. [main.py](../flowt/tracker-backend/main.py:858-872)
- `email_processing`: recibo durable por correo, lista de IDs de movimientos y estado de resolución/procesamiento. [reviews/processing.py](../flowt/tracker-backend/reviews/processing.py:23-61)
- `review_jobs`: trabajos de revisión vinculados a movimiento/correo, con estado, intentos y marcas de tiempo. [reviews/processing.py](../flowt/tracker-backend/reviews/processing.py:83-100)
- `review_handoffs`: traspasos de aprobaciones manuales para que una ejecución posterior publique los trabajos asociados. [reviews/processing.py](../flowt/tracker-backend/reviews/processing.py:147-181)

La aplicación presenta el cuerpo del correo y un formulario editable; además tiene pestañas de revisión e histórico. [ManualReviewView.tsx](../flowt/src/components/manual/ManualReviewView.tsx:33-42), [CorreosOrchestrator.tsx](../flowt/src/components/correos/CorreosOrchestrator.tsx:22-45)

## 6. Idempotencia y errores

- Para cada movimiento, el ID de Firestore se deriva de `email_id` más el índice de movimiento, con SHA-256; esto estabiliza el ID para una extracción con el mismo orden. [main.py](../flowt/tracker-backend/main.py:759-762)
- La escritura se realiza en transacción y comprueba los documentos existentes antes de crear; el procesamiento durable también registra las ramas y movimientos asociados al correo. [main.py](../flowt/tracker-backend/main.py:312-338), [reviews/processing.py](../flowt/tracker-backend/reviews/processing.py:39-51)
- El recibo durable está separado por propietario y correo, y el código evita volver a ejecutar extracción en ciertos casos de interrupción; envía el correo a revisión para recuperar ramas conocidas. [reviews/processing.py](../flowt/tracker-backend/reviews/processing.py:1-7), [main.py](../flowt/tracker-backend/main.py:673-705)
- Aprobaciones manuales se entregan mediante `review_handoffs`; si falla su consumo, se conserva el registro para reintento. El drenaje procesa hasta 50 por ejecución. [reviews/processing.py](../flowt/tracker-backend/reviews/processing.py:147-181)
- **Riesgo inferido:** el ID por índice depende de que el parser devuelva los movimientos en el mismo orden. Cambios de extracción u orden pueden producir IDs diferentes; el recibo de procesamiento reduce algunos riesgos, pero no equivale a una clave de negocio independiente del contenido.
- **Errores Gmail:** `HttpError` al buscar o leer da como resultado una lista vacía; al marcar como leído devuelve `False`. Si el servicio Gmail no está disponible, la búsqueda devuelve lista vacía. [gmail_client.py](../flowt/tracker-backend/gmail_client.py:65-68), [gmail_client.py](../flowt/tracker-backend/gmail_client.py:129-151)
- **Errores IA:** se convierten en `None` y disparan el fallback; si este tampoco obtiene movimiento, se deriva el correo a revisión. [ai_parser.py](../flowt/tracker-backend/ai_parser.py:172-193), [main.py](../flowt/tracker-backend/main.py:712-721)
- **Reintento:** los correos fallidos al marcarlos como leídos pueden volver a aparecer en una búsqueda posterior por `is:unread`; la idempotencia de Firestore trata de evitar duplicados. No encontré en la ruta Gmail una política explícita de reintentos con backoff. [gmail_client.py](../flowt/tracker-backend/gmail_client.py:85-94), [gmail_client.py](../flowt/tracker-backend/gmail_client.py:134-151)

## 7. Servidor MCP y relación con el procesado

`mcp_server.py` sirve un endpoint MCP para que asistentes autorizados consulten y gestionen funciones de Flowt. Incluye herramientas de finanzas, herramientas de revisión y operaciones sobre correos pendientes; no es el consumidor que consulta Gmail ni el parser que crea movimientos desde correos. [mcp_server.py](../flowt/tracker-backend/mcp_server.py:1-8), [mcp_server.py](../flowt/tracker-backend/mcp_server.py:74-85), [mcp_server.py](../flowt/tracker-backend/mcp_server.py:123-136), [mcp_server.py](../flowt/tracker-backend/mcp_server.py:185-188)

`mcp_auth.py` implementa autorización OAuth para esos clientes y administra concesiones/tokens en Firestore. El despliegue de revisión usa `Dockerfile.review` para arrancar `mcp_server:app`. [mcp_auth.py](../flowt/tracker-backend/mcp_auth.py:192-205), [mcp_auth.py](../flowt/tracker-backend/mcp_auth.py:244-244), [Dockerfile.review](../flowt/tracker-backend/Dockerfile.review:1-11)

**Distinción importante:** existe una herramienta MCP relacionada con correos pendientes, pero eso no implica que MCP forme parte del recorrido de Gmail → extracción → creación automática. El endpoint de ingesta está en `main.py`; MCP expone revisión/finanzas.

## 8. Configuración

Variables leídas por el código de ingesta/parser/revisión:

- `BANK_SENDER`: remitentes de Gmail separados por comas.
- `UID_PROPIETARIO`: propietario cuyos datos se procesan.
- `MAX_EMAILS_PER_RUN`: máximo por tanda, valor por defecto 10.
- `AI_MODEL`: modelo Gemini, valor por defecto `gemini-3.5-flash`.
- `GEMINI_API_KEY`: clave necesaria para crear el cliente Gemini.
- `AI_TEMPERATURE`: temperatura, valor por defecto 0.
- `MIN_CONFIDENCE`: umbral mínimo, valor por defecto `alta`.
- `FLOWT_REVIEW_ENABLED`: activa el circuito de trabajos de revisión.
- `WEBHOOK_TOKEN`: autenticación del webhook.
- `K_SERVICE` y `GITHUB_ACTIONS`: usadas para impedir login OAuth interactivo en ciertos entornos.

Referencias: [main.py](../flowt/tracker-backend/main.py:63-79), [main.py](../flowt/tracker-backend/main.py:555-555), [main.py](../flowt/tracker-backend/main.py:910-923), [ai_parser.py](../flowt/tracker-backend/ai_parser.py:14-18), [ai_parser.py](../flowt/tracker-backend/ai_parser.py:160-180), [reviews/processing.py](../flowt/tracker-backend/reviews/processing.py:19-20), [gmail_client.py](../flowt/tracker-backend/gmail_client.py:39-43)

El acceso Gmail usa el alcance `gmail.modify`; el flujo local lee `credentials.json` y `token.json`, y el backend puede leer `serviceAccountKey.json` para Firebase. No abrí esos archivos. [gmail_client.py](../flowt/tracker-backend/gmail_client.py:12-14), [gmail_client.py](../flowt/tracker-backend/gmail_client.py:21-26), [main.py](../flowt/tracker-backend/main.py:103-120)

El README enumera configuración de entorno y secretos del workflow, pero hay discrepancias entre documentación y código: por ejemplo, el README describe `MIN_CONFIDENCE` y un modelo Gemini distinto en texto introductorio, mientras el código fija sus valores por defecto propios. Para la descripción del comportamiento ejecutable prioricé el código. [README.md](../flowt/tracker-backend/README.md:56-80), [README.md](../flowt/tracker-backend/README.md:123-137), [main.py](../flowt/tracker-backend/main.py:71-79)

## 9. Diferencias y riesgos para `aether-backend`; preguntas al propietario

La decisión vigente para 7.5 es conectar Gmail por usuario mediante OAuth con permiso `gmail.readonly` y botón «Conectar Gmail». El código antiguo usa OAuth local con `gmail.modify`, una identidad de propietario configurada por entorno y una acción destructiva sobre la etiqueta `UNREAD`. Por tanto, no se puede reproducir literalmente el mecanismo de acceso o marcado sin contradecir la decisión actual. [gmail_client.py](../flowt/tracker-backend/gmail_client.py:12-14), [gmail_client.py](../flowt/tracker-backend/gmail_client.py:134-147), [main.py](../flowt/tracker-backend/main.py:71-79)

Puntos a resolver de producto/diseño antes o durante la 7.5:

- **Idempotencia sin modificar Gmail:** `gmail.readonly` no permite quitar `UNREAD`; Aether necesitará una marca propia por usuario y correo (por ejemplo, ID del mensaje y estado de procesamiento). Esta es una consecuencia de comparar la decisión actual con el comportamiento antiguo.
- **Borrador frente a contabilización:** el legado escribe movimientos automáticamente, mientras que el criterio del plan para correos indica revisión previa cuando corresponda. Aether debe mantener la regla vigente de que `PostTransaction` es el único punto que contabiliza un movimiento; la extracción o revisión no debería contabilizar por una ruta paralela.
- **Importes:** el sistema antiguo trabaja con `float` en extracción y validación; Aether requiere unidades mínimas enteras (`*_minor`). La conversión y el redondeo deben especificarse y probarse sin heredar coma flotante como formato persistido.
- **Propiedad y configuración:** el legado fija propietario/remitentes mediante entorno; Aether debe asociar conexión Gmail y remitentes/configuración bancaria al usuario autenticado, sin valores por usuario único fijados en código.
- **Privacidad y retención:** el legado guarda cuerpo limpiado del correo en Firestore con TTL de 90 días; Aether debe decidir qué metadatos/cuerpo conserva y por cuánto tiempo. [main.py](../flowt/tracker-backend/main.py:858-872)
- **Catálogo de bancos:** los nombres detectados son una clasificación visual por fragmentos del remitente, no una garantía de autenticidad del emisor. La validación de `Authentication-Results` está en el flujo y los fallos se derivan a revisión. [gmail_client.py](../flowt/tracker-backend/gmail_client.py:100-107), [main.py](../flowt/tracker-backend/main.py:656-668)
- **Diferencias de esquema:** aclarar si categorías son sugerencias de IA, si deben aplicarse o mostrarse para aceptación, y qué esquema legado sirve de referencia. El `schema.json` raíz no coincide con el esquema runtime. [schema.json](../flowt/tracker-backend/schema.json:1-40), [ai_parser.py](../flowt/tracker-backend/ai_parser.py:109-147)
- **MCP:** el servidor legacy integra revisión y finanzas, pero el plan actual dejó MCP fuera de entregas anteriores. No es dependencia necesaria del procesado de correos. [mcp_server.py](../flowt/tracker-backend/mcp_server.py:1-8)

**Preguntas para el propietario:**

1. ¿La revisión inicial debe ser siempre obligatoria antes de contabilizar, o solo para movimientos ambiguos/de baja confianza?
2. ¿Qué datos del correo deben conservarse para revisión y con qué periodo de retención?
3. ¿Qué remitentes y bancos se consideran dentro del alcance inicial, y podrá configurarlos cada usuario desde la API?
4. ¿Se mantiene Gemini como proveedor/modelo inicial, o la 7.5 debe dejar el proveedor intercambiable/configurable?
5. ¿La revisión posterior automática y el MCP quedan expresamente fuera de 7.5, conservando solo revisión inicial de correos?

## Entrega y comprobaciones

- **Hallazgo:** el legado combina consulta Gmail, extracción Gemini con fallback, escritura de movimientos en Firestore y dos formas de revisión; el MCP es una superficie aparte de finanzas/revisión.
- **Archivos modificados:** ninguno.
- **Comprobaciones:** lecturas y búsquedas estáticas solamente; no ejecuté Python, Node, Docker ni integraciones externas.
- **Limitación:** no abrí las carpetas de datos de revisión ni archivos protegidos; describí los campos a partir del código que los escribe y consume.

## Decisiones del propietario (2026-10-14)

- Gmail por OAuth de solo lectura y botón «Conectar Gmail» por usuario; procesado al llegar el correo (aviso de Gmail por Pub/Sub, entrega 7.5b) con un sondeo de respaldo.
- Tabla por correo con id de Gmail, enlace, cuerpo para revisión (retención configurable, 90 días por defecto) y estado.
- Los movimientos claros se apuntan solos; solo los dudosos van a revisión.
- Gemini con la clave de cada usuario, guardada cifrada.
- La revisión posterior automática queda fuera; los servidores MCP de Flowt y Zenith van en una entrega propia después de la 7.5.
