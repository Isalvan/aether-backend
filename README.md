# Aether Backend

Backend central del ecosistema Aether: monolito modular Laravel con Platform, Flowt y Zenith. Actualmente existen fundamentos técnicos, usuarios e invitaciones internas; todavía no hay login ni API de negocio. Consulta el [estado comprobado](STATUS.md).

## Por dónde empezar

- [PLAN.md](PLAN.md): siguiente tarea e hitos con criterios de aceptación.
- [PROJECT.md](PROJECT.md): qué debe ser el producto.
- [AGENTS.md](AGENTS.md): instrucciones para agentes de IA.
- [Documentación](docs/README.md): índice completo.
- [CONTRIBUTING.md](CONTRIBUTING.md): cómo realizar y entregar cambios.

Primer hito confirmado: acceso por invitación y contraseña. Google viene después. Próxima tarea técnica: F0.1, aislar PostgreSQL de pruebas.

## Entorno

El lock fija Laravel 12.64.0 y Docker usa PHP 8.4. Compose define Nginx, PostgreSQL 15.10, Redis 7.4 y RabbitMQ 3.13. Las versiones futuras de PROJECT son objetivos, no el runtime ya instalado.

Se necesitan Git y Docker Desktop con el motor activo. Desde esta carpeta, crear .env a partir de .env.example solo si no existe; revisar valores locales y seguir [DEVELOPMENT.md](docs/DEVELOPMENT.md).

```sh
docker compose up -d --build
docker compose exec app composer install
```

En una instalación nueva sin APP_KEY, generar la clave con Artisan dentro de app. Confirmar la base de destino antes de ejecutar migraciones. No regenerar claves de un entorno existente.

## Comprobar la API

- [Health](http://localhost:8000/api/v1/health)
- [Laravel up](http://localhost:8000/up)
- [Swagger](http://localhost:8000/api/documentation)

Solo son accesibles si el entorno está iniciado. Invitaciones se generan internamente mediante aether:invite; no hay registro HTTP todavía.

## Pruebas

Pest, Larastan y Pint están configurados. **Antes de ejecutar Pest, completar F0.1:** phpunit.xml apunta actualmente a la base de desarrollo por defecto y las pruebas pueden reconstruir tablas. Procedimiento y comandos en [DEVELOPMENT.md](docs/DEVELOPMENT.md).

## Producción

El Compose actual es local. El despliegue requiere configuración y comprobaciones de [OPERATIONS.md](docs/OPERATIONS.md). No publicar directamente los servicios de datos.
