# DATABASE.md - Definición del Esquema de Datos y Persistencia

## Visión General de la Base de Datos

Aether Backend utiliza **PostgreSQL 15+** como motor relacional de base de datos principal, suplementado por **Redis 7.4** para caché e hiper-rendimiento de colas internas, y **RabbitMQ 3.13** para mensajería asíncrona entre módulos y eventos de integración.

---

## Directivas de Diseño y Convenciones

### 1. Identificadores Primarios (UUIDv7)
- Todos los modelos y tablas relacionales del dominio Aether utilizan **UUIDv7** secuenciales como clave primaria.
- Definición en migraciones: `$table->uuid('id')->primary();`
- Claves foráneas asociadas: `$table->foreignUuid('user_id')->constrained();`
- Trait del modelo Eloquent: `Platform\System\Traits\HasUuidV7`

### 2. Estructura de Tablas Base

#### `users` (Platform Domain)
| Columna | Tipo | Restricciones | Descripción |
| :--- | :--- | :--- | :--- |
| `id` | `UUID` | `PRIMARY KEY` | Identificador único UUIDv7 |
| `name` | `VARCHAR(255)` | `NOT NULL` | Nombre completo del usuario |
| `email` | `VARCHAR(255)` | `UNIQUE, NOT NULL` | Correo electrónico principal |
| `email_verified_at` | `TIMESTAMP` | `NULLABLE` | Verificación de correo |
| `password` | `VARCHAR(255)` | `NOT NULL` | Contraseña cifrada |
| `remember_token` | `VARCHAR(100)` | `NULLABLE` | Token de sesión persistente |
| `created_at` | `TIMESTAMP` | `NOT NULL` | Fecha de creación |
| `updated_at` | `TIMESTAMP` | `NOT NULL` | Fecha de actualización |

#### `sessions`
| Columna | Tipo | Restricciones | Descripción |
| :--- | :--- | :--- | :--- |
| `id` | `VARCHAR(255)` | `PRIMARY KEY` | ID de sesión |
| `user_id` | `UUID` | `NULLABLE, INDEX` | Referencia al usuario (foreignUuid) |
| `ip_address` | `VARCHAR(45)` | `NULLABLE` | IP del cliente |
| `user_agent` | `TEXT` | `NULLABLE` | User agent del navegador |
| `payload` | `LONGTEXT` | `NOT NULL` | Datos de la sesión cifrados |
| `last_activity` | `INTEGER` | `INDEX` | Marca temporal unix |

---

## Reparto de Responsabilidades en Almacenamiento

- **PostgreSQL**: Estado persistente del sistema, modelos funcionales y relaciones relacionales.
- **Redis**: Caché de alto rendimiento y colas internas del framework Laravel (`database`/`redis`).
- **RabbitMQ**: Publicación y consumo de eventos de integración entre módulos (`rabbitmq`).
