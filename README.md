# Aether Backend

Backend central del ecosistema Aether: un monolito modular en Laravel que sustituye a Firebase y a los Workers de Cloudflare de **Flowt** (finanzas) y **ZenithFit** (entrenamiento), con una plataforma común de cuentas, aplicaciones, eventos y notificaciones.

**Estado (2026-12-19):** el backend está completo y en paridad con las apps actuales. Corre en un VPS (`api.aetherhub.es`) y cada commit de `main` con la CI en verde se despliega solo ([deploy/vps/README.md](deploy/vps/README.md)). Detalle comprobado en [STATUS.md](STATUS.md).

## Logros

**Plataforma**
- Cuentas con invitación, contraseña, Google (web, reautenticación y acceso nativo con ID token), sesiones revocables, roles y auditoría inmutable.
- Catálogo de aplicaciones con acceso por usuario, perfil y preferencias.
- Eventos de integración con bandeja de salida y RabbitMQ (reintentos y cola de fallos), notificaciones internas, avisos push por FCM y tiempo real con Reverb.
- Consola de pruebas en `/console` para usarlo todo sin frontend.

**Flowt**
- Carteras (huchas), categorías, movimientos con asientos inmutables, bancos, suscripciones con bajas programadas, traspasos, préstamos entre carteras y retirada de efectivo.
- Lector de correos bancarios idéntico al de Flowt: Gmail de solo lectura, Gemini con la clave de cada cuenta, aviso instantáneo por Pub/Sub y sondeo de respaldo.
- Revisión asistida como el `ReviewService` del Worker: cola, propuestas, historial, reversión, preguntas y reglas categoría → cartera.
- Tickets y reparto (escaneo con Gemini, reparto exacto, Bizum de vuelta) y carpeta de la Renta con informe anual.
- Importador repetible desde Firestore.

**Zenith**
- Entrenos (con fusión atómica), cardio, rutinas, ejercicios propios, plan semanal con descargas y cambios diferidos, plantillas, peso corporal, marcas personales, racha, estadísticas y logros.
- Cumplimiento semanal, recordatorios y notificaciones Web Push propias (VAPID) con aviso de fin de descanso.
- Importador repetible desde Firestore.

**Ecosistema**
- Multas de Zenith cobradas en Flowt, idénticas a las del worker antiguo, con aviso previo e importación del historial.
- Servidores MCP `/mcp/flowt` y `/mcp/zenith` con exactamente las mismas herramientas que los Workers (46 y 32), por token personal o por OAuth 2.1 para ChatGPT y otros conectores remotos.

**Calidad**
- Pest (más de 2.600 pruebas), Larastan nivel 5 y Pint en CI; base de pruebas aislada.
- `compose.prod.yml` con Caddy, copias cifradas con `age` y restauración ensayada.

## Arrancar en local (PC)

Hace falta Git y Docker Desktop con el motor en marcha.

```sh
git pull
cp .env.example .env            # solo si no existe .env
docker compose build app        # tras cambios en la imagen
docker compose up -d
docker compose exec app composer install
docker compose exec app php artisan key:generate   # solo en una instalación nueva sin APP_KEY
docker compose exec app php artisan migrate        # comprobar antes la base de destino
```

En `.env` debe haber **un único** `REDIS_HOST=redis` (si aparece dos veces, el health da 503). No regenerar `APP_KEY` en un entorno con datos.

Primera cuenta:

```sh
docker compose exec app php artisan aether:invite tu@correo
# registrarse en http://localhost:8000/console con el token
docker compose exec app php artisan aether:admin:grant tu@correo
```

Después, en la consola (Admin · Aplicaciones), dar de alta y activar `flowt` y `zenith`.

Comprobar:

- [Health](http://localhost:8000/api/v1/health): 200 con PostgreSQL, Redis y RabbitMQ en `ok`.
- [Swagger UI](http://localhost:8000/api/documentation) con el contrato de la API.
- [Consola de pruebas](http://localhost:8000/console) (`AETHER_DEV_CONSOLE=true`).

### Servicios de Docker Compose

| Servicio | Qué hace |
| --- | --- |
| `app`, `web` | PHP-FPM y Nginx en `localhost:8000` |
| `postgres`, `redis`, `rabbitmq` | Datos, caché y sesiones, broker de eventos |
| `outbox`, `consumers` | Publican y consumen los eventos de integración |
| `scheduler` | Tareas programadas (correos, suscripciones, Renta, cumplimiento, recordatorios, limpieza) |
| `mail-listener` | Aviso instantáneo de Gmail por Pub/Sub |
| `push-alarms` | Avisos de fin de descanso de Zenith |
| `reverb` | Tiempo real (websockets en `localhost:6001`) |

## Variables de `.env`

`.env.example` trae valores válidos para desarrollo. Estas son las que hay que rellenar a mano según lo que se quiera usar:

| Variable | Para qué |
| --- | --- |
| `GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET`, `GOOGLE_REDIRECT_URI` | Inicio de sesión con Google y conexión de Gmail |
| `AETHER_GOOGLE_RETURN_URLS` | Frontends a los que se vuelve tras entrar con Google (URLs exactas, separadas por comas) |
| `GOOGLE_ID_TOKEN_AUDIENCES` | Otros clientes OAuth cuyos ID tokens se aceptan desde las apps nativas |
| `AETHER_MCP_FLOWT_CONSENT_URL` | Pantalla de consentimiento OAuth del MCP de Flowt (p. ej. `https://flowt…/conectar`) |
| `AETHER_MCP_ZENITH_CONSENT_URL` | Pantalla de consentimiento OAuth del MCP de Zenith (p. ej. `https://zenith…/mcp-authorize`) |
| `ZENITH_VAPID_PUBLIC_KEY`, `ZENITH_VAPID_PRIVATE_KEY`, `ZENITH_VAPID_SUBJECT` | Web Push de Zenith. Deben ser **las mismas claves del Worker** para que sigan valiendo las suscripciones actuales. La privada nunca en Git |
| `FCM_CREDENTIALS` | Ruta al JSON de la cuenta de servicio de Firebase para avisos push en móvil (vacío = sin avisos) |
| `FLOWT_GMAIL_PUBSUB_TOPIC`, `FLOWT_GMAIL_PUBSUB_SUBSCRIPTION`, `FLOWT_GMAIL_PUBSUB_CREDENTIALS` | Aviso instantáneo de Gmail (vacíos = solo sondeo cada 5 minutos) |
| `SANCTUM_STATEFUL_DOMAINS`, `CORS_ALLOWED_ORIGINS` | Añadir aquí el origen de cada frontend local (p. ej. `localhost:5174` para Zenith) |

Las claves de Gemini no van en `.env`: cada cuenta guarda la suya, cifrada, en los ajustes de correo de Flowt. Guía de Google Cloud en [docs/flowt/correos-bancarios.md](docs/flowt/correos-bancarios.md).

## Conectar un cliente MCP

```sh
docker compose exec app php artisan aether:mcp:token tu@correo flowt --write --name="Claude Code"
claude mcp add --transport http aether-flowt http://localhost:8000/mcp/flowt --header "Authorization: Bearer <token>"
```

Igual con `zenith`. OAuth para ChatGPT necesita URL pública y las variables de consentimiento: ver [docs/mcp.md](docs/mcp.md).

## Importar datos reales

Se hace completa y al final, cuando todo esté probado. Siempre primero con `--dry-run`:

```sh
docker compose exec app php artisan flowt:import <export.json> --user=<correo> --dry-run
docker compose exec app php artisan zenith:import <export.json> --user=<correo> --dry-run
docker compose exec app php artisan automation:penalties:import-history <export.json> --user=<correo> --activate
```

Detalle en [docs/flowt/importacion.md](docs/flowt/importacion.md) y [docs/zenith/importacion.md](docs/zenith/importacion.md).

## Pruebas y calidad

```sh
docker compose exec app ./vendor/bin/pest --parallel
docker compose exec app ./vendor/bin/phpstan analyse --memory-limit=512M
docker compose exec app ./vendor/bin/pint --test
```

Las pruebas usan la base aislada `aether_backend_testing`, protegida por `tests/bootstrap.php`. Más en [docs/DEVELOPMENT.md](docs/DEVELOPMENT.md).

## Lo que falta

- Terminar de pasar los frontends de Flowt y Zenith al backend (ramas de migración en sus repositorios).
- Importar los datos reales de Firebase y retirar el worker antiguo de multas.

## Documentación

- [STATUS.md](STATUS.md): estado comprobado y riesgos.
- [PLAN.md](PLAN.md): fases e hitos.
- [PROJECT.md](PROJECT.md): visión y arquitectura.
- [docs/README.md](docs/README.md): índice de especificaciones.
- [AGENTS.md](AGENTS.md) y [CONTRIBUTING.md](CONTRIBUTING.md): cómo se trabaja en el repositorio.

## Licencia

[MIT](LICENSE). Es un proyecto personal: el código es público, pero las instancias desplegadas son privadas y por invitación. Para avisar de un fallo de seguridad, ver [SECURITY.md](SECURITY.md).
