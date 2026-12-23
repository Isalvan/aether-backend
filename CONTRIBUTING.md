# Desarrollo y entrega

## Método de trabajo por fases (acordado el 2026-10-12)

> Las fases terminaron. Desde el 2026-11-28 se trabaja con una rama por PR, sin esperar a la siguiente fase; ver «Lo vigente» en [AGENTS.md](AGENTS.md). Se conserva el formato de entrega.

- Se avanza una fase cada vez; no se inicia la siguiente sin el visto bueno explícito del propietario.
- Cada fase tiene su issue asociada, su rama de trabajo `<tipo>/<issue>/<descripcion_corta>` y termina en un Pull Request hacia `main`.
- El PR de una fase se fusiona al comenzar la siguiente; la nueva rama parte siempre de `main` actualizado (`git pull`).
- Cada entrega se comunica con un formato fijo:
  1. Qué se ha añadido.
  2. URL para probarlo.
  3. Pasos concretos para probarlo.
  4. Qué queda fuera o sin verificar.

## Flujo de trabajo en Git

1. Identificar la fase activa en el [plan](PLAN.md) y sus criterios de aceptación.
2. Revisar estado y diff previo; preservar cambios existentes sin arrastrar trabajo ajeno.
3. Para trabajo en GitHub: issue asociada y rama `<tipo>/<numero_issue>/<descripcion_corta>` (tipos: `feat`, `fix`, `docs`, `refactor`, `test`, `chore`). No inventar números de issue.
4. Trabajo local autorizado sin issue: documentar alcance y usar rama descriptiva si hace falta aislamiento.
5. Mensajes de commit: `<tipo>: #<issue> - <Descripción en español>`; sin issue: `<tipo>: <Descripción en español>`.
6. Preparar Pull Request hacia `main` al completar los criterios de la fase: incluir resultado, pruebas ejecutadas, limitaciones e issue relacionada. Comprobar integración antes de declararla.

## Convenciones

Código y tablas en inglés; documentación y explicaciones en español. Mantener estilos existentes. Modelos, acciones, enums y controladores dentro del módulo propietario (`src/Platform`, `src/Flowt`, `src/Zenith`). Las migraciones viven en `database/migrations`; no trasladarlas por estética.

Validación HTTP, controladores pequeños, autorización en servidor y transacciones para invariantes. Dependencias nuevas con justificación concreta. Evitar interfaces vacías o que solo envuelvan Eloquent sin aportar un límite útil.

## Entrega y verificación

- Comportamiento: pruebas positivas, negativas y permisos; aislamiento estricto para datos personales.
- Persistencia: base PostgreSQL aislada (`aether_backend_testing`), restricciones de integridad y reversión documentada.
- Calidad PHP: Pest, Pint (`--test`) y Larastan nivel 5 (`--memory-limit=512M`) según [desarrollo](docs/DEVELOPMENT.md).
- API: contrato OpenAPI y Swagger UI sincronizados con las rutas implementadas.
- Documentación: coherencia de enlaces relativos y actualización oportuna de [STATUS.md](STATUS.md) y [PLAN.md](PLAN.md).
- Seguridad: cumplimiento de requisitos de [seguridad](docs/SECURITY.md) aplicables al cambio.
- Contexto: distinguir implementado, verificado e integrado (nada está integrado en `main` hasta la fusión efectiva del PR).

Un diff puede entregarse con comprobaciones pendientes o bloqueadas, pero debe indicarse con total transparencia. Documentar un requisito no equivale a darlo por implementado.
