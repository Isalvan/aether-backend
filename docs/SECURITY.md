# Seguridad del backend

Requisitos derivados de [PROJECT.md](../PROJECT.md). Son criterios de implementación; su presencia aquí no implica que estén completados. Ver [STATUS.md](../STATUS.md).

## Identity y admisión

- Registro cerrado: una identidad de Google tampoco evita la invitación/autorización administrativa.
- Contraseña con hash del framework. Tokens de invitación almacenados como hash, caducidad, uso único y consumo atómico con registro.
- Respuestas públicas sin enumeración de cuentas. Rate limiting en login, registro, invitaciones y recuperación.
- Rotar sesión al autenticar e invalidar al salir. Deshabilitar/borrar una cuenta debe bloquear también sesiones ya abiertas mediante el incremento de `session_version`.
- Restaurar una cuenta eliminada la sitúa en estado `disabled` e invalida sesiones anteriores; requiere habilitación explícita para volver a operar (ADR-0002).
- Verificar explícitamente la identidad externa; no unir cuentas por coincidencia de correo sin un flujo seguro de vinculación.
- Bootstrap del primer administrador sin identidades personales codificadas: flujo explícito mediante invitación (`aether:invite`), registro estándar y concesión de rol (`aether:admin:grant`), sin crear cuentas ni manipular contraseñas por consola (ADR-0002).
- Protección del último administrador: invariante protegido en API y consola mediante bloqueo pesimista en PostgreSQL (`FOR UPDATE`); ninguna operación puede dejar el sistema sin al menos un administrador activo y no eliminado (responde HTTP 409 o fallo en consola).

## Autorización y aislamiento

Obtener propietario desde sesión. Filtrar consultas, autorizar la operación y comprobar referencias hijas. Cubrir con tests A/B, incluyendo listados, recursos individuales, actualizaciones y trabajos en segundo plano. Una aplicación desactivada no debe poder usarse llamando directamente a la API.

Autorización de administración:
- El Gate `platform.admin` exige sesión activa, cuenta activa y rol `admin`. Protege exclusivamente las rutas bajo `/api/v1/admin`.
- Ser administrador gestiona cuentas, invitaciones y operación; no implica lectura ni acceso general a finanzas, correos bancarios o entrenamientos ajenos. Cualquier soporte excepcional requiere diseño explícito, propósito, duración y auditoría (ADR-0002).

## Navegador y red

Cookies de sesión HttpOnly y Secure en producción; CSRF; orígenes CORS explícitos y dominios de confianza controlados. Configurar SameSite según dominios reales. No guardar credenciales duraderas en localStorage. Datos/broker privados; únicamente proxy HTTPS expuesto en producción.

## Secretos y observabilidad

Secretos por entorno, fuera del repositorio. No imprimir `.env` o configuración completa.

Política de auditoría (ADR-0002):
- Registro relacional e inmutable en `audit_entries`, escrito dentro de la misma transacción de base de datos que el cambio auditado; si la inserción de auditoría falla, la operación completa revierte (`rollback`).
- Inmutabilidad estricta: las entradas son de solo inserción; actualización y borrado bloqueados por el modelo (`LogicException`).
- Metadatos higienizados: validación estricta en servidor que rechaza metadatos con claves coincidentes con `password`, `token`, `secret`, `cookie` o `authorization`. Nunca se almacenan contraseñas, tokens de invitación ni datos personales en los metadatos.
- Atribución de autoría: actor nulo con `actor_type: system` para acciones originadas en consola Artisan o procesos de sistema. Las consultas de auditoría son de solo lectura y no generan nuevas entradas de auditoría.

Sentry: PII desactivada, filtrado before_send, contexto mínimo, DSN por entorno y local desactivado salvo prueba explícita. No enviar importes/conceptos financieros, correos originales o notas de entrenamiento. Verificar con datos sintéticos antes de habilitar envío real.

## Persistencia e integración

Dinero exacto con moneda; cambios financieros atómicos; duplicados de mensajes no duplican efectos. Importadores dry-run, reiniciables y con informes. Borrados y retención explícitos; desinstalar una aplicación no borra sus datos. Backups cifrados y restauración probada.

## Verificación por cambio

Identificar actor, operación, recurso, dueño y datos expuestos. Probar rechazo además de éxito. Para tokens/estados probar caducidad, repetición y transición; para operaciones concurrentes probar el invariante en PostgreSQL. Consultar los riesgos pendientes de STATUS antes de declarar preparado para producción.

Si aparece un secreto real, no reproducirlo en el informe: indicar ubicación y necesidad de rotación sin divulgar el valor. La retirada del historial y la rotación requieren coordinar el entorno afectado.
