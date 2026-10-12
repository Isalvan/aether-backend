# ADR-0001: Decisiones de identidad para el MVP

Estado: aceptada  
Fecha: 2026-09-16  
Autoridad: confirmación explícita del propietario

## Contexto

El flujo inicial de invitaciones necesitaba distinguir el estado de una cuenta, la reutilización de correo tras un soft delete y los límites de verificación y recuperación.

## Decisiones

1. Una cuenta creada mediante una invitación válida pasa directamente a `active`. `pending` queda reservado para futuras activaciones reales, como verificación de correo o aprobación administrativa.
2. Se mantienen los campos `name` y `password`. El correo es único entre cuentas no eliminadas; tras un soft delete puede reutilizarse explícitamente, conservando el histórico de la cuenta eliminada.
3. La verificación de correo y la recuperación de contraseña quedan fuera del MVP de F0.3. No se implementan flujos parciales de correo; mientras tanto, la gestión es administrativa.

## Consecuencias

- La aceptación exige una cuenta activa y no altera estados pendientes inexistentes.
- La unicidad del correo se implementa mediante un índice parcial sobre cuentas no eliminadas.
- La aceptación de invitación se bloquea por fila y se valida dentro de una transacción para impedir doble consumo concurrente.
- Los flujos HTTP de registro, sesión, verificación y recuperación siguen perteneciendo a F1/P2.
