<?php
require_once __DIR__ . '/config/pdo.php';
try {
    $pdo = connectDatabase();
} catch (Throwable $error) {
    http_response_code(503);
    exit('Database unavailable. Check the server configuration.');
}
