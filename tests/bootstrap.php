<?php

declare(strict_types=1);

$autoload = dirname(__DIR__).'/vendor/autoload.php';

if (! is_file($autoload)) {
    throw new RuntimeException('Faltan dependencias: ejecuta composer install dentro del contenedor app.');
}

require $autoload;

// Fijar el destino seguro antes de que Laravel o RefreshDatabase se inicialicen.
putenv('APP_ENV=testing');
putenv('DB_CONNECTION=pgsql');
putenv('DB_DATABASE=aether_backend_testing');
putenv('DB_USERNAME=aether_testing_user');
putenv('DB_PASSWORD=testing_only_secret');

$required = [
    'APP_ENV' => 'testing',
    'DB_CONNECTION' => 'pgsql',
    'DB_DATABASE' => 'aether_backend_testing',
    'DB_USERNAME' => 'aether_testing_user',
];

$environment = static function (string $key, ?string $default = null): ?string {
    $value = getenv($key);

    if ($value !== false) {
        return $value;
    }

    return $_ENV[$key] ?? $_SERVER[$key] ?? $default;
};

foreach ($required as $key => $expected) {
    if ($environment($key) !== $expected) {
        throw new RuntimeException("Ejecución abortada: {$key} no apunta al entorno aislado de pruebas.");
    }
}

$cachedConfig = dirname(__DIR__).'/bootstrap/cache/config.php';

if (is_file($cachedConfig)) {
    throw new RuntimeException('Ejecución abortada: elimina la caché de configuración antes de ejecutar pruebas.');
}

$host = $environment('DB_HOST', 'postgres');
$port = $environment('DB_PORT', '5432');
$database = $environment('DB_DATABASE');
$username = $environment('DB_USERNAME');
$password = $environment('DB_PASSWORD', '');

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
