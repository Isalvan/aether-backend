<?php

declare(strict_types=1);

$autoload = dirname(__DIR__).'/vendor/autoload.php';

if (! is_file($autoload)) {
    throw new RuntimeException('Faltan dependencias: ejecuta composer install dentro del contenedor app.');
}

require $autoload;

$required = [
    'APP_ENV' => 'testing',
    'DB_CONNECTION' => 'pgsql',
    'DB_DATABASE' => 'aether_backend_testing',
    'DB_USERNAME' => 'aether_testing_user',
];

foreach ($required as $key => $expected) {
    if (getenv($key) !== $expected) {
        throw new RuntimeException("Ejecución abortada: {$key} no apunta al entorno aislado de pruebas.");
    }
}

$cachedConfig = dirname(__DIR__).'/bootstrap/cache/config.php';

if (is_file($cachedConfig)) {
    throw new RuntimeException('Ejecución abortada: elimina la caché de configuración antes de ejecutar pruebas.');
}

$host = getenv('DB_HOST') ?: 'postgres';
$port = getenv('DB_PORT') ?: '5432';
$database = getenv('DB_DATABASE');
$username = getenv('DB_USERNAME');
$password = getenv('DB_PASSWORD') ?: '';

try {
    $pdo = new PDO(
        "pgsql:host={$host};port={$port};dbname={$database}",
        $username,
        $password,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
    );

    $actualDatabase = $pdo->query('SELECT current_database()')->fetchColumn();
    $actualUser = $pdo->query('SELECT current_user')->fetchColumn();

    if ($actualDatabase !== $database || $actualUser !== $username) {
        throw new RuntimeException('La conexión efectiva no coincide con la base o usuario de pruebas autorizados.');
    }
} catch (Throwable $exception) {
    if ($exception instanceof RuntimeException) {
        throw $exception;
    }

    throw new RuntimeException('No se pudo verificar la conexión PostgreSQL aislada antes de migrar.', 0, $exception);
}
