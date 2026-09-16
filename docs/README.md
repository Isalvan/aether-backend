# Mapa de documentación

Para retomar: leer [estado](../STATUS.md) y [plan](../PLAN.md). La siguiente tarea es `F0.1`: aislar la base de pruebas. El primer hito de producto es invitación y contraseña; Google viene después, según la preferencia del propietario del 2026-09-16.

| Documento | Responsabilidad |
| --- | --- |
| [README](../README.md) | Entrada y arranque local |
| [PROJECT](../PROJECT.md) | Producto y arquitectura objetivo |
| [AGENTS](../AGENTS.md) | Instrucciones comunes para agentes |
| [CONTRIBUTING](../CONTRIBUTING.md) | Flujo de cambios y entrega |
| [STATUS](../STATUS.md) | Estado observado y evidencia |
| [PLAN](../PLAN.md) | Tareas, dependencias y aceptación |
| [DATABASE](../DATABASE.md) | Esquema actual y diferencias |
| [Diseño de datos](database/database.md) | Modelo futuro detallado y migraciones legacy |
| [Desarrollo](DEVELOPMENT.md) | Entorno y pruebas aisladas |
| [API](API.md) | Contrato y reglas de rutas |
| [Seguridad](SECURITY.md) | Requisitos y comprobaciones |
| [Operación](OPERATIONS.md) | Despliegue y recuperación |
| [Decisiones](decisions/README.md) | Preguntas abiertas y ADR |

## Mantenimiento

Enlazar en lugar de duplicar especificaciones. Usar enlaces relativos, sin rutas personales. Una decisión aceptada actualiza también la especificación afectada. Estado = hechos; plan = trabajo; proyecto = requisitos. Documentar una tarea no la completa.

El diseño de datos conserva detalles aún no implementados. Verificar el comportamiento de los proyectos fuente antes de fijar importadores. No convertir toda la visión en migraciones de una sola vez.
