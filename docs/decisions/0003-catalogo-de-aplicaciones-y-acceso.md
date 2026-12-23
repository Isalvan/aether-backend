# ADR-0003: Catálogo de aplicaciones, acceso por usuario y consola de pruebas

- Estado: aceptada
- Fecha: 2026-10-12
- Alcance: Platform/Applications, Platform/Access, rutas API y consola de desarrollo
- Origen: Fase 3 — Aplicaciones (issue #16, rama `feat/16/fase-3-aplicaciones`)
- Autoridad: decisión del coordinador dentro del alcance aprobado por el propietario para la Fase 3

> **Cambio del propietario, 2026-12-23.** Una cuenta de Aether entra en todas las aplicaciones, salvo en las que el administrador le quite en el Hub; ninguna aplicación restringe usuarios por su cuenta. Las aplicaciones nacen `everyone`, no hace falta activarlas y retirar una concesión la bloquea para esa cuenta (`user_applications.blocked_at`). Sustituye los puntos 2 y 4 de la decisión y la parte de concesiones del 5. Las reglas AETHER-ACCESO-1 a 5 están en `tests/Feature/Applications/AccountAccessTest.php`.

## Contexto

La Fase 3 introduce el catálogo de aplicaciones de `aether-backend` y la gestión del acceso y activación de cada aplicación por usuario. Resulta necesario establecer un contrato formal para el ciclo de vida de las aplicaciones (`applications`), la relación de activación y concesión por usuario (`user_applications`), el mecanismo de protección que usarán los módulos de negocio satélite (Flowt y Zenith), y una vía de comprobación manual que permita verificar los flujos completos sin depender de la existencia de interfaces de usuario externas terminadas (CRM o portales clientes).

## Alternativas

1. **Ciclo de vida y visibilidad de aplicaciones**:
   - *Alternativa A*: Estados binarios globales (habilitada/deshabilitada) y visibilidad pública indiscriminada de todas las aplicaciones. Descartada: impide el desarrollo y ensayo de nuevas aplicaciones sin exponerlas al conjunto de usuarios.
   - *Alternativa B*: Tres estados de aplicación (`active`, `development`, `disabled`) combinados con dos niveles de disponibilidad (`everyone`, `restricted`), donde las aplicaciones en desarrollo (`development`) solo son visibles y accesibles para usuarios con concesión explícita (`granted_at`). Aceptada.

2. **Detección y enumeración de aplicaciones no disponibles**:
   - *Alternativa A*: Mostrar en el listado de usuario las aplicaciones restringidas sin concesión indicando un estado bloqueado, o responder HTTP 403 Forbidden al consultar o activar aplicaciones fuera del alcance del usuario. Descartada: expone la existencia de aplicaciones internas, en desarrollo o restringidas ante usuarios no autorizados (fuga de información).
   - *Alternativa B*: Responder HTTP 404 Not Found indistinguible ante cualquier intento de consulta, activación o desactivación de una aplicación no disponible para el usuario autenticado, como si dicha aplicación no existiera en el catálogo. Aceptada.

3. **Activación de aplicaciones obligatorias**:
   - *Alternativa A*: Exigir que cada usuario active manualmente las aplicaciones obligatorias, o poblar filas obligatorias para cada usuario mediante triggers o eventos en base de datos. Descartada: sobrecarga de escritura y riesgo de inconsistencias ante nuevas aplicaciones obligatorias añadidas a posteriori.
   - *Alternativa B*: Activación implícita de aplicaciones marcadas con `is_mandatory = true` cuando estén disponibles para el usuario, sin requerir fila previa en `user_applications`, y denegación de su desactivación con HTTP 409 Conflict. Aceptada.

4. **Retirada de accesos y desactivación de aplicaciones**:
   - *Alternativa A*: Borrado físico (`DELETE`) de las filas de `user_applications` o eliminación en cascada de los datos de negocio del usuario en la aplicación afectada. Descartada: viola el principio de persistencia e integridad de datos establecido en `PROJECT.md`, provocando pérdidas de información irrecuperables.
   - *Alternativa B*: Preservar siempre las filas en base de datos; la desactivación o la retirada de una concesión anula la marca temporal correspondiente (`activated_at = null` o `granted_at = null`). Desinstalar o perder acceso a una aplicación no borra sus datos de dominio. Aceptada.

5. **Borrado de aplicaciones en catálogo**:
   - *Alternativa A*: Permitir la eliminación física de aplicaciones (`DELETE /api/v1/admin/applications/{app}`). Descartada: rompería referencias históricas en tablas dependientes, auditoría y relaciones de usuario.
   - *Alternativa B*: Prohibir el borrado de aplicaciones; el catálogo solo permite retirar aplicaciones pasándolas a estado `disabled`. Aceptada.

6. **Privilegios de administradores sobre las aplicaciones**:
   - *Alternativa A*: Otorgar acceso automático e implícito a los administradores a todas las aplicaciones y sus datos funcionales. Descartada: vulnera la separación de dominios y el principio de mínimo privilegio (`PROJECT.md` y ADR-0002).
   - *Alternativa B*: El rol `admin` otorga exclusivamente la gestión del catálogo y la administración de concesiones. Para utilizar una aplicación, el administrador se somete a las mismas reglas de disponibilidad y activación que cualquier usuario común. Aceptada.

7. **Consola de pruebas local**:
   - *Alternativa A*: Depender de Swagger UI como única interfaz de prueba o acelerar la construcción de frontends externos completos antes de estabilizar el backend. Descartada: Swagger dificulta evaluar flujos interactivos de usuario/administrador y los frontends externos están fuera del alcance de este repositorio.
   - *Alternativa B*: Implementar una consola de pruebas local ligera (`resources/console/`) servida exclusivamente bajo entorno `local` o `testing` mediante la variable `AETHER_DEV_CONSOLE=true`. La consola es una herramienta de soporte al desarrollo y verificación, no el CRM definitivo. Aceptada.

## Decisión

1. **Catálogo de aplicaciones (`applications`)**: Se modela con clave inmutable `key` (`^[a-z][a-z0-9-]{1,31}$`), nombre, descripción, URLs de icono y frontend, versión, configuración pública en JSON (`public_config`), estado (`status`: `active`, `development`, `disabled`) y disponibilidad (`availability`: `everyone`, `restricted`). No se permite el borrado físico de aplicaciones; se deshabilitan.
2. **Disponibilidad para un usuario**: Una aplicación está disponible si su estado es `active` y su disponibilidad es `everyone` o cuenta con concesión explícita; o si su estado es `development` y cuenta con concesión explícita. Si el estado es `disabled`, no está disponible para ningún usuario.
3. **Visibilidad segura (HTTP 404)**: Cualquier intento por parte de un usuario de consultar, activar o desactivar una aplicación que no tiene disponible responde HTTP 404 Not Found, impidiendo la enumeración de catálogo restringido o en desarrollo.
4. **Activación de aplicaciones**: Una aplicación está activada si `activated_at` no es nulo o si la aplicación es obligatoria (`is_mandatory = true`) y está disponible para el usuario (activación implícita). Las aplicaciones obligatorias no pueden ser desactivadas (responde HTTP 409 Conflict).
5. **Conservación de datos**: Desactivar una aplicación o retirar una concesión de acceso nunca elimina filas ni datos de negocio: se anula la fecha respectiva (`activated_at = null` o `granted_at = null`).
6. **Aislamiento de administración**: Ser administrador permite gestionar el catálogo (`/api/v1/admin/applications`) y otorgar o revocar concesiones, pero no concede acceso implícito de uso a las aplicaciones.
7. **Middleware de control de acceso (`app.access:{key}`)**: Contrato transversal que valida que el usuario autenticado tiene la aplicación disponible y activada. En caso contrario, responde HTTP 403 Forbidden. Este middleware será la frontera de seguridad que protegerá las rutas de Flowt y Zenith.
8. **Consola de pruebas local**: Se habilita en `http://localhost:8000/console` únicamente si `AETHER_DEV_CONSOLE=true` y el entorno es `local` o `testing`. Se reconoce como una utilidad de desarrollo para verificar entregas y no sustituye al CRM definitivo ni a las aplicaciones cliente.

## Consecuencias

- El catálogo soporta despliegues canarios y pruebas en desarrollo sin filtración de metadatos a usuarios ordinarios.
- Los módulos Flowt y Zenith disponen de un contrato estándar y desacoplado (`app.access:{key}`) para verificar la autorización de acceso del usuario autenticado.
- Se garantiza la persistencia e inviolabilidad de los datos de los usuarios frente a desinstalaciones accidentales o revocaciones temporales de acceso.
- Los desarrolladores y evaluadores pueden probar de extremo a extremo los flujos de identidad, administración, aplicaciones y auditoría mediante una interfaz web local inmediata y sin dependencias externas.

## Verificación y documentación

- Pruebas en Pest para los endpoints de usuario (`/api/v1/applications*`), endpoints de administración (`/api/v1/admin/applications*`) y el middleware `app.access:{key}`.
- Especificación OpenAPI documentada y generada.
- Documentos actualizados: `DATABASE.md`, `docs/API.md`, `docs/SECURITY.md`, `docs/DEVELOPMENT.md`, `README.md`, `PLAN.md`, `docs/decisions/README.md`.
