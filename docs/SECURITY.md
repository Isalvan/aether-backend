# Seguridad del backend

Requisitos derivados de [PROJECT.md](../PROJECT.md). Son criterios de implementación; su presencia aquí no implica que estén completados. Ver [STATUS.md](../STATUS.md).

## Identity y admisión

- Registro cerrado: una identidad de Google tampoco evita la invitación/autorización administrativa.
- Contraseña con hash del framework. Tokens de invitación almacenados como hash, caducidad, uso único y consumo atómico con registro.
- Respuestas públicas sin enumeración de cuentas. Rate limiting en login, registro, invitaciones y recuperación.
- Rotar sesión al autenticar e invalidar al salir. Deshabilitar/borrar una cuenta debe bloquear también sesiones ya abiertas.
- Verificar explícitamente la identidad externa; no unir cuentas por coincidencia de correo sin un flujo seguro de vinculación.
- Protección del último administrador y bootstrap sin identidades personales codificadas.

## Autorización y aislamiento

Obtener propietario desde sesión. Filtrar consultas, autorizar la operación y comprobar referencias hijas. Cubrir con tests A/B, incluyendo listados, recursos individuales, actualizaciones y trabajos en segundo plano. Una aplicación desactivada no debe poder usarse llamando directamente a la API.

Admin gestiona cuentas y operación; no implica lectura de finanzas, correos bancarios o entrenamientos ajenos. Cualquier soporte excepcional requiere diseño explícito, propósito, duración y auditoría.

## Navegador y red

Cookies de sesión HttpOnly y Secure en producción; CSRF; orígenes CORS explícitos y dominios de confianza controlados. Configurar SameSite según dominios reales. No guardar credenciales duraderas en localStorage. Datos/broker privados; únicamente proxy HTTPS expuesto en producción.

## Secretos y observabilidad

Secretos por entorno, fuera del repositorio. No imprimir `.env` o configuración completa. Auditar acciones con metadatos mínimos, sin contraseñas, PIN, cookies, tokens ni payloads privados.

Sentry: PII desactivada, filtrado before_send, contexto mínimo, DSN por entorno y local desactivado salvo prueba explícita. No enviar importes/conceptos financieros, correos originales o notas de entrenamiento. Verificar con datos sintéticos antes de habilitar envío real.

## Persistencia e integración

Dinero exacto con moneda; cambios financieros atómicos; duplicados de mensajes no duplican efectos. Importadores dry-run, reiniciables y con informes. Borrados y retención explícitos; desinstalar una aplicación no borra sus datos. Backups cifrados y restauración probada.

## Verificación por cambio

Identificar actor, operación, recurso, dueño y datos expuestos. Probar rechazo además de éxito. Para tokens/estados probar caducidad, repetición y transición; para operaciones concurrentes probar el invariante en PostgreSQL. Consultar los riesgos pendientes de STATUS antes de declarar preparado para producción.

Si aparece un secreto real, no reproducirlo en el informe: indicar ubicación y necesidad de rotación sin divulgar el valor. La retirada del historial y la rotación requieren coordinar el entorno afectado.
