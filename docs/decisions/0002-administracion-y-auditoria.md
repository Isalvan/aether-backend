# ADR-0002: Decisiones de administración, autorización y auditoría

- Estado: aceptada
- Fecha: 2026-10-12
- Alcance: Platform/Identity, Platform/Audit y API de administración
- Origen: Fase 2 — Administración (issue #14)
- Autoridad: decisión del coordinador del proyecto dentro del alcance aprobado por el propietario para la Fase 2

## Contexto

La Fase 2 implementa las capacidades administrativas del núcleo de identidad y auditoría de `aether-backend`. Era necesario definir el mecanismo de arranque del primer administrador sin recurrir a credenciales predeterminadas o identidades personales fijadas en el código, la política de estados ante restauración de cuentas eliminadas, la protección frente a la pérdida total de privilegios de gestión, la inmutabilidad y privacidad del registro de auditoría, y la delimitación de permisos entre el rol de administración y los datos privados de otros módulos.

## Alternativas

1. **Bootstrap del primer administrador**:
   - *Alternativa A*: Crear semillas (seeders) o migraciones con correos y contraseñas prefijadas en el repositorio. Descartada por riesgo de seguridad y exposición de datos personales o credenciales fijas.
   - *Alternativa B*: Un comando Artisan de concesión de rol (`aether:admin:grant`) que opere sobre una cuenta existente y activa, combinándose con el flujo normal de invitación (`aether:invite`) y registro. Aceptada.

2. **Estado tras restauración de cuentas**:
   - *Alternativa A*: Mantener el comportamiento anterior donde la restauración devolvía la cuenta a estado `active`. Descartada porque reactivaba inmediatamente credenciales y accesos sin revisión de seguridad administrativa previa.
   - *Alternativa B*: Restaurar la cuenta eliminada en estado `disabled`, exigiendo una habilitación administrativa explícita antes de permitir nuevos inicios de sesión. Aceptada.

3. **Protección del último administrador**:
   - *Alternativa A*: Permitir degradar o deshabilitar cualquier cuenta sin comprobaciones de inventario administrativo. Descartada por riesgo de bloqueo irreversible del sistema (lockout).
   - *Alternativa B*: Impedir en API y consola cualquier operación que reduzca el recuento de administradores activos y no eliminados a cero, respondiendo conflicto 409 o error en CLI. Aceptada.

4. **Registro de auditoría**:
   - *Alternativa A*: Registro mutable o tablas de log asíncronas sin transacción compartida. Descartada por riesgo de desincronización entre cambios de estado y trazas de auditoría.
   - *Alternativa B*: Tabla relacional inmutable `audit_entries` escrita dentro de la misma transacción que el cambio auditado, con sanitización de metadatos (sin secretos ni contraseñas) y actor nulo para operaciones de sistema. Aceptada.

5. **Alcance del rol de administración**:
   - *Alternativa A*: Conceder al rol `admin` permisos transversales de lectura y escritura sobre todas las entidades de negocio (finanzas de Flowt, entrenamientos de Zenith). Descartada por violar el principio de mínimo privilegio y aislamiento de dominio.
   - *Alternativa B*: Limitar el permiso `platform.admin` exclusivamente a las rutas administrativas (`/api/v1/admin`) y a la gestión operativa de cuentas, sin otorgar acceso a datos privados de otros módulos. Aceptada.

## Decisiones

1. **Primer administrador**: No hay cuentas, contraseñas ni correos preconfigurados en el repositorio. El proceso de arranque consiste en generar una invitación por consola (`aether:invite`), completar el registro estándar de usuario y conceder el rol con `aether:admin:grant`. El comando no crea cuentas de la nada ni maneja contraseñas.
2. **Restauración de cuentas en estado deshabilitado**: La restauración de una cuenta eliminada (`POST /api/v1/admin/users/{user}/restore`) la sitúa en estado `disabled` e incrementa su versión de sesión. Debe ser habilitada explícitamente (`PATCH /api/v1/admin/users/{user}/status`) antes de permitir el acceso. Sustituye la política anterior que devolvía la cuenta a `active`. Si el correo ya está ocupado por otra cuenta viva, la restauración es rechazada con HTTP 409.
3. **Protección del último administrador**: Ninguna acción (vía API o comandos Artisan) puede dejar el sistema sin al menos un administrador activo y no eliminado. Toda petición que intente deshabilitar, degradar de rol o eliminar al último administrador devuelve HTTP 409 Conflict o código de fallo en consola, verificando la condición con bloqueo pesimista `FOR UPDATE` en PostgreSQL.
4. **Auditoría inmutable y transaccional**: El registro en `audit_entries` es estrictamente inmutable (las operaciones de actualización y eliminación lanzan excepción). Se escribe en la misma transacción que la mutación auditada; si la auditoría falla, la operación revierte. No se admiten claves sensibles en metadatos (`password`, `token`, `secret`, `cookie`, `authorization`). Un actor nulo (`actor_type: system`) identifica acciones ejecutadas por comandos de consola o procesos internos.
5. **Aislamiento de permisos de administración**: El permiso `platform.admin` cubre exclusivamente las rutas `/api/v1/admin`. Ser administrador global no concede acceso implícito a recursos ni datos privados de Flowt o Zenith.

## Consecuencias

- El arranque del sistema en entornos limpios es determinista y no introduce secretos en el repositorio Git.
- Las cuentas restauradas no pueden iniciar sesión de inmediato, reduciendo el riesgo de accesos no supervisados tras una recuperación de cuenta.
- Se garantiza la gobernanza continua del sistema al imposibilitar situaciones de orfandad administrativa.
- Trazabilidad auditable de todas las operaciones de identidad (`identity.user.*`, `identity.invitation.*`) con actor, objetivo, resultado, dirección IP y contexto higienizado.
- La consulta de auditoría es de solo lectura y no genera eventos recursivos de auditoría.

## Verificación y documentación

- Pruebas en Pest para toda la superficie administrativa (`tests/Feature/Admin/*`), verificando autorización, idempotencia, protección del último administrador y transaccionalidad de auditoría.
- Contrato OpenAPI actualizado con los 11 endpoints administrativos bajo `/api/v1/admin`.
- Documentos afectados: `DATABASE.md`, `docs/API.md`, `docs/SECURITY.md`, `STATUS.md`, `PLAN.md`, `docs/DEVELOPMENT.md`.
