# Instrucciones para agentes de IA

Aplican a todo `aether-backend`. Las instrucciones explícitas del propietario para la tarea tienen prioridad. Este repositorio no autoriza cambios en los frontends vecinos.

## Lectura y fuentes de verdad

Antes de modificar, leer [PROJECT.md](PROJECT.md), [STATUS.md](STATUS.md), [PLAN.md](PLAN.md) y [CONTRIBUTING.md](CONTRIBUTING.md). El índice de referencias está en [docs/README.md](docs/README.md).

- `PROJECT.md`: producto y arquitectura objetivo.
- `STATUS.md`: fotografía fechada; comprobar que sigue vigente.
- `PLAN.md`: orden, dependencias y criterios de aceptación.
- Código, migraciones y configuración: implementación real; no prueban que funcione en ejecución.
- `DATABASE.md`: esquema implementado y diferencias con el diseño futuro.
- `docs/decisions/README.md`: decisiones abiertas. Una propuesta no equivale a una aprobación.

Si las fuentes discrepan, registrar la diferencia. No cambiar silenciosamente el producto para acomodar el código ni dar por implementado lo que solo aparece en un diseño.

## Forma de trabajar

1. Revisar rama, diff, archivos no seguidos e instrucciones adicionales aplicables. Preservar cambios ajenos.
2. Identificar tarea, módulo propietario y criterio de aceptación. Trabajar en una unidad pequeña del plan.
3. Investigar el código antes de añadir clases, dependencias o abstracciones.
4. Seguir [CONTRIBUTING.md](CONTRIBUTING.md). Una issue ausente no bloquea trabajo local autorizado. No inventar números ni abrir comunicaciones externas sin autorización.
5. Ejecutar PHP, Composer y Artisan en el contenedor `app`.
6. Antes de pruebas de persistencia, comprobar aislamiento según [DEVELOPMENT.md](docs/DEVELOPMENT.md). Nunca ejecutar `RefreshDatabase` contra datos de desarrollo o producción.
7. Verificar proporcionalmente al riesgo y actualizar la documentación afectada.
8. Entregar resumen, comprobaciones, limitaciones y siguiente tarea concreta.

No iniciar automáticamente otra fase, desplegar, migrar datos reales, hacer push o integrar ramas por completar una tarea local.

## Límites técnicos

- Platform contiene identidad y servicios comunes. Flowt y Zenith conservan sus reglas y datos; no acceden directamente entre sí.
- Usar Laravel y `src/`; no crear capas vacías ni interfaces sin consumidor real.
- Controladores pequeños, validación y autorización explícitas; acciones para casos de uso y transacciones.
- El usuario autenticado determina el propietario. Probar que A no accede a recursos de B.
- Ser admin no concede acceso general a finanzas o entrenamientos ajenos.
- UUIDv7 para entidades de dominio; dinero exacto con moneda; instantes UTC y zona local explícita cuando corresponda.
- No modificar migraciones desplegadas. Averiguar el estado del entorno antes de proponer cambios históricos.
- No incluir secretos, tokens, correos bancarios ni datos reales en código, docs, fixtures o salidas.
- Actualizar OpenAPI al cambiar rutas; no presentar endpoints futuros como disponibles.
- Un paquete instalado no acredita que Sanctum, Sentry o RabbitMQ estén operativos.

## Mantenimiento del contexto

Actualizar `STATUS.md` con fecha, evidencia y resultados cuando cambie el código. Actualizar `PLAN.md` al cerrar tareas. Cambios de producto a `PROJECT.md`; decisiones relevantes con la plantilla ADR. `GEMINI.md` y `CLAUDE.md` remiten aquí sin duplicar reglas.

No utilizar porcentajes sin base medible. Distinguir diseñado, implementado, verificado e integrado. Resultados antiguos no certifican un nuevo diff.
