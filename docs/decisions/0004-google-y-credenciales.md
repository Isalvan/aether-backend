# ADR-0004: Google OAuth, credenciales y sesiones

- Estado: aceptada
- Fecha: 2026-10-12
- Alcance: Platform/Identity, autenticación federada, gestión de contraseñas y sesiones
- Origen: Fase 4 — Google y contraseña (issue #18, rama `feat/18/fase-4-google-y-contrasena`)
- Autoridad: decisión del coordinador dentro del alcance aprobado por el propietario para la Fase 4

## Contexto

La Fase 4 introduce la autenticación federada con Google OAuth (`laravel/socialite`), la gestión y cambio de contraseñas locales, el restablecimiento de contraseñas de un solo uso y la revocación de sesiones concurrentes. Es necesario definir un contrato seguro que prevenga el secuestro de cuentas, la enumeración de usuarios y el bloqueo de acceso, manteniendo la política de registro cerrado mediante invitación y respetando la decisión previa de no enviar correos automáticos en esta fase (ADR-0001).

## Alternativas

1. **Identificador federado y vinculación**:
   - *Alternativa A*: Identificar la cuenta por el correo electrónico devuelto por Google y vincular automáticamente cuentas existentes cuando coincida la dirección. Descartada: permite ataques de secuestro de cuenta (*account takeover*) y asume que el correo en el proveedor es inmutable o verificado.
   - *Alternativa B*: Identificar externamente al usuario de forma unívoca por el claim inmutable `sub` (`provider_subject`), nunca por el correo. Prohibir la vinculación automática por mera coincidencia de correo. Aceptada.

2. **Verificación de correo en el proveedor**:
   - *Alternativa A*: Aceptar cualquier correo devuelto por el flujo OAuth de Google. Descartada: cuentas de Google con correos no verificados podrían suplantar dominios o direcciones ajenas.
   - *Alternativa B*: Exigir de forma obligatoria que el correo reportado por Google esté marcado como verificado (`email_verified = true`). En caso contrario, abortar con error `code=email_not_verified`. Aceptada.

3. **Admisión y registro cerrado con Google**:
   - *Alternativa A*: Permitir el registro libre de cualquier usuario que complete el flujo OAuth con Google. Descartada: vulnera el principio de admisión cerrada mediante invitación de la plataforma (`PROJECT.md` y ADR-0001).
   - *Alternativa B*: El registro con Google (`intent=register`) exige obligatoriamente un token de invitación válido para la dirección de correo devuelta por Google. La creación de la cuenta (activa, rol `user`, sin contraseña) y el consumo de la invitación ocurren atómicamente en una única transacción de base de datos. Aceptada.

4. **Vinculación de identidades y correspondencia de correos**:
   - *Alternativa A*: Exigir que el correo de la cuenta de Google coincida exactamente con el correo de la cuenta local de Aether para permitir su vinculación. Descartada: restringe casos legítimos donde el usuario utiliza una cuenta de Google con un alias o dominio personal distinto a su correo corporativo o principal registrado en Aether.
   - *Alternativa B*: Permitir la vinculación explícita (`intent=link`) desde una sesión autenticada con cualquier cuenta de Google con correo verificado, sin requerir coincidencia de direcciones, asociando el `sub` a la cuenta activa actual siempre que no esté previamente vinculado a otra cuenta. Aceptada.

5. **Desvinculación de proveedores externos y prevención de bloqueo**:
   - *Alternativa A*: Permitir la desvinculación incondicional de Google en cualquier circunstancia. Descartada: si una cuenta fue creada mediante Google y no ha establecido una contraseña local, desvincular Google dejaría la cuenta sin ningún mecanismo de acceso.
   - *Alternativa B*: Prohibir la desvinculación de Google si la cuenta no cuenta con una contraseña establecida (`has_password = false`), respondiendo HTTP 409 Conflict. Aceptada.

6. **Prevención de enumeración de identidades**:
   - *Alternativa A*: Devolver mensajes detallados que diferencien si un correo no existe, si no tiene cuenta de Google vinculada o si la cuenta está inactiva. Descartada: fuga de información que permite enumerar usuarios del sistema.
   - *Alternativa B*: Emitir códigos de error uniformes y genéricos (`code=not_allowed` tanto si no existe la cuenta como si no está activa o no está vinculada; mensaje genérico en `token` en el restablecimiento público de contraseña). Aceptada.

7. **Restablecimiento de contraseña sin pasarela saliente de correo**:
   - *Alternativa A*: Enviar correos automáticos SMTP con enlaces mágicos o tokens. Descartada: ADR-0001 excluyó el envío de correos salientes en las fases iniciales y la infraestructura no está configurada para tráfico de producción.
   - *Alternativa B*: Emisión administrativa explícita (`POST /api/v1/admin/users/{user}/password-reset`): un administrador emite un token de un solo uso (almacenando solo su hash en `password_reset_tokens`) con caducidad temporal (`password_reset_ttl_minutes`), y lo entrega al usuario por un canal seguro alternativo. El usuario lo consume en `POST /api/v1/auth/password/reset` sin sesión previa. Aceptada (complementa ADR-0001).

8. **Revocación de sesiones concurrentes**:
   - *Alternativa A*: Mantener vivas las sesiones en otros navegadores o dispositivos al cambiar o restablecer la contraseña. Descartada: si una contraseña se cambia por compromiso de seguridad, las sesiones comprometidas seguirían activas.
   - *Alternativa B*: Incrementar `session_version` en base de datos al cambiar o restablecer la contraseña. Al cambiar la contraseña desde "Mi cuenta" o revocar otras sesiones, solo permanece activa la sesión actual; al restablecer la contraseña mediante token de administrador, se cierran todas las sesiones. Aceptada.

## Decisión

1. **Identidad por `sub` y nunca por correo**: La identidad externa se mapea exclusivamente mediante el claim inmutable `sub` (`provider_subject`) del proveedor, nunca por la dirección de correo electrónico.
2. **Sin vinculación automática por coincidencia de correo**: Nunca se vincula una identidad de Google de forma automática por coincidencia de correo. La vinculación requiere una acción explícita.
3. **Registro con Google solo con invitación válida**: El registro federado (`intent=register`) requiere un token de invitación válido para el correo de Google, consumiendo la invitación y creando la cuenta de forma atómica.
4. **Correo de Google verificado obligatorio**: Se rechaza cualquier intento de autenticación, registro o vinculación si el claim `email_verified` de Google no es verdadero (`code=email_not_verified`).
5. **Vinculación explícita sin exigir el mismo correo**: La vinculación (`intent=link`) se ejecuta únicamente desde una sesión activa de un usuario autenticado y no exige que el correo de Google coincida con el correo de la cuenta local.
6. **Protección frente a bloqueo de cuenta**: No se permite desvincular Google de una cuenta que no tenga contraseña local configurada (responde HTTP 409 Conflict).
7. **Códigos de error genéricos contra enumeración**: Las respuestas y redirecciones de error utilizan códigos y mensajes genéricos (`code=not_allowed`, error genérico en campo `token`) que impiden deducir la existencia o estado de las cuentas.
8. **Restablecimiento de contraseña emitido por administrador con token de un solo uso**: Al no disponer de pasarela saliente de correo (ADR-0001), los restablecimientos son generados por un administrador con privilegios (`POST /api/v1/admin/users/{user}/password-reset`), guardando solo el hash en `password_reset_tokens` con tiempo de validez limitado (`password_reset_ttl_minutes`).
9. **Cierre de sesiones al cambiar o restablecer contraseñas**: Modificar la contraseña desde la cuenta o restablecerla mediante token invalida las demás sesiones abiertas incrementando `session_version`.

## Consecuencias

- Las cuentas creadas con Google no tienen contraseña inicial (`password` nula, `has_password: false`) y pueden establecer una en cualquier momento sin necesidad de proporcionar una contraseña previa.
- Las cuentas con contraseña pueden vincular su identidad de Google y utilizar indistintamente ambos métodos de autenticación.
- Se mantiene el principio de admisión cerrada de la plataforma frente a accesos no autorizados mediante proveedores federados.
- Se garantiza la seguridad de las sesiones activas ante cambios de credenciales.
- La auditoría registra los eventos relevantes (`identity.google.linked`, `identity.google.unlinked`, `identity.user.registered_with_google`, `identity.user.password_changed`, `identity.user.password_set`, `identity.user.sessions_revoked`, `identity.user.password_reset_issued`, `identity.user.password_reset_completed`) sin filtrar secretos, tokens ni datos personales en los metadatos.

## Verificación y documentación

- Pruebas en Pest para los endpoints de Google OAuth, identidades de cuenta, cambio de contraseña, restablecimiento administrativo y sesiones.
- Especificación OpenAPI documentada para todos los nuevos endpoints.
- Documentos actualizados: `DATABASE.md`, `docs/API.md`, `docs/SECURITY.md`, `docs/DEVELOPMENT.md`, `docs/decisions/README.md`, `PLAN.md`.
