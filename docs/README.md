# Mapa de documentación

Para retomar: leer [estado](../STATUS.md) y [plan](../PLAN.md). Las fases 0 a 9 están integradas en `main` y el backend está en paridad con Flowt y ZenithFit (MCP incluido). Lo siguiente es probarlo en el equipo del propietario con servicios reales, pasar los frontends al backend e importar los datos de Firebase.

| Documento | Responsabilidad |
| --- | --- |
| [README](../README.md) | Entrada y arranque local |
| [PROJECT](../PROJECT.md) | Producto y arquitectura objetivo |
| [AGENTS](../AGENTS.md) | Instrucciones comunes para agentes |
| [CONTRIBUTING](../CONTRIBUTING.md) | Método de trabajo y flujo de entrega |
| [STATUS](../STATUS.md) | Estado observado y evidencia |
| [PLAN](../PLAN.md) | Fases, dependencias y criterios de aceptación |
| [DATABASE](../DATABASE.md) | Esquema actual y diferencias |
| [Diseño de datos](database/database.md) | Modelo futuro detallado y notas legacy (diseño; no editar) |
| [Desarrollo](DEVELOPMENT.md) | Entorno y persistencia aislada de pruebas |
| [API](API.md) | Contrato y reglas de rutas |
| [Cuadro del Hub](ecosistema/cuadro-del-hub.md) | Contrato de `hub_card_url` y lo que enseña cada app |
| [Seguridad](SECURITY.md) | Requisitos y comprobaciones |
| [Operación](OPERATIONS.md) | Despliegue y recuperación (Fase 6) |
| [Decisiones](decisions/README.md) | Preguntas abiertas y registro ADR |

## Mantenimiento

Enlazar en lugar de duplicar especificaciones. Usar enlaces relativos, sin rutas personales. Una decisión aceptada actualiza también la especificación afectada. Estado = hechos verificados; plan = trabajo por fases; proyecto = requisitos de producto. Documentar una tarea no la completa.

El diseño de datos conserva detalles aún no implementados. Verificar el comportamiento de los proyectos fuente antes de fijar importadores. No convertir toda la visión en migraciones de una sola vez.
- [Flowt: inventario de la aplicación actual y diferencias con el diseño](flowt/inventario-legacy.md)
- [Flowt: guía de importación repetible desde Firebase](flowt/importacion.md)
- [Flowt: guía de correos bancarios (Gmail e IA)](flowt/correos-bancarios.md)
- [Flowt: tickets y reparto entre personas](flowt/tickets.md)
- [Zenith: inventario de la aplicación actual y diferencias con el diseño](zenith/inventario-legacy.md)
- [Zenith: guía de importación repetible](zenith/importacion.md)
- [Servidores MCP de Flowt y Zenith](mcp.md)
