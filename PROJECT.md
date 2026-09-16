# Aether Backend

> Especificación de producto y arquitectura objetivo. Revisada documentalmente el 2026-09-16. Describe lo que debe construirse; no acredita su implementación. El estado comprobado está en [STATUS.md](STATUS.md), el trabajo ordenado en [PLAN.md](PLAN.md) y las reglas de agentes en [AGENTS.md](AGENTS.md). Índice: [docs/README.md](docs/README.md).

## Autoridad y alcance de la documentación

Las instrucciones explícitas del propietario tienen prioridad. Este documento define los requisitos del producto; las decisiones aceptadas deben actualizarlo cuando lo modifiquen. El código y las migraciones describen la implementación existente. Si difieren, registrar la brecha y resolverla en la tarea correspondiente, sin confundir objetivo con funcionalidad disponible.

El diseño detallado de base de datos desarrolla estos requisitos, pero contiene diferencias pendientes respecto al núcleo implementado. [DATABASE.md](DATABASE.md) las identifica. Las propuestas de [decisiones](docs/decisions/README.md) no son aprobaciones implícitas.

Orden confirmado por el propietario el 2026-09-16: primer hito de acceso con invitaciones y correo/contraseña; Google en el siguiente hito. El desglose operativo de PLAN no sustituye las seis fases de producto de la sección 22.

## 1. Propósito de este documento

Este documento define la visión, objetivos, arquitectura, tecnologías, requisitos y reglas de desarrollo de Aether Backend.

Debe utilizarse como fuente principal de contexto para cualquier agente de IA que analice, diseñe o modifique el proyecto. Las decisiones recogidas aquí son autoritativas salvo que el propietario del proyecto indique explícitamente lo contrario.

Antes de implementar cambios importantes, se debe comprobar que respetan:

* La separación entre módulos.
* La propiedad de los datos.
* La seguridad del ecosistema.
* La compatibilidad con la visión futura.
* El alcance real de la fase actual.
* La simplicidad operativa necesaria para un proyecto mantenido principalmente por una persona.

No se debe añadir complejidad únicamente para anticipar problemas hipotéticos.

---

# 2. Resumen del proyecto

Aether Backend es el backend central del ecosistema Aether.

El ecosistema estará compuesto por varias aplicaciones independientes, entre ellas:

* **Aether:** hub principal y punto de entrada al ecosistema.
* **Aether CRM:** panel privado de administración de usuarios, aplicaciones, permisos y funcionamiento general.
* **Flowt:** aplicación de gestión financiera personal.
* **Zenith:** aplicación de registro y planificación de entrenamientos.
* Futuras aplicaciones todavía no definidas.

Cada aplicación tendrá su propio frontend, identidad visual, experiencia de usuario y dominio funcional, pero utilizará Aether Backend como infraestructura común y backend de negocio.

Aether Backend será una única aplicación Laravel organizada como un **monolito modular**. Contendrá tanto los servicios compartidos como los módulos específicos de cada aplicación.

No será inicialmente una arquitectura de microservicios.

---

# 3. Motivación

Las aplicaciones actuales dependen de servicios externos como Firebase y contienen soluciones provisionales para autenticación, almacenamiento y restricción de acceso.

Esto provoca varios problemas:

* Dependencia excesiva de proveedores externos.
* Lógica de seguridad repartida entre los frontends.
* Duplicación de usuarios y datos comunes.
* Dificultad para comunicar aplicaciones entre sí.
* Automatizaciones limitadas.
* Falta de control centralizado.
* Mayor dificultad para evolucionar el ecosistema de forma coherente.
* Riesgo de que una aplicación cliente acceda directamente a datos que no debería controlar.

Aether Backend nace para proporcionar una base propia, centralizada, segura y ampliable.

La tecnología debe simplificar la vida del usuario y del desarrollador. La arquitectura debe servir al producto, no convertirse en el producto.

---

# 4. Objetivos

## 4.1. Objetivos principales

* Centralizar autenticación, cuentas y permisos.
* Eliminar el acceso directo de los frontends a la base de datos.
* Proporcionar una API común para todas las aplicaciones.
* Mantener aisladas las reglas de negocio de cada aplicación.
* Permitir que las aplicaciones se comuniquen mediante eventos.
* Ejecutar procesos asíncronos mediante workers.
* Gestionar aplicaciones disponibles y activadas por usuario.
* Ofrecer notificaciones internas comunes.
* Administrar todo el ecosistema desde Aether CRM.
* Facilitar la incorporación de nuevas aplicaciones.
* Poder desplegar inicialmente el sistema en infraestructura doméstica.
* Poder migrar posteriormente a un VPS sin rediseñar la aplicación.

## 4.2. Objetivos secundarios

* Mantener un historial auditable de las acciones sensibles.
* Ofrecer una API documentada mediante OpenAPI.
* Mantener una base de código comprensible y comprobable.
* Facilitar futuras integraciones externas.
* Permitir nuevos canales de notificación.
* Preparar la arquitectura para futuras automatizaciones configurables.

---

# 5. Fuera del alcance inicial

Las siguientes funciones no forman parte de la primera versión:

* Microservicios independientes.
* Automatizaciones creadas visualmente por los usuarios.
* Marketplace público de aplicaciones.
* Integraciones públicas de terceros.
* API pública para desarrolladores externos.
* Aplicaciones móviles nativas.
* Notificaciones push.
* Notificaciones por correo electrónico.
* Facturación o suscripciones comerciales.
* Despliegue distribuido de alta disponibilidad.
* Escalado horizontal avanzado.
* Sistema complejo de plugins cargados dinámicamente.
* Event sourcing.
* Kubernetes.

Estas funciones pueden considerarse en el futuro, pero no deben condicionar innecesariamente la primera implementación.

---

# 6. Usuarios y acceso

El sistema estará preparado desde el principio para múltiples usuarios.

Inicialmente, el registro público permanecerá cerrado. Una persona solo podrá crear o activar su cuenta si:

* Ha recibido una invitación.
* Ha sido autorizada previamente por un administrador.
* Un administrador crea manualmente su cuenta.

No se utilizarán identificadores personales codificados directamente en el código como mecanismo de seguridad.

## 6.1. Métodos de autenticación

Se admitirán:

* Correo electrónico y contraseña.
* Inicio de sesión con Google.

Una cuenta creada mediante Google podrá establecer posteriormente una contraseña y utilizar ambos métodos.

Una identidad de Google debe vincularse con una cuenta local, no sustituirla. La cuenta local de Aether seguirá siendo la identidad principal.

La vinculación de identidades debe evitar:

* Cuentas duplicadas.
* Vinculaciones automáticas inseguras.
* Secuestro de cuentas por coincidencias de correo.
* Enumeración de usuarios mediante mensajes de error.

## 6.2. Estados de una cuenta

Objetivo pendiente de precisar en D-01: definir qué condición mantiene una cuenta en `pending` y qué permite activarla. Una invitación aún no consumida no implica por sí sola que exista una cuenta. Actualmente el código solo admite `active`, `disabled` y `deleted`; no añadir un estado sin definir sus transiciones y pruebas.

Como mínimo:

* `pending`
* `active`
* `disabled`
* `deleted`

Una cuenta deshabilitada no puede autenticarse ni renovar sesiones.

La eliminación debe diseñarse teniendo en cuenta auditoría, privacidad, relaciones con datos históricos y posible anonimización. No se eliminarán datos relacionados de forma destructiva sin una política explícita.

## 6.3. Autenticación de los frontends

Los frontends oficiales son clientes de primera parte.

La estrategia inicial preferida será autenticación mediante sesión segura y Laravel Sanctum:

* Cookies `HttpOnly`.
* Cookies `Secure` en producción.
* Protección CSRF.
* Orígenes CORS explícitos.
* Sin almacenamiento de credenciales o tokens de larga duración en `localStorage`.
* Preferencia por alojar los frontends bajo un mismo dominio raíz mediante subdominios.

Si en el futuro aparecen clientes nativos, aplicaciones de terceros o frontends incompatibles con esta estrategia, se podrá añadir OAuth 2.0 con Authorization Code y PKCE. No debe implementarse inicialmente sin necesidad.

---

# 7. Aplicaciones y acceso por usuario

Aether mantendrá un catálogo de aplicaciones.

Cada aplicación podrá contener:

* Identificador estable.
* Nombre.
* Descripción.
* Icono.
* Estado.
* URL del frontend.
* Versión o metadatos relevantes.
* Disponibilidad global.
* Indicador de aplicación obligatoria.
* Configuración pública necesaria para el cliente.

Un administrador determinará qué aplicaciones están disponibles.

Los usuarios podrán instalar o activar aplicaciones disponibles para su cuenta. También podrán desactivarlas cuando esté permitido.

Una aplicación podrá ser:

* Disponible para todos.
* Disponible únicamente para usuarios concretos.
* Obligatoria.
* Deshabilitada globalmente.
* Oculta o en desarrollo.

Desinstalar una aplicación no debe eliminar automáticamente sus datos. La eliminación de datos será una acción separada y explícita.

---

# 8. Aether CRM

Aether CRM será un frontend administrativo separado del hub principal.

Permitirá administrar todo el ecosistema, incluyendo:

* Usuarios.
* Invitaciones.
* Estados de cuenta.
* Roles y permisos.
* Aplicaciones disponibles.
* Aplicaciones asignadas a cada usuario.
* Eventos fallidos.
* Colas y trabajos fallidos.
* Notificaciones.
* Auditoría.
* Estado general del sistema.
* Configuraciones administrativas.
* Funciones operativas futuras.

El acceso al CRM estará protegido mediante permisos globales de administración.

La cuenta administrativa inicial se configurará mediante un proceso seguro de bootstrap, como un comando Artisan o una variable utilizada únicamente durante la instalación. No se debe codificar un correo, UID o identidad personal dentro del repositorio.

Debe evitarse eliminar o deshabilitar accidentalmente al último administrador válido.

---

# 9. Arquitectura

## 9.1. Estilo arquitectónico

Aether Backend será un **monolito modular**:

* Un repositorio.
* Una aplicación Laravel.
* Una API.
* Una imagen principal de aplicación.
* Una base de datos PostgreSQL.
* Distintos procesos para API, scheduler y workers.
* Módulos claramente separados internamente.

La separación será lógica y estructural, no mediante despliegues independientes.

## 9.2. Estructura conceptual

La estructura recomendada es:

```
src/
├── Platform/
│   ├── Identity/
│   ├── Accounts/
│   ├── Applications/
│   ├── Authorization/
│   ├── Notifications/
│   ├── Automation/
│   ├── Audit/
│   └── System/
│
├── Flowt/
│   ├── Wallets/
│   ├── Transactions/
│   ├── Subscriptions/
│   └── ...
│
└── Zenith/
    ├── Exercises/
    ├── Routines/
    ├── Workouts/
    └── ...
```

La estructura exacta puede adaptarse a las convenciones de Laravel, pero las fronteras funcionales deben mantenerse.

No es obligatorio aplicar una arquitectura hexagonal completa en cada funcionalidad. Debe utilizarse la mínima estructura que permita mantener límites claros y realizar pruebas correctamente.

## 9.3. Propiedad de los datos

| Área                         | Propietario |
| ---------------------------- | ----------- |
| Identidad y autenticación    | Platform    |
| Perfil y configuración común | Platform    |
| Aplicaciones disponibles     | Platform    |
| Aplicaciones activadas       | Platform    |
| Roles y permisos globales    | Platform    |
| Notificaciones comunes       | Platform    |
| Auditoría                    | Platform    |
| Carteras y movimientos       | Flowt       |
| Suscripciones financieras    | Flowt       |
| Ejercicios y rutinas         | Zenith      |
| Entrenamientos y series      | Zenith      |

Cada módulo debe controlar:

* Sus entidades.
* Sus tablas.
* Sus migraciones.
* Sus reglas de negocio.
* Sus casos de uso.
* Sus endpoints.
* Sus eventos.
* Sus pruebas.

## 9.4. Reglas de dependencia

* Los módulos de aplicaciones pueden consumir servicios públicos de Platform.
* Platform no debe conocer reglas internas de Flowt o Zenith.
* Flowt no debe acceder directamente a modelos, repositorios o tablas de Zenith.
* Zenith no debe acceder directamente a modelos, repositorios o tablas de Flowt.
* Un módulo no debe modificar directamente datos pertenecientes a otro módulo.
* Las operaciones entre aplicaciones deben utilizar contratos explícitos, comandos o eventos.
* Las dependencias entre módulos deben apuntar hacia interfaces públicas y estables.
* No se crearán abstracciones sin un caso de uso real.

Platform puede conocer la existencia administrativa de una aplicación, pero no debe conocer sus reglas de negocio.

---

# 10. Base de datos

## 10.1. Tecnología

Se utilizará PostgreSQL.

Cada entorno utilizará una versión estable y soportada, fijada explícitamente en la configuración de contenedores. Nunca se utilizará una etiqueta flotante como `latest` en producción.

## 10.2. Organización

Inicialmente se utilizará una sola base de datos.

Las tablas tendrán nombres claros que indiquen su contexto cuando sea necesario:

* `users`
* `user_identities`
* `applications`
* `user_applications`
* `notifications`
* `audit_entries`
* `outbox_messages`
* `flowt_wallets`
* `flowt_transactions`
* `zenith_exercises`
* `zenith_workouts`

No es obligatorio utilizar esquemas PostgreSQL separados inicialmente, debido a la fricción adicional que pueden introducir en Laravel.

## 10.3. Identificadores

Se utilizarán UUIDv7 como identificadores públicos y principales, salvo que exista una razón técnica documentada para utilizar otro tipo.

No se expondrán identificadores incrementales sensibles a los clientes.

## 10.4. Convenciones

* Timestamps almacenados en UTC.
* Fechas intercambiadas mediante ISO 8601.
* Los Enums respaldados (Backed Enums) pertenecen a su entidad correspondiente y llevarán el prefijo del nombre de la entidad (ej: `UserStatus` para la entidad `User`, `WalletType` para la entidad `Wallet`).
* Importes monetarios almacenados como enteros en su unidad mínima o mediante tipos decimales controlados; nunca como `float`.
* Las operaciones financieras deben incluir moneda explícita.
* Las migraciones deben ser reversibles cuando resulte seguro.
* No se modificarán migraciones ya desplegadas para alterar el historial.
* Los cambios destructivos requerirán una estrategia de migración segura.
* Las relaciones de módulos de aplicación hacia Platform pueden referenciar identificadores estables como `user_id`.
* Se evitarán relaciones directas entre tablas de Flowt y Zenith.

---

# 11. API

La API será REST y utilizará JSON.

Los endpoints estarán versionados:

```
/api/v1/...
```

Ejemplos:

```
/api/v1/auth
/api/v1/account
/api/v1/applications
/api/v1/notifications
/api/v1/flowt/wallets
/api/v1/flowt/transactions
/api/v1/zenith/routines
/api/v1/zenith/workouts
/api/v1/admin/users
```

## 11.1. Reglas

* Utilizar códigos HTTP correctamente.
* Mantener formatos de error consistentes.
* Validar todas las entradas.
* Aplicar autorización en el servidor.
* No confiar en datos o permisos enviados por el frontend.
* Paginar listados potencialmente grandes.
* Evitar respuestas que expongan datos internos innecesarios.
* Prevenir asignación masiva de campos no autorizados.
* Documentar la API mediante OpenAPI.
* Mantener compatibilidad dentro de una versión siempre que sea razonable.
* No romper contratos existentes sin migración o nueva versión.

---

# 12. Eventos y RabbitMQ

RabbitMQ se utilizará para comunicación asíncrona y procesamiento en segundo plano.

## 12.1. Tipos de eventos

Se distinguirá entre:

* **Eventos de dominio:** representan hechos internos de un módulo.
* **Eventos de integración:** representan hechos estables que otros módulos pueden consumir.
* **Comandos asíncronos:** solicitan que un módulo realice una operación.

Ejemplo:

1. Zenith detecta un objetivo incumplido.
2. Zenith publica `WorkoutGoalMissed`.
3. Automation evalúa las reglas programadas.
4. Automation envía un comando a Flowt.
5. Flowt crea una transacción de penalización.
6. Flowt publica el resultado.
7. Notifications informa al usuario.

Zenith no debe conocer cómo funciona una transacción financiera ni qué penalización debe aplicarse.

## 12.2. Garantías

Los consumidores deben diseñarse considerando entrega **al menos una vez**.

Por tanto:

* Los consumidores deben ser idempotentes.
* Cada mensaje tendrá un identificador único.
* Se registrarán mensajes procesados cuando sea necesario.
* Habrá reintentos limitados.
* Habrá colas de mensajes fallidos.
* Los fallos permanentes serán visibles desde Aether CRM.
* Los eventos tendrán versión.
* Los cambios incompatibles crearán una nueva versión de evento.

## 12.3. Transactional outbox

Los eventos derivados de cambios persistentes utilizarán el patrón transactional outbox.

El cambio de negocio y el registro del evento se guardarán en la misma transacción PostgreSQL. Un worker publicará posteriormente el evento en RabbitMQ.

Esto evita inconsistencias entre la base de datos y el broker.

## 12.4. Automatizaciones iniciales

Las automatizaciones se definirán mediante código.

No se implementará inicialmente un constructor visual ni un lenguaje genérico de reglas.

La arquitectura deberá permitir que en el futuro un usuario pueda crear reglas del tipo:

```
Cuando ocurra X en una aplicación,
si se cumplen determinadas condiciones,
ejecutar Y en otra aplicación.
```

Esta posibilidad futura no justifica crear ahora un motor genérico complejo.

---

# 13. Notificaciones

La primera versión tendrá únicamente notificaciones internas.

Las notificaciones pertenecerán a Platform y podrán ser creadas por cualquier módulo mediante un contrato público.

Una notificación podrá contener:

* Usuario destinatario.
* Aplicación de origen.
* Tipo.
* Título.
* Contenido.
* Datos adicionales controlados.
* Enlace interno opcional.
* Fecha de creación.
* Fecha de lectura.
* Estado.

La arquitectura permitirá añadir posteriormente:

* Correo electrónico.
* Push web.
* Push móvil.
* Otros canales.

Los módulos no deben implementar sistemas de notificaciones paralelos.

---

# 14. Tecnologías

## 14.1. Backend

La lista siguiente es el objetivo tecnológico original. La base implementada usa PHP 8.4 en Docker y Laravel 12.64.0 en el lock; Sanctum y Socialite aún no están instalados. La actualización a PHP 8.5/Laravel 13 se evalúa en una tarea independiente (D-04), sin asumir que es necesaria para retomar el desarrollo.

* PHP 8.5.
* Laravel 13.
* Composer.
* Laravel Sanctum.
* Laravel Socialite para Google.
* PostgreSQL.
* RabbitMQ.
* Redis.
* OpenAPI.

## 14.2. Calidad

* Pest para pruebas.
* PHPStan con Larastan para análisis estático.
* Laravel Pint para formato.
* Composer Audit para dependencias.
* Pruebas de arquitectura para proteger límites entre módulos cuando resulte útil.

## 14.3. Infraestructura

El entorno local actual utiliza Nginx. Caddy y la topología de producción que se describen aquí siguen pendientes; consultar [OPERATIONS.md](docs/OPERATIONS.md).

* Docker.
* Docker Compose.
* Caddy como proxy inverso y terminación HTTPS.
* GitHub para control de versiones.
* GitHub Actions en una fase posterior.

Las versiones de infraestructura deben fijarse explícitamente. No se utilizarán imágenes `latest` en entornos desplegados.

---

# 15. Redis

Redis podrá utilizarse para:

* Caché.
* Sesiones.
* Rate limiting.
* Bloqueos distribuidos.
* Datos temporales.
* Coordinación de procesos.

RabbitMQ será el sistema principal para eventos de integración y trabajos asíncronos relevantes.

No se deben utilizar Redis y RabbitMQ indistintamente sin una razón clara.

---

# 16. Seguridad

La seguridad debe implementarse en el backend y no delegarse en los clientes.

## 16.1. Requisitos mínimos

* Contraseñas almacenadas mediante un algoritmo seguro compatible con Laravel.
* Verificación de correo cuando corresponda.
* Cookies seguras y `HttpOnly`.
* Protección CSRF.
* CORS mediante allowlist explícita.
* Rate limiting en autenticación y endpoints sensibles.
* Validación de todos los datos.
* Autorización en cada operación protegida.
* Rotación y revocación de sesiones.
* Secretos únicamente mediante variables de entorno o mecanismos seguros.
* Ningún secreto real dentro del repositorio.
* Separación entre configuración de desarrollo y producción.
* Logs sin contraseñas, tokens ni información sensible innecesaria.
* Dependencias actualizadas de manera controlada.
* Auditoría de acciones administrativas.
* Servicios internos no expuestos directamente a Internet.

PostgreSQL, Redis y RabbitMQ no serán accesibles públicamente.

## 16.2. Permisos

Existirán:

* Roles globales.
* Acceso a aplicaciones.
* Permisos específicos cuando sean necesarios.

Como mínimo se contemplarán los roles globales:

* `user`
* `admin`

El diseño permitirá añadir roles específicos por aplicación sin convertir el sistema inicial en una matriz de permisos innecesariamente compleja.

Toda comprobación de permisos se realizará en el servidor.

---

# 17. Auditoría

Se auditarán como mínimo:

* Inicios de sesión relevantes.
* Cambios de estado de cuentas.
* Invitaciones.
* Asignación o retirada de roles.
* Asignación o retirada de aplicaciones.
* Acciones administrativas.
* Cambios de seguridad.
* Reprocesamiento de eventos fallidos.
* Operaciones sensibles de Flowt.

Una entrada de auditoría debe identificar:

* Actor.
* Acción.
* Recurso afectado.
* Fecha.
* Contexto mínimo necesario.
* Resultado.
* Metadatos seguros.

La auditoría no debe convertirse en un almacén indiscriminado de datos privados.

---

# 18. Aislamiento por usuario

Todos los datos personales deben estar asociados a su propietario o ámbito correspondiente.

Las consultas deben filtrar por el usuario autenticado desde el servidor.

No se aceptarán implementaciones que:

* Confíen exclusivamente en un `user_id` enviado por el cliente.
* Consulten un recurso y autoricen después de exponerlo.
* Permitan enumerar recursos de otros usuarios.
* Reutilicen cachés sin aislarlos por usuario.
* Permitan que un usuario acceda a una aplicación no activada.

Los administradores solo podrán acceder a datos personales cuando exista una función administrativa explícita y autorizada. Ser administrador no debe implicar que cualquier endpoint normal ignore automáticamente el aislamiento.

---

# 19. Despliegue

## 19.1. Primera etapa

El sistema se desplegará inicialmente en infraestructura doméstica y será accesible desde Internet.

El despliegue mediante Docker Compose incluirá como mínimo:

* Caddy.
* Aplicación Laravel.
* Scheduler.
* Worker general.
* Workers específicos cuando resulte necesario.
* PostgreSQL.
* RabbitMQ.
* Redis.

Solo Caddy expondrá puertos públicos.

La forma concreta de conexión pública —DNS directo, túnel seguro u otro mecanismo— se decidirá durante el diseño del despliegue.

## 19.2. Migración futura

La aplicación deberá poder trasladarse posteriormente a un VPS manteniendo:

* La misma imagen de aplicación.
* Las mismas variables de entorno.
* Las mismas migraciones.
* La misma estructura de servicios.
* El mismo procedimiento de copias de seguridad y restauración.

No se deben introducir dependencias innecesarias del hardware o red doméstica.

## 19.3. Copias de seguridad

Se deberán realizar copias automáticas de PostgreSQL.

Las copias importantes deberán almacenarse cifradas fuera del mismo equipo que ejecuta el sistema.

Una copia no se considerará válida hasta haber probado su restauración.

También deberán documentarse:

* Frecuencia.
* Retención.
* Restauración.
* Rotación.
* Protección de secretos.
* Recuperación ante desastre.

---

# 20. Observabilidad y operación

El sistema debe ofrecer:

* Logs estructurados.
* Identificador de correlación por petición.
* Correlación entre eventos y operaciones.
* Endpoint de salud básico.
* Comprobaciones separadas de disponibilidad cuando corresponda.
* Visibilidad de trabajos fallidos.
* Visibilidad de eventos en cola de errores.
* Registro de duración de trabajos importantes.
* Información suficiente para diagnosticar errores sin exponer datos privados.

La monitorización externa avanzada podrá añadirse posteriormente.

## 20.1. Observabilidad con Sentry

Sentry será el sistema principal de monitorización de errores y rendimiento de Aether Backend en entornos desplegados.

La integración inicial cubrirá:

* Excepciones HTTP no controladas.
* Fallos de workers y consumidores de RabbitMQ.
* Jobs fallidos.
* Errores del scheduler.
* Tareas programadas que dejan de ejecutarse.
* Errores durante la publicación o consumo de eventos.
* Endpoints y consultas anormalmente lentos.
* Identificación del entorno y versión desplegada.

Inicialmente se configurará un proyecto de Sentry específico para `aether-backend`. Los frontends podrán utilizar proyectos separados cuando se integren:

* `aether-web`
* `aether-crm`
* `flowt-web`
* `zenith-web`

### 20.1.1. Privacidad

Aether procesa información financiera, correos bancarios, credenciales de integraciones y datos de entrenamiento. La integración con Sentry debe aplicar minimización estricta de datos.

Requisitos obligatorios:

* `send_default_pii` debe permanecer desactivado.
* No enviar contraseñas, PIN, tokens, cookies ni cabeceras de autorización.
* No enviar cuerpos originales de correos.
* No enviar conceptos o importes financieros.
* No enviar notas de entrenamientos.
* No enviar credenciales de Gmail, MCP u otras integraciones.
* No enviar payloads completos de eventos o trabajos sin filtrarlos.
* No incluir secretos o datos personales en breadcrumbs, contexto adicional o logs.
* Implementar un filtro `before_send` que elimine campos sensibles antes de transmitir cualquier evento.
* Mantener el DSN fuera del repositorio y configurarlo mediante variables de entorno.
* Deshabilitar Sentry en el entorno local salvo activación explícita para una prueba controlada.

Si resulta necesario relacionar errores con un usuario, se utilizará únicamente un identificador interno seudonimizado. No se enviarán su correo, nombre ni otros datos de perfil.

### 20.1.2. Funciones iniciales

Se habilitarán:

* Seguimiento de errores.
* Monitorización de workers y jobs.
* Monitorización de tareas programadas.
* Información de releases y entornos.
* Performance tracing con una tasa de muestreo reducida y configurable.

No se habilitarán inicialmente:

* Session Replay en Flowt.
* Captura general de logs.
* Profiling continuo.
* Captura automática de información personal.
* Envío indiscriminado de cuerpos de peticiones o respuestas.

Las tasas de muestreo deben configurarse por entorno. Producción utilizará inicialmente una tasa reducida, evitando capturar el 100 % de las transacciones salvo durante una investigación controlada.

Sentry no sustituye la monitorización externa de disponibilidad. Se utilizará una comprobación externa independiente para detectar que el servidor doméstico, el proxy o toda la aplicación han dejado de responder.


---

# 21. Pruebas

Antes de ejecutar pruebas con persistencia debe existir una base exclusiva y comprobarse la conexión efectiva. La configuración actual de `phpunit.xml` apunta a `aether_backend`, igual que desarrollo por defecto: resolver F0.1 antes de usar `RefreshDatabase`. Ver [DEVELOPMENT.md](docs/DEVELOPMENT.md).

Cada funcionalidad relevante debe incluir pruebas proporcionales a su riesgo.

## 21.1. Tipos

* Pruebas unitarias para reglas de negocio.
* Pruebas de integración para persistencia y servicios.
* Pruebas funcionales de API.
* Pruebas de autorización y aislamiento.
* Pruebas de consumidores de eventos.
* Pruebas de idempotencia.
* Pruebas de migraciones importantes.
* Pruebas de arquitectura cuando protejan fronteras reales.

## 21.2. Prioridades

Las áreas con mayor exigencia serán:

1. Autenticación.
2. Autorización.
3. Aislamiento entre usuarios.
4. Operaciones financieras.
5. Eventos con efectos secundarios.
6. Acciones administrativas.
7. Migraciones de datos.

No se perseguirá cobertura del 100 % como objetivo aislado. Se priorizará cubrir comportamiento, riesgos y casos límite reales.

---

# 22. Orden de desarrollo

Estas fases definen el orden general del producto. Las tareas, dependencias, criterios de aceptación y punto de reanudación se mantienen únicamente en [PLAN.md](PLAN.md). El estado de ejecución se mantiene en [STATUS.md](STATUS.md).

## Fase 1: fundamentos

* Crear proyecto Laravel.
* Preparar Docker Compose.
* Configurar PostgreSQL, Redis y RabbitMQ.
* Establecer estructura modular.
* Añadir herramientas de calidad.
* Definir convenciones de API.
* Preparar documentación OpenAPI.
* Implementar salud y configuración básica.

## Fase 2: Platform

* Cuentas.
* Invitaciones.
* Correo y contraseña.
* Google OAuth.
* Vinculación de identidades.
* Sesiones.
* Estados de cuenta.
* Roles.
* Catálogo de aplicaciones.
* Acceso por usuario.
* Auditoría básica.
* Aether CRM mínimo.

## Fase 3: infraestructura asíncrona

* RabbitMQ.
* Envelope común de eventos.
* Transactional outbox.
* Reintentos.
* Idempotencia.
* Dead-letter queues.
* Visualización administrativa de fallos.
* Notificaciones internas.

## Fase 4: Flowt

Flowt se migrará antes que Zenith porque:

* Es la aplicación más importante del ecosistema.
* Contiene datos financieros más sensibles.
* Sus reglas de negocio requieren mayor precisión.
* Obliga a validar correctamente seguridad, auditoría y copias de seguridad.
* Proporciona una prueba más exigente de la arquitectura.

La migración deberá conservar los datos históricos necesarios y utilizar procesos de importación repetibles e idempotentes.

## Fase 5: Zenith

Zenith se migrará después de estabilizar Platform y Flowt.

Su integración aprovechará:

* Identidad central.
* Aplicaciones activadas.
* Eventos.
* Notificaciones.
* Auditoría.
* Automatizaciones programadas.

## Fase 6: integración del ecosistema

* Automatizaciones definidas por código.
* Comunicación Flowt–Zenith mediante eventos.
* Mejoras del hub Aether.
* Administración avanzada desde Aether CRM.
* Preparación para nuevas aplicaciones.

---

# 23. Migración desde sistemas actuales

La migración desde Firebase u otros almacenamientos debe realizarse de forma controlada.

Requisitos:

* No perder datos históricos.
* No confiar en exportaciones sin validar.
* Mantener scripts de migración separados del funcionamiento normal.
* Hacer los procesos repetibles cuando sea posible.
* Registrar qué elementos se importaron y cuáles fallaron.
* Verificar cantidades y relaciones antes y después.
* No borrar el origen hasta comprobar el nuevo sistema.
* Preparar una estrategia de vuelta atrás.
* Evitar que ambos sistemas acepten escrituras simultáneas sin una estrategia explícita.

La migración de autenticación puede requerir que los usuarios restablezcan su contraseña. No se intentará trasladar credenciales de forma insegura.

---

# 24. Convenciones de desarrollo

## 24.1. Flujo de trabajo en Git

El procedimiento operativo se mantiene en [CONTRIBUTING.md](CONTRIBUTING.md): issues y ramas por tarea para trabajo en GitHub, Conventional Commits en español y PR con evidencia de verificación. El trabajo local explícitamente autorizado puede avanzar sin inventar una issue ni abrir comunicaciones externas como efecto secundario. Preservar siempre los cambios existentes.

## 24.2. Reglas generales de código

* Textos visibles preparados para internacionalización.
* Usar funcionalidades nativas de Laravel cuando sean suficientes.
* No añadir dependencias sin justificar su necesidad.
* Evitar clases genéricas como `Helper`, `Manager` o `Utils` cuando oculten responsabilidades.
* Mantener controladores pequeños.
* Colocar las reglas de negocio fuera de los controladores.
* Utilizar transacciones en operaciones que deban ser atómicas.
* Evitar lógica de negocio en observers cuando pueda quedar oculta.
* Evitar efectos secundarios inesperados.
* No realizar consultas directas a tablas de otros módulos.
* No usar eventos para operaciones que requieren una respuesta síncrona inmediata.
* No crear interfaces para cada clase sin una necesidad real.
* No aplicar patrones únicamente por moda.
* Favorecer claridad, mantenibilidad y comportamiento explícito.
* Documentar decisiones arquitectónicas relevantes mediante ADR.
* Mantener actualizado este documento cuando cambien decisiones fundamentales.

---

# 25. Instrucciones para agentes de IA

Las instrucciones compartidas están en [AGENTS.md](AGENTS.md). Leerlo antes de modificar el repositorio. GEMINI.md y CLAUDE.md son entradas a la misma fuente; no contienen reglas paralelas.

El agente debe contrastar objetivo, estado e implementación, preservar trabajo ajeno, limitarse al alcance autorizado y presentar resultados verificables. Si una petición cambia explícitamente una decisión del propietario, actualizar la documentación afectada; si la intención es ambigua y cambia el producto, resolverla antes de implementar el comportamiento dependiente.

---

# 26. Definición de terminado

Una funcionalidad se considera terminada cuando:

* Cumple el requisito.
* Está situada en el módulo correcto.
* Respeta la propiedad de datos.
* Valida las entradas.
* Aplica autenticación y autorización.
* Mantiene aislamiento entre usuarios.
* Incluye migraciones seguras si son necesarias.
* Incluye pruebas proporcionales al riesgo.
* Supera el formato y análisis estático.
* Actualiza OpenAPI cuando afecta a la API.
* Registra auditoría cuando corresponde.
* No expone secretos ni datos sensibles.
* Puede desplegarse mediante el procedimiento existente.
* Su comportamiento y limitaciones están documentados.

---

# 27. Visión futura

Aether debe evolucionar hacia una plataforma personal capaz de conectar diferentes áreas de la vida digital del usuario.

A largo plazo podrá ofrecer:

* Nuevas aplicaciones integradas.
* Automatizaciones configurables por el usuario.
* Reglas entre aplicaciones.
* Notificaciones multicanal.
* Aplicaciones móviles.
* Integraciones externas.
* API pública controlada.
* Catálogo ampliable de aplicaciones.
* Analítica transversal respetuosa con la privacidad.
* Separación de módulos concretos en servicios independientes si existe una necesidad demostrada.
* Despliegue en infraestructura profesional.

La extracción de un módulo a un servicio independiente solo debe considerarse cuando exista una razón real, como:

* Necesidad de escalarlo por separado.
* Ciclos de despliegue incompatibles.
* Requisitos de aislamiento.
* Equipo propietario independiente.
* Tecnología específica imposible de integrar razonablemente.
* Problemas operativos medidos.

La posibilidad de extraer módulos debe mantenerse mediante límites claros, pero no debe pagarse por adelantado el coste completo de los microservicios.

---

# 28. Principio rector

Aether debe ser una base fiable para construir aplicaciones útiles, no una demostración de complejidad técnica.

Cada decisión debe favorecer, por este orden:

1. Seguridad y protección de datos.
2. Corrección del comportamiento.
3. Claridad.
4. Mantenibilidad.
5. Experiencia del usuario.
6. Facilidad operativa.
7. Rendimiento medido.
8. Escalabilidad futura.

Cuando una solución sencilla cumpla correctamente los requisitos, debe preferirse frente a una arquitectura más sofisticada sin beneficios actuales demostrables.
