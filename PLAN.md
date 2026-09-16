# Plan de desarrollo

Revisado: 2026-09-16. Desglosa las seis fases de [PROJECT.md](PROJECT.md). Los IDs son locales, no números de issues. El plan no autoriza ejecutar todas las fases en una sesión.

Orden del primer hito confirmado por el propietario: **invitaciones y contraseña primero; Google después**.

## Método

Una tarea pequeña y un hito de producto activo. Cumplir criterios, verificar y actualizar [STATUS.md](STATUS.md). Distinguir implementado, verificado e integrado. No iniciar Flowt/Zenith antes de sus dependencias.

## F0 — Base verificable

| ID | Trabajo | Terminado cuando |
| --- | --- | --- |
| F0.1 | Aislar PostgreSQL de pruebas | Base exclusiva, configuración efectiva y cachés comprobadas; suite no toca desarrollo; procedimiento reproducible |
| F0.2 | Verificar fundamentos e invitaciones | Docker inicia; migraciones en base aislada; Pest, Larastan y Pint comprobados; resultados registrados (verificación local 2026-09-16) |
| F0.3 | Cerrar diferencias de Identity | D-01, D-02 y D-03 resueltas; revisados expiración, doble consumo y concurrencia de invitaciones (verificación local 2026-09-16) |
| F0.4 | Preparar integración existente | Rama de invitaciones revisada y verificaciones adjuntas; consultar PR si se trabaja con GitHub; registrar integración cuando ocurra |

No actualizar todo el framework como requisito implícito. Usar el código actual como punto de partida.

## F1 — Identity MVP

Depende de F0.1–F0.3. Resultado: un invitado crea cuenta, entra, consulta su identidad y sale mediante sesión de primera parte. Google queda para F2. No equivale a autorización de producción.

| ID | Trabajo | Criterios de aceptación |
| --- | --- | --- |
| I1 | Contrato y Sanctum | OpenAPI definido; dominios explícitos; cookies, CSRF y CORS probados |
| I2 | Registro invitado | Registro cerrado; correo/token coinciden; cuenta y consumo atómicos; token no reutilizable; errores sin enumeración; hash de contraseña; roles del cliente rechazados/ignorados (verificado localmente 2026-09-16) |
| I3 | Login, identidad, logout | Rotación al entrar, invalidación al salir, identidad mínima, rate limiting, fallos de credenciales y acceso anónimo probados (verificado localmente 2026-09-16) |
| I4 | Estados y sesiones | Disabled/deleted bloquean también sesiones previas; pending según D-01; restauración sin reactivar credenciales antiguas |
| I5 | Bootstrap y auditoría | Primer admin por proceso explícito y repetible; último admin protegido; acciones sensibles auditadas sin secretos |
| I6 | Cierre | Pruebas API, negativas y aislamiento; contrato y recorrido manual documentados; calidad verificada |

La política de correo/verificación/recuperación D-03 se define antes de abrir acceso real.

## F2 — Platform

Depende de F1; cada fila es una entrega independiente.

| ID | Trabajo | Criterio de salida |
| --- | --- | --- |
| P1 | Google e identidades | provider/subject, admisión cerrada, state/callback validados, vinculación explícita y conflictos probados |
| P2 | Seguridad de cuenta | Establecer/cambiar contraseña, recuperación y verificación según D-03; caducidad, uso único y revocación probados |
| P3 | Catálogo y acceso | Disponibilidad/asignación/activación distinguidas; deshabilitar bloquea API; desinstalar conserva datos; aislamiento probado |
| P4 | Administración | API de usuarios, invitaciones, estados, roles y apps autorizada y auditada; sin acceso implícito a datos privados |
| P5 | CRM mínimo | Contrato para frontend separado; frontend requiere alcance propio; recorrido admin comprobado |

## F3 — Infraestructura asíncrona

Depende de Platform estable. Contenedor RabbitMQ existente no completa la fase.

1. Envelope versionado: ID, productor, tipo, fecha, correlación y payload mínimo.
2. Cambio y outbox en una transacción; publicación recuperable por worker.
3. Consumo idempotente, reintentos limitados y cola de fallos.
4. Fallos visibles y reproceso autorizado/auditado.
5. Notificaciones internas por contrato común, aislamiento y lectura.

Salida: pruebas de rollback, duplicados, caída del broker y reproceso sin efectos duplicados; workers y scheduler documentados.

## F4 — Flowt

Depende de Platform, auditoría, pruebas aisladas y backups restaurables. Verificar legacy antes de fijar el [diseño de datos](docs/database/database.md).

1. Inventariar carteras, movimientos, transferencias, compensaciones, suscripciones y correos.
2. Carteras y libro de movimientos: importes exactos, moneda, saldos reconstruibles, aislamiento y concurrencia.
3. Deuda, compensaciones y suscripciones en entregas separadas.
4. Correos: credenciales protegidas, idempotencia y revisión previa cuando corresponda.
5. Importador dry-run, reiniciable e idempotente; conciliación de saldos/recuentos e informe de diferencias.
6. Integración frontend y corte de escrituras con respaldo y reversión ensayados.

Salida: conciliación aceptada explícitamente, pruebas financieras y aislamiento, restauración demostrada y contrato frontend comprobado. Nunca borrar fuentes automáticamente.

## F5 — Zenith

Depende de Platform y Flowt estabilizados según el orden de producto.

1. Verificar catálogo y legacy; resolver ejercicios ambiguos sin fusiones automáticas.
2. Ejercicios, rutinas y planificación.
3. Entrenamientos, series, cardio y peso; snapshots históricos y concurrencia del borrador.
4. Estadísticas, marcas y logros reconstruibles.
5. Importación dry-run, informes, recuentos, reversión y recorrido frontend.

Salida: historia preservada, métricas conciliadas, aislamiento y recuperación de borradores probados.

## F6 — Integración

Automatizaciones concretas por código; contratos Flowt–Zenith sin tablas cruzadas; hub y administración operativa. Cada automatización requiere reglas de producto explícitas, idempotencia y trazabilidad.

Antes de cualquier despliegue real se aplica [OPERATIONS.md](docs/OPERATIONS.md): HTTPS, servicios privados, backup restaurado, observabilidad filtrada y rollback. Esta puerta aplica aunque se despliegue antes de F6.

## Reanudar

**Siguiente: F0.1; después F0.2.** [Decisiones D-01 a D-07](docs/decisions/README.md) antes de sus tareas dependientes. Ninguna fase figura completada porque no se han certificado todos sus criterios.
