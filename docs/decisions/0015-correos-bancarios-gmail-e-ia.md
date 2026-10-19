# ADR-0015: Lectura de correos bancarios con Gmail de solo lectura, clave Gemini por usuario y revisión por umbral

- **Estado**: Aceptado
- **Fecha**: 2026-10-15
- **Contexto**:
  En la aplicación Flowt original sobre Firebase ([correos-bancarios-inventario.md](../flowt/correos-bancarios-inventario.md)), una función programada cada 5 minutos leía correos bancarios de Gmail con el alcance `gmail.modify` (marcándolos como leídos en el buzón del usuario), utilizaba una clave de Gemini global del servidor o guardada en claro en Firestore y creaba directamente los movimientos extraídos sin tapar datos sensibles ni verificar autenticidad DMARC. Al migrar esta funcionalidad a `aether-backend` (Fase 7.5), se necesita preservar el alta automática de movimientos claros sin modificar el buzón de Gmail del usuario, aislando las credenciales por cuenta, reduciendo la exposición de datos bancarios ante el proveedor de IA y reteniendo en revisión cualquier correo dudoso o no autenticado.

## Opciones consideradas

1. **Reproducir el diseño de Firebase (`gmail.modify`, clave global de IA y contabilización directa sin revisión)**:
   - Simplifica la migración inicial, pero exige permiso de escritura sobre el buzón de Gmail del usuario, centraliza el coste y las cuotas de Gemini en el servidor y permite que una alucinación de la IA o un correo falsificado altere directamente los saldos de las carteras.
2. **Dejar todos los correos en borrador para confirmación manual obligatoria**:
   - Elimina el riesgo de apuntes automáticos erróneos, pero pierde la automatización principal que ya tenía la aplicación en los avisos claros de cargos y abonos.
3. **Permiso `gmail.readonly` con registro propio de estado, clave de Gemini cifrada por usuario, saneamiento previo y contabilización automática condicionada a verificación DMARC, validación estricta y umbral de confianza (con bandeja de revisión para el resto)**:
   - Mantiene el buzón de Gmail intacto, cifra tanto el token OAuth como la clave de IA por cuenta, oculta IBAN, tarjetas y documentos antes de llamar a Gemini y separa los movimientos claros (que se contabilizan solos) de los dudosos (que quedan en `needs_review`).

## Decisión

Se adopta la **Opción 3**, dividida en dos entregas (7.5a para el flujo completo con consulta programada cada 5 minutos y 7.5b para el aviso instantáneo mediante Pub/Sub):

1. **Gmail en modo estrictamente de solo lectura**:
   - La conexión OAuth solicita únicamente `https://www.googleapis.com/auth/gmail.readonly` con `include_granted_scopes=false` y rechaza en el callback cualquier token que incluya otros permisos de Gmail.
   - El backend nunca marca mensajes como leídos ni altera etiquetas en Gmail. Lleva su propio registro en `flowt_bank_emails` (único por `(user_id, gmail_message_id)`) y fija `read_from_at` al conectar una cuenta por primera vez o al cambiar de dirección de Gmail para no importar el historial previo.
2. **Credenciales por usuario cifradas en reposo y nunca expuestas**:
   - El token OAuth (`flowt_mail_connections.token`, cast `encrypted:array`) y la clave de Gemini de cada usuario (`flowt_mail_settings.gemini_api_key`, cast `encrypted`) se almacenan cifrados en PostgreSQL y se ocultan en serialización. La API solo devuelve el booleano `has_gemini_api_key` y metadatos de estado de la conexión.
3. **Tapado de datos sensibles y defensa frente a contenido hostil**:
   - Antes de invocar a Gemini (`GeminiBankEmailParser`) o al analizador de respaldo (`RegexBankEmailParser`), `SanitizeBankEmail` enmascara códigos IBAN (`[IBAN OCULTO]`), numeraciones de tarjeta de 13 a 19 dígitos (`[TARJETA OCULTA]`) y DNI/NIE (`[DOCUMENTO OCULTO]`), y recorta el texto a 2.000 caracteres.
   - Se ignoran los adjuntos, se verifica la primera cabecera `Authentication-Results` de Google (`mx.google.com;`, `dmarc=pass` y `header.from` coincidente con el remitente) y se exige que los dígitos del importe extraído aparezcan literalmente en el texto saneado.
4. **Contabilización automática de claros y revisión de dudosos**:
   - Si el correo supera DMARC, procede de un remitente autorizado, no usa el respaldo sin IA, no contiene palabras excluidas (`recarga`, `pendiente`, `fallido`, `rechazado`, `anulado`, `traspaso interno`, `transferencia interna`) y todos sus movimientos (`1..20`, en `EUR`, menores de `100.000,00 €`) alcanzan una confianza `>= max(90, confidence_threshold)`, se contabilizan automáticamente con `source = 'email'` y recibo idempotente en `flowt_mail_movements`.
   - En cualquier otro caso, el correo queda en `needs_review` para que el usuario lo apruebe (pudiendo editar los movimientos) o lo descarte.
5. **Retención acotada del cuerpo**:
   - La tarea diaria `flowt:mail:prune` vacía `body = null` una vez superados los `retention_days` del usuario (por defecto 90 días), conservando la fila del correo y sus enlaces contables para mantener la idempotencia.

## Consecuencias

- **Positivas**:
  - El buzón de Gmail del usuario no sufre modificaciones y el permiso concedido es el mínimo posible (`gmail.readonly`).
  - Cada cuenta utiliza su propia clave de Gemini cifrada, sin compartir cuota ni exponer secretos en respuestas HTTP, logs o errores.
  - Un correo sin `dmarc=pass`, con un importe inventado por la IA o extraído mediante el respaldo por expresiones regulares nunca mueve saldos sin aprobación humana.
  - La tabla `flowt_mail_movements` dentro de la misma transacción que `PostTransaction` impide duplicar asientos en reintentos o aprobaciones repetidas.
- **Negativas / costes**:
  - Cada usuario que active la función debe generar y configurar su propia clave de Gemini y la lista exacta de remitentes bancarios.
  - En la entrega 7.5a la latencia de detección es de hasta 5 minutos (`flowt:mail:sync`).
- **Seguimiento requerido**:
  - Completar en la entrega 7.5b la recepción de avisos push de Gmail mediante Google Cloud Pub/Sub apoyándose en `last_history_id`, manteniendo `flowt:mail:sync` como mecanismo de respaldo.
