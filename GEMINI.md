# GEMINI.md - Instrucciones y Referencias del Proyecto AETHER Backend

Bienvenido a la guía rápida de desarrollo para agentes y asistentes de IA trabajando en Aether Backend.

## Índice de Documentación
- **[PROJECT.md](file:///c:/Users/isalvan2/Documents/00_AETHER_HUB/aether-backend/PROJECT.md)**: Especificación técnica maestra, decisiones de arquitectura monolítica modular, estándares de código, seguridad y hoja de ruta.
- **[DATABASE.md](file:///c:/Users/isalvan2/Documents/00_AETHER_HUB/aether-backend/DATABASE.md)**: Estructura de base de datos, convenciones de claves primarias UUIDv7 y asignación de tecnologías de persistencia (PostgreSQL, Redis, RabbitMQ).
- **[README.md](file:///c:/Users/isalvan2/Documents/00_AETHER_HUB/aether-backend/README.md)**: Guía rápida para desarrolladores, despliegue local con Docker, pruebas Pest y análisis estático.

## Reglas de Trabajo para Asistentes y Desarrollo
1. **Flujo Git y Commits**:
   - Todo cambio debe realizarse en una rama basada en issue: `<tipo>/<numero_issue>/<descripcion_corta>`.
   - Los commits deben usar Conventional Commits en español: `<tipo>: #<numero_issue> - <Descripción en español>`.
2. **Ejecución en Docker**:
   - Toda orden de Composer, Artisan o comprobación PHP debe realizarse **dentro del contenedor `app`** (`docker compose exec app ...`).
3. **Control de Calidad**:
   - Pasar los tests con `./vendor/bin/pest`.
   - Ejecutar análisis estático Larastan nivel 5 con `./vendor/bin/phpstan analyse`.
