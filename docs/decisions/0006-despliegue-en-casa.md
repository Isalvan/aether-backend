# ADR-0006: Despliegue en servidor doméstico

- Estado: aceptada
- Fecha: 2026-10-12
- Alcance: Infraestructura de producción, Docker Compose, Caddy, copias de seguridad, integración continua, observabilidad
- Origen: Fase 6 — Despliegue en casa (PLAN.md, PROJECT.md apartados 14, 18, 19, 20) y decisión abierta D-07
- Autoridad: decisión del coordinador dentro del alcance aprobado por el propietario para la Fase 6

## Contexto

La Fase 6 de `aether-backend` establece la infraestructura y los procedimientos operativos necesarios para desplegar el sistema en producción sobre un servidor doméstico antes de tratar datos reales o exponer la API a Internet. Esto implica resolver el punto de entrada público, la terminación TLS/HTTPS, el empaquetado del runtime PHP, el aislamiento estricto de las redes de datos, la política de copias de seguridad cifradas de PostgreSQL con capacidad de recuperación probada, el flujo de integración continua (CI) y la observabilidad higienizada sin filtración de secretos ni datos personales (PII). Asimismo, responde parcialmente a la cuestión D-07 del registro de decisiones.

## Alternativas

1. **Proxy inverso y gestión TLS**:
   - *Alternativa A*: Nginx con Certbot y scripts programados de renovación. Descartada: requiere mantener procesos auxiliares en el host o contenedores adicionales para la emisión y rotación de certificados Let's Encrypt, configurar recargas periódicas de servicio y mantener plantillas de configuración más extensas.
   - *Alternativa B*: Caddy 2.8 como proxy inverso, cliente FastCGI y terminación TLS automática. Aceptada: Caddy aprovisiona y renueva automáticamente certificados TLS con Let's Encrypt y ZeroSSL, soporta protocolos modernos (HTTP/2, HTTP/3), enruta directamente a PHP-FPM (`php_fastcgi`) y permite filtrar cabeceras sensibles y parámetros de consulta en los registros de acceso mediante una sintaxis declarativa concisa.

2. **Empaquetado de la aplicación**:
   - *Alternativa A*: Montar el código fuente en el contenedor mediante volúmenes compartidos desde el servidor de producción. Descartada: acopla la ejecución al sistema de ficheros del host, introduce riesgos de modificación accidental de código en caliente y degrada el rendimiento de lectura y escritura.
   - *Alternativa B*: Imagen Docker inmutable autocontenida (`php:8.5-fpm-alpine`) con el código fuente y las dependencias de producción preinstaladas en construcción multicapa (`composer install --no-dev`), excluyendo tests, documentación, consola de pruebas y ficheros `.env` mediante `.dockerignore`. Aceptada: garantiza inmutabilidad, portabilidad y consistencia entre entornos.

3. **Segmentación de red**:
   - *Alternativa A*: Red única puente de Docker Compose donde todos los servicios comparten conectividad. Descartada: permite que un contenedor comprometido alcance directamente los almacenes de datos y que estos mantengan rutas abiertas hacia Internet.
   - *Alternativa B*: Tres redes aisladas (`edge` para entrada pública a Caddy; `internal` con `internal: true` sin salida al exterior para PostgreSQL, Redis, RabbitMQ, backup y app; y `egress` con salida exterior para app y workers para contactar con Sentry o Google). Aceptada: aplica defensa en profundidad y aislamiento de datos sin exposición externa ni acceso saliente innecesario.

4. **Cifrado y custodia de copias de seguridad**:
   - *Alternativa A*: Cifrado simétrico mediante GPG o contraseñas compartidas. Descartada: exige almacenar la clave de descifrado o la contraseña en el propio servidor para automatizar las copias, lo que permite a un atacante descifrar las copias si compromete la máquina física.
   - *Alternativa B*: Cifrado asimétrico con `age` utilizando únicamente la clave pública en el servidor (`BACKUP_AGE_RECIPIENT`). Aceptada: el servidor solo puede cifrar copias; la clave privada de descifrado se custodia fuera del servidor, garantizando que una intrusión en producción no permite descifrar los respaldos históricos.

5. **Ejecución de migraciones de base de datos**:
   - *Alternativa A*: Ejecución automática en el script de entrada (`entrypoint.sh`) al arrancar el contenedor `app`. Descartada: introduce condiciones de carrera si escalan contenedores o si la base de datos se reinicia, y dificulta el control sobre el momento exacto en que se aplican los cambios de esquema.
   - *Alternativa B*: Paso explícito e independiente del proceso de despliegue (`docker compose exec app php artisan migrate --force`). Aceptada: permite comprobar la disponibilidad previa de los servicios y controlar la secuencia operativa de cada release.

6. **Gestión de versiones y vuelta atrás**:
   - *Alternativa A*: Despliegues basados en la etiqueta mutable `latest`. Descartada: impide auditar qué versión exacta está en ejecución y no permite una reversión determinista.
   - *Alternativa B*: Versiones etiquetadas explícitas (`AETHER_VERSION`) alineadas con etiquetas de Git. Aceptada: permite volver atrás (*rollback*) cambiando la variable de versión y recreando los contenedores.

7. **Observabilidad y filtrado de errores**:
   - *Alternativa A*: Envío directo de trazas completas a Sentry sin filtrado interno. Descartada: enviaría contraseñas, tokens, cookies, cadenas de consulta y datos de negocio confidenciales a un servicio externo.
   - *Alternativa B*: DSN opcional y filtro estricto previo al envío (`SentryScrubber`) que elimina cabeceras sensibles, cadenas de consulta, datos de usuario (solo conserva el ID interno), valores de consultas SQL y variables de pila, enmascarando correos y secretos con `[filtrado]`. Aceptada.

## Decisión

1. **Punto de entrada y proxy**: Caddy 2.8 actúa como único punto de entrada expuesto en los puertos 80 y 443, gestionando TLS automáticamente y comunicándose mediante FastCGI interno con `app:9000`. Caddy bloquea con HTTP 404 ficheros ocultos y scripts PHP distintos de `index.php`.
2. **Imágenes inmutables y sin root**: La aplicación se empaqueta en `php:8.5-fpm-alpine`, corre bajo el usuario no privilegiado `appuser` (UID 1000), con directiva `no-new-privileges:true` en todos los contenedores y sin dependencias de desarrollo, tests, documentación ni consola de pruebas (`AETHER_DEV_CONSOLE=false`).
3. **Tres redes aisladas**: La arquitectura divide el tráfico en `edge`, `internal` (aislada con `internal: true`) y `egress`. Los servicios de datos (PostgreSQL, Redis, RabbitMQ) y el servicio `backup` operan exclusivamente en `internal` sin puertos expuestos al host ni acceso a Internet.
4. **Copias de seguridad asimétricas**: Las copias de PostgreSQL se realizan cada 24 horas y se retienen 14 días (sin borrar nunca la última copia válida), cifradas mediante `age` con clave pública. La clave privada se custodia fuera del servidor. Las restauraciones se prueban primero en una base de datos separada y exigen confirmación explícita (`--force-overwrite-production`) sobre producción.
5. **Despliegues y migraciones explícitas**: Las publicaciones se versionan mediante `AETHER_VERSION`; las migraciones se ejecutan de forma explícita tras validar el arranque de `app`. El proceso `outbox` arranca tras migrar la base de datos.
6. **CI en GitHub Actions**: Pipeline en `.github/workflows/ci.yml` que valida calidad de código (Pint, PHPStan, Pest contra servicios reales) y compilación de imágenes Docker y configuración de Compose.
7. **Observabilidad higienizada**: Identificador de correlación `X-Correlation-Id` propagado de extremo a extremo, logs de acceso de Caddy sin cookies ni cadenas de consulta, y Sentry opcional con filtrado profundo mediante `SentryScrubber`.

**Estado de la decisión D-07**:
Se resuelve **parcialmente**: queda decidido el *cómo* (Caddy, imágenes inmutables, redes separadas, copias cifradas con `age`, CI y observabilidad filtrada). Queda pendiente el *dónde*, que corresponde decidir al propietario:
- Servidor doméstico específico (hardware físico, sistema operativo base, ubicación).
- Dominio público definitivo para la API y configuración de DNS.
- Destino de almacenamiento externo para las copias de seguridad fuera del servidor.
- Objetivos de recuperación definitivos (RPO y RTO confirmados por el propietario frente a la propuesta de 24 horas y 1 hora).

**Decisión del propietario (2026-10-12):** de momento el backend se ejecuta en su propio equipo; cuando funcione bien se contratará un VPS. El paso al VPS se hará restaurando una copia cifrada con el procedimiento de `docs/OPERATIONS.md`. Dominio, exposición a Internet, destino externo de las copias y objetivos de recuperación se deciden al contratar el VPS. Mientras tanto no hay acceso público y no deben tratarse datos reales sin una copia fuera del equipo.

## Consecuencias

- Despliegue seguro y reproducible en servidor doméstico con un único punto de entrada público y sin servicios de datos accesibles desde la red local o Internet.
- Si el servidor físico se ve comprometido, los atacantes no obtienen la clave privada necesaria para descifrar las copias de seguridad históricas.
- Las imágenes de producción no contienen código de desarrollo ni credenciales.
- La vuelta atrás de código es inmediata cambiando la etiqueta de versión, pero los cambios incompatibles de base de datos requieren avanzar con parches o restaurar el respaldo.
- La API de documentación Swagger UI (`/api/documentation`) permanece accesible públicamente en esta fase; describe únicamente el contrato pero exige autenticación en todos sus endpoints sensibles.

## Verificación y documentación

- Ensayo local verificado el 2026-10-12 en el proyecto `aether-ensayo` (ver registro de ensayos en `docs/OPERATIONS.md`).
- Documentos actualizados: `docs/OPERATIONS.md`, `docs/SECURITY.md`, `docs/DEVELOPMENT.md`, `docs/decisions/README.md`.
