<?php
declare(strict_types=1);

function read_env_file(string $filePath): array
{
    static $cache = [];

    if (isset($cache[$filePath])) {
        return $cache[$filePath];
    }

    if (!is_file($filePath)) {
        $cache[$filePath] = [];
        return $cache[$filePath];
    }

    $vars = [];
    $lines = file($filePath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === false) {
        $cache[$filePath] = [];
        return $cache[$filePath];
    }

    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#')) {
            continue;
        }

        $parts = explode('=', $line, 2);
        if (count($parts) !== 2) {
            continue;
        }

        $key = trim($parts[0]);
        $value = trim($parts[1]);
        $value = trim($value, " \t\n\r\0\x0B\"'");

        if ($key !== '') {
            $vars[$key] = $value;
        }
    }

    $cache[$filePath] = $vars;
    return $vars;
}

function env_value(array $fileEnv, string $key, ?string $alias = null): ?string
{
    $value = getenv($key);
    if ($value !== false) {
        return trim((string) $value);
    }

    if ($alias !== null) {
        $aliasValue = getenv($alias);
        if ($aliasValue !== false) {
            return trim((string) $aliasValue);
        }
    }

    if (array_key_exists($key, $fileEnv)) {
        return trim((string) $fileEnv[$key]);
    }

    if ($alias !== null && array_key_exists($alias, $fileEnv)) {
        return trim((string) $fileEnv[$alias]);
    }

    return null;
}

function get_db_connection(): PDO
{
    $fileEnv = read_env_file(dirname(__DIR__) . DIRECTORY_SEPARATOR . '.env');

    $host = env_value($fileEnv, 'ERP_DB_HOST') ?: '127.0.0.1';
    $port = env_value($fileEnv, 'ERP_DB_PORT') ?: '3306';
    $database = env_value($fileEnv, 'ERP_DB_NAME') ?: 'erp_helena';
    $user = env_value($fileEnv, 'ERP_DB_USER') ?: 'root';
    $password = env_value($fileEnv, 'ERP_DB_PASS', 'ERP_DB_PASSWORD') ?: '';

    $dsn = sprintf(
        'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
        $host,
        $port,
        $database
    );

    return new PDO(
        $dsn,
        $user,
        $password,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );
}
