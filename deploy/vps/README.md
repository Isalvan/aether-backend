# Despliegue automático en el VPS

GitHub Actions publica en el VPS (`aetherhub.es`) sin dar una shell a GitHub:
la llave de despliegue solo puede ejecutar `/opt/aether/vps/deploy-hook`.

| Qué | Cuándo | Cómo |
| --- | --- | --- |
| Backend (`api.aetherhub.es`) | push a `main` con la CI en verde | `.github/workflows/deploy.yml` construye las imágenes → `deploy-hook backend <sha>` (código + `docker save`) → `deploy-backend` |
| Flowt, Zenith, Hub | push a la rama `vps` de cada repo | `site-workflow.yml` (copiado en esa rama) → `deploy-hook site <sitio> <sha>` → `deploy-site` |

Los fronts se publican desde la rama `vps` porque sus cambios del backend viven en
ramas que nunca se fusionan a `main` (las apps de Firebase siguen saliendo de `main`).
Para publicar una rama de trabajo: fusionarla en `vps` y hacer push.

## Backend: qué hace cada despliegue

1. Copia cifrada de PostgreSQL (`backup.sh`). Si falla, no despliega.
2. Sincroniza el código en `/opt/aether/backend` (conserva `.env*`).
3. Carga las imágenes (app, caddy, backup) que GitHub Actions construyó y envió en el paquete (`docker load`). **El VPS no construye nada**: compilar allí lo dejaba sin memoria.
4. `migrate --force` con la imagen nueva. Las migraciones deben ser compatibles con la versión anterior.
5. `up -d` y comprueba `/api/v1/health`. Si falla, vuelve a la imagen anterior (las migraciones no se deshacen).

La versión desplegada queda en `/opt/aether/vps/backend.version` y el historial en `backend.history`.
Volver atrás a mano: `AETHER_VERSION=<versión> /opt/aether/vps/dc up -d`.

Servicios que se recrean: `app outbox consumers scheduler push-alarms reverb backup caddy`.
`mail-listener` no está en la lista porque sigue parado a propósito; cuando se encienda,
poner la lista completa en una línea en `/opt/aether/vps/backend.services`.

## Configuración local del VPS (no versionada)

`/opt/aether/vps/dc` envuelve `docker compose -f compose.prod.yml -f /opt/aether/vps/compose.vps.yml --env-file .env.production`.
`compose.vps.yml` monta el `Caddyfile` local (sitios estáticos de `/srv/sites`) y relaja el healthcheck de RabbitMQ.

## Instalación (una vez, como root)

```sh
install -m 755 -o root -g root deploy-hook deploy-backend deploy-site /opt/aether/vps/
install -d -o aether -g aether /opt/aether/releases
apt-get install -y rsync util-linux   # rsync y flock
```

Llave (se genera fuera del repo; la privada solo va al secreto de GitHub):

```sh
ssh-keygen -t ed25519 -N '' -C github-actions-aether -f aether-deploy
echo "restrict,command=\"/opt/aether/vps/deploy-hook\" $(cat aether-deploy.pub)" >> /home/aether/.ssh/authorized_keys
ssh-keyscan -t ed25519 <ip-del-vps>   # → VPS_KNOWN_HOSTS
```

Secretos del entorno `production` en cada repo: `VPS_HOST`, `VPS_USER` (`aether`),
`VPS_SSH_KEY`, `VPS_KNOWN_HOSTS`. Variable de repositorio `VPS_DEPLOY_ENABLED=true`
para encender el despliegue del backend (sin ella el workflow no hace nada).
