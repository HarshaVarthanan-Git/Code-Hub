<?php
declare(strict_types=1);

/** Verify legacy accounts once so the caller can replace their stored plaintext. */
function verify_account_password(string $password, string $stored): bool
{
    if (password_get_info($stored)['algo'] !== null) {
        return password_verify($password, $stored);
    }
    return hash_equals($stored, $password);
}

function account_password_needs_upgrade(string $stored): bool
{
    return password_get_info($stored)['algo'] === null ||
        password_needs_rehash($stored, PASSWORD_DEFAULT);
}
