# Desarrollo y entrega

## Flujo

1. Identificar tarea del [plan](PLAN.md) o problema y criterio de aceptación.
2. Revisar estado/diff; preservar cambios existentes. No cambiar de rama arrastrando trabajo ajeno.
3. Para trabajo en GitHub: issue y rama `<tipo>/<numero_issue>/<descripcion_corta>`; tipos feat, fix, docs, refactor, test, chore.
4. Trabajo local autorizado sin issue: documentar alcance y usar rama descriptiva si hace falta aislamiento. No inventar números ni abrir una issue como efecto secundario obligatorio.
5. Commits cuando formen parte de la tarea: `<tipo>: #<issue> - <Descripción en español>`; sin issue: `<tipo>: <Descripción en español>`.
6. Preparar PR hacia main cuando el flujo autorizado lo incluya: resultado, pruebas, límites e issue relacionada. Comprobar integración antes de declararla.

## Convenciones

Código/tablas en inglés; documentación y explicación en español. Mantener estilos existentes. Modelos, acciones, enums y controladores dentro del módulo propietario. Las migraciones actuales viven en `database/migrations`; no trasladarlas por estética.

Validación HTTP, controladores pequeños, autorización en servidor y transacciones para invariantes. Dependencias nuevas con necesidad concreta. Evitar interfaces que solo envuelvan Eloquent sin aportar un límite útil.

## Entrega

- Comportamiento: pruebas positivas, negativas y permisos; aislamiento para datos personales.
- Persistencia: PostgreSQL aislado, restricciones y rollback o avance documentados.
- PHP: Pint y Larastan según [desarrollo](docs/DEVELOPMENT.md).
- API: contrato actualizado y contraste de rutas/respuestas.
- Documentación: enlaces y coherencia; no requiere pruebas destructivas de datos.
- Seguridad: [requisitos](docs/SECURITY.md) aplicables al cambio.
- Contexto: actualizar estado/plan e indicar lo ejecutado y lo no comprobado.

Un diff puede entregarse con comprobaciones bloqueadas, pero no declararse funcionalidad terminada. Documentar un requisito no acredita que esté implementado.
