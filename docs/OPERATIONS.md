# Operación y despliegue

Estado: requisitos y preparación pendientes. Este documento no es un runbook de producción ya validado. El Compose actual es local y expone PostgreSQL, Redis y RabbitMQ al host.

## Arquitectura prevista

Infraestructura doméstica inicial, trasladable a VPS. Caddy para HTTPS público; aplicación PHP, proxy HTTP cuando sea necesario, scheduler, workers, PostgreSQL, Redis y RabbitMQ privados. Hoy Compose solo define app, Nginx y los tres servicios de datos.

## Puerta previa al primer despliegue (Fase 6)

- Resolver D-07: host, dominios, acceso público, responsables y objetivos de recuperación.
- Crear configuración específica de producción: imágenes/versiones controladas, secretos separados, APP_DEBUG false, HTTPS y servicios privados.
- Definir workers/scheduler, reinicios, parada ordenada y comprobaciones de disponibilidad.
- Autenticación, permisos y auditoría verificados; errores públicos sin información interna.
- Ensayar migraciones y reversión/avance con datos de prueba representativos.
- Copia cifrada externa y restauración demostrada; conservar claves necesarias para descifrar datos.
- Sentry filtrado y comprobación externa de disponibilidad; correlación y logs sin datos privados.
- Documentar versión desplegada y pruebas posteriores de salud y recorrido de usuario.

No extrapolar los puertos, credenciales ni bind mounts del entorno local a producción.

## Backup y recuperación a concretar

Antes de datos reales fijar frecuencia, retención, destino externo, cifrado, custodia de claves, pérdida máxima tolerable de datos y tiempo máximo de recuperación. Probar restauración en entorno separado y documentar fecha, versión, duración y validación de recuentos/datos. Una copia existente no acredita recuperación.

## Procedimiento de release que deberá validarse

1. Identificar versión, migraciones, compatibilidad y respaldo recuperable.
2. Aplicar estrategia de mantenimiento si el cambio requiere detener escrituras.
3. Desplegar imagen y ejecutar migraciones aprobadas en el destino comprobado.
4. Reiniciar workers cuando corresponda; comprobar salud y flujos críticos.
5. Registrar resultado; ante fallo ejecutar el plan de reversión o avance previamente ensayado.

No prometer que todas las migraciones permiten rollback. Cambios de esquema y datos pueden requerir avanzar con una corrección. No restaurar backups sobre datos reales sin alcance explícito.

## Corte desde Firebase

Importación dry-run, conciliación aceptada, respaldo, ventana de corte, prevención de doble escritura, recorrido frontend y plan de vuelta. Conservar fuente inmutable. Flowt antes de Zenith. El desarrollo y corte de cada frontend requieren una tarea propia.
