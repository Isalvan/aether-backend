# Instrucciones para agentes de IA

Aplican a todo `aether-backend`. Las instrucciones explícitas del propietario para la tarea tienen prioridad. Este repositorio no autoriza cambios en los frontends vecinos.

## Lo vigente

- En producción en el VPS (`api.aetherhub.es`). **Cada push a `main` despliega solo** cuando pasa la CI.
- Las imágenes se construyen en GitHub. Nunca se compila en el VPS.
- Una rama por PR. Alvaro no revisa el código: se fusiona con la CI en verde y con su permiso para desplegar.
- No hay registro abierto. Se entra con invitación por correo.
- El login vuelve a la app de la que se vino: la dirección sale del catálogo (`frontend_url`), nunca escrita a mano. Al publicar una app, se prueba su login real.
- Los contratos MCP de Flowt y Zenith (`resources/mcp/*-worker-tools.json`) conservan los nombres y argumentos de siempre. Lo nuevo se añade al final.
- Los apuntes contables no se editan: se anulan o se corrigen con otro apunte.

## Lectura y fuentes de verdad

No leas estos documentos enteros: son largos. Busca en ellos (`rg`) la parte del módulo que vas a tocar. El índice de referencias está en [docs/README.md](docs/README.md).

- `PROJECT.md`: producto y arquitectura objetivo.
- `STATUS.md`: fotografía fechada; comprobar que sigue vigente. Lo que diga sobre dónde se ejecuta o sobre Firebase puede estar viejo: manda «Lo vigente».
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

No desplegar, fusionar ni migrar datos reales por el hecho de completar una tarea.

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

## Antes de programar
- Haz lo que se pide y nada más. Mira cómo está resuelto ya en el repo antes de añadir una dependencia, una capa o una abstracción.
- El porqué de las decisiones está en el repo privado `Isalvan/aether-vault`. Entra por su `INDICE.md`, sigue al índice de este proyecto (`indice/aether-backend.md`) y abre solo la nota que necesites. En el PC y el VPS está clonado junto a los demás repos; en la nube, añádelo a la sesión.
- En dinero, login o datos, pregunta antes a Alvaro qué tiene que pasar en cada situación, con ejemplos. Sus respuestas se apuntan en el vault y cada una tiene un test con su código en el nombre (`BACKEND-…-1`). Se escribe el test antes que el código, tiene que fallar primero, y no se borra ni se cambia sin que él cambie la regla.

## Al terminar
- Deja una línea `Decisiones:` en tu último mensaje y en la descripción de la PR, con lo que haya decidido Alvaro, o `Decisiones: ninguna`. Sin ella, la PR sale en rojo.
- Una decisión nueva se apunta en el vault (su `AGENTS.md` dice cómo). Si cambia una regla de este archivo, cámbiala también aquí.
- Conversación, documentación, commits y PRs en español. Commits a nombre de Alvaro, sin `Co-Authored-By`.
- Di qué has probado de verdad y qué no.
