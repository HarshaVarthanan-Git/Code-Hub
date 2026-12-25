<?php
// Process environment only: the application never serves or parses a .env file.
function databaseConfig(): array
{
    $required = static function (string $name, bool $allowEmpty = false): string {
        $value = getenv($name);
        if ($value === false || (!$allowEmpty && $value === '')) {
            throw new RuntimeException('Missing environment variable: ' . $name);
        }
        return $value;
    };
    $port = getenv('DB_PORT');
    if ($port === false || $port === '') { $port = '3306'; }
    if (!ctype_digit($port) || (int) $port < 1 || (int) $port > 65535) {
        throw new RuntimeException('DB_PORT must be between 1 and 65535.');
    }
    $host = getenv('DB_HOST') ?: '127.0.0.1';
    $name = $required('DB_NAME');
    if (strpbrk($host . $name, ";\r\n\0") !== false) {
        throw new RuntimeException('Invalid database host or name.');
    }
    return ['host' => $host, 'port' => (int) $port, 'name' => $name,
        'user' => $required('DB_USER'), 'password' => $required('DB_PASSWORD', true)];
}
