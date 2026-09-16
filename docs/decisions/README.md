# Decisiones y preguntas abiertas

Revisión: 2026-09-16. Las decisiones de producto vigentes están en PROJECT. Aquí se registran discrepancias y decisiones aún necesarias; no son permiso para modificar el código ni requisitos nuevos aceptados.

## Orden confirmado

El propietario confirmó el 2026-09-16: primer hito con invitaciones y contraseña; Google después. Reflejado en PLAN. La arquitectura existente mantiene monolito modular, Platform/Flowt/Zenith, sesión de primera parte y migración Flowt antes de Zenith.

## Pendientes

| ID | Pregunta | Propuesta para evaluar | Cuándo resolver |
| --- | --- | --- | --- |
| D-01 | ¿Qué representa pending y cuándo se activa? | Evitar confundir invitación sin cuenta con cuenta pendiente; definir si falta verificar correo o aprobación y sus transiciones | F0.3, antes de registro |
| D-02 | ¿Nombres de campos y reutilización de correo tras borrado? | Mantener name/password de Laravel; conservar unicidad global hasta definir recuperación y purga; corregir diseño si se acepta | F0.3, antes de nuevas migraciones de identidad |
| D-03 | ¿Verificación y recuperación de correo en el MVP? | Separar notificaciones de producto de correo de seguridad; definir mecanismo, proveedor o procedimiento administrativo, prueba de propiedad y caducidad | Antes de abrir acceso real y del flujo afectado |
| D-04 | ¿Cuándo actualizar PHP/Laravel? | Mantener runtime actual durante F0; evaluar compatibilidad y migración en tarea separada | Antes de cambiar dependencias/runtime |
| D-05 | ¿Qué trabajos van a Redis o RabbitMQ? | Reservar RabbitMQ para integración relevante y outbox; documentar si Redis mantiene trabajos internos concretos | Antes del primer worker de negocio |
| D-06 | ¿Cuál es la fuente OpenAPI? | Adoptar atributos PHP y generación reproducible, o YAML como fuente única con pipeline explícito; evitar edición manual de tres copias | I1 |
| D-07 | ¿Dónde y con qué objetivos se despliega? | Concretar dominios, HTTPS, host, backups, retención y recuperación sin asumir proveedores | Antes del primer despliegue real |

F0.1 y F0.2 pueden avanzar sin resolver todas estas preguntas. No preguntar decisiones de fases lejanas como requisito para cada tarea.

## Registro ADR

Un ADR registra contexto, alternativas, decisión y consecuencias. Usar [TEMPLATE.md](TEMPLATE.md), nombre `NNNN-descripcion.md` y estado `propuesta`, `aceptada`, `rechazada` o `sustituida`.

Una propuesta solo pasa a aceptada con evidencia de la decisión del propietario o dentro de una elección técnica rutinaria autorizada y coherente con PROJECT. Citar fecha y motivo; actualizar la especificación afectada. No crear ADR aceptados retroactivamente inventando conversaciones.
