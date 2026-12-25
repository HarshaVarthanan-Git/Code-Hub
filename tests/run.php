<?php
require __DIR__ . '/../config/database.php';
require __DIR__ . '/../lib/csrf.php';
require __DIR__ . '/../lib/passwords.php';
$checks = 0;
function check(bool $condition, string $message): void {
    global $checks;
    if (!$condition) { throw new RuntimeException($message); }
    $checks++;
}
function rejects(callable $operation): bool {
    try { $operation(); } catch (RuntimeException $error) { return true; }
    return false;
}
foreach (['DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USER', 'DB_PASSWORD'] as $key) { putenv($key); }
check(rejects(fn() => databaseConfig()), 'Missing configuration must fail closed');
putenv('DB_NAME=test_database'); putenv('DB_USER=test_user'); putenv('DB_PASSWORD=');
$config = databaseConfig();
check($config['host'] === '127.0.0.1' && $config['port'] === 3306, 'Local defaults');
check($config['password'] === '', 'Explicit empty local password is supported');
putenv('DB_PASSWORD=0');
check(databaseConfig()['password'] === '0', 'String zero is not treated as missing');
putenv('DB_PORT=3307');
check(databaseConfig()['port'] === 3307, 'Custom port');
foreach (['0', '65536', '-1', '3.5', '3306;dbname=other'] as $port) {
    putenv('DB_PORT=' . $port);
    check(rejects(fn() => databaseConfig()), 'Invalid port rejected');
}
putenv('DB_PORT=3306'); putenv('DB_NAME=app;host=other');
check(rejects(fn() => databaseConfig()), 'DSN delimiter rejected');
$_SESSION = [];
check(!csrfValid('anything'), 'No session token must fail');
$token = csrfToken();
check(strlen($token) === 64 && ctype_xdigit($token), 'Token format');
check(csrfToken() === $token, 'Forms share the session token');
check(csrfValid($token), 'Valid token accepted');
check(!csrfValid('wrong'), 'Incorrect token rejected');
check(!csrfValid([$token]), 'Array parameter rejected');
check(!csrfValid(null), 'Missing token rejected');
$_SESSION = [];
check(csrfToken() !== $token, 'Separate sessions receive different tokens');
check(verify_account_password('legacy', 'legacy'), 'Legacy password can be migrated');
check(!verify_account_password('wrong', 'legacy'), 'Wrong legacy password rejected');
$hash = password_hash('new-password', PASSWORD_DEFAULT);
check(verify_account_password('new-password', $hash), 'Hashed password accepted');
check(!verify_account_password('wrong', $hash), 'Wrong hashed password rejected');
check(account_password_needs_upgrade('legacy'), 'Legacy password needs upgrade');
check(!account_password_needs_upgrade($hash), 'Current hash does not need upgrade');
echo "Passed $checks configuration and CSRF checks.\n";
