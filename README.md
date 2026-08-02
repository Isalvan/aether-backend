# ⚡ Aether Backend

Aether Backend es el núcleo modular API RESTful construido con **Laravel 12/13 (PHP 8.4/8.5)** bajo una arquitectura de **Monolito Modular** (`Platform`, `Flowt`, `Zenith`).

---

## 🚀 Requisitos Previos

- **Docker Desktop** (con Docker Engine y Docker Compose).
- **Git**.

---

## 🛠️ Instalación y Arranque Rápido

1. **Clonar el repositorio**:
   ```bash
   git clone https://github.com/Isalvan/aether-backend.git
   cd aether-backend
   ```

2. **Configurar variables de entorno**:
   ```bash
   cp .env.example .env
   ```

3. **Levantar el entorno con Docker**:
   ```bash
   docker compose up -d --build
   ```

4. **Ejecutar Migraciones y Seeds**:
   ```bash
   docker compose exec app php artisan migrate
   ```

---

## 🧪 Pruebas y Análisis Estático

- **Ejecutar Pruebas Unitarias e Integración (Pest)**:
  ```bash
  docker compose exec app ./vendor/bin/pest
  ```

- **Ejecutar Análisis Estático de Código (Larastan Nivel 5)**:
  ```bash
  docker compose exec app ./vendor/bin/phpstan analyse
  ```

- **Formatear Código con Laravel Pint**:
  ```bash
  docker compose exec app ./vendor/bin/pint
  ```

---

## 🌐 Endpoints y Documentación Swagger

- **Swagger UI**: [http://localhost:8000/api/documentation](http://localhost:8000/api/documentation)
- **Health Check Endpoint**: [http://localhost:8000/api/v1/health](http://localhost:8000/api/v1/health)
- **Laravel Up Health Check**: [http://localhost:8000/up](http://localhost:8000/up)

---

## 🔌 Servicios y Puertos Locales

| Servicio | Puerto Host | Descripción |
| :--- | :--- | :--- |
| **Nginx Web** | `8000` | Servidor HTTP / Reverse Proxy |
| **PostgreSQL** | `5432` | Base de datos relacional (v15) |
| **Redis** | `6379` | Caché y Queue interna (v7.4) |
| **RabbitMQ** | `5672` | Broker de eventos de integración |
| **RabbitMQ Dashboard**| `15672` | Panel de gestión Web de RabbitMQ |
