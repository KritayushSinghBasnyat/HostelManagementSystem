<?php
/** Password helpers for temporary legacy credential migration. */
function hostel_password_algorithm(): string
{
    return defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT;
}

function hostel_password_hash(string $password): string
{
    $hash = password_hash($password, hostel_password_algorithm());
    if ($hash === false) {
        throw new RuntimeException('Password hashing failed.');
    }
    return $hash;
}

function hostel_password_is_php_hash(string $stored): bool
{
    $info = password_get_info($stored);
    return isset($info['algo']) && $info['algo'] !== null && $info['algo'] !== '';
}

function hostel_password_is_supported_legacy_plaintext(string $stored): bool
{
    if ($stored === '' || str_contains($stored, "\0")) {
        return false;
    }

    // Historical versions stored the submitted password literally. Reject common encoded
    // password formats so an unsupported digest is never treated as that literal password.
    if (str_starts_with($stored, '$')
        || preg_match('/^(?:md5|sha-?1|sha-?224|sha-?256|sha-?384|sha-?512|bcrypt|scrypt|pbkdf2)(?:[$:._-])/i', $stored)
        || preg_match('/^[a-f0-9]{32}$|^[a-f0-9]{40}$|^[a-f0-9]{56}$|^[a-f0-9]{64}$|^[a-f0-9]{96}$|^[a-f0-9]{128}$/i', $stored)
        || preg_match('/%[0-9a-f]{2}/i', $stored)) {
        return false;
    }

    $decoded = base64_decode($stored, true);
    if ($decoded !== false && base64_encode($decoded) === $stored) {
        return false;
    }

    return true;
}

function hostel_password_matches(string $stored, string $submitted): bool
{
    if (hostel_password_is_php_hash($stored)) {
        return password_verify($submitted, $stored);
    }
    // Temporary exact-match compatibility only for the historical literal-text storage format.
    return hostel_password_is_supported_legacy_plaintext($stored) && hash_equals($stored, $submitted);
}

function hostel_authenticate_and_upgrade_password(mysqli $db, string $table, int $accountId, string $stored, string $submitted): bool
{
    if (!in_array($table, ['userregistration', 'admin'], true) || $accountId < 1 || !hostel_password_matches($stored, $submitted)) {
        return false;
    }
    if (!hostel_password_is_php_hash($stored) || password_needs_rehash($stored, hostel_password_algorithm())) {
        try {
            $newHash = hostel_password_hash($submitted);
            $sql = "UPDATE {$table} SET password = ? WHERE id = ? AND password = ?";
            $stmt = $db->prepare($sql);
            $stmt->bind_param('sis', $newHash, $accountId, $stored);
            $stmt->execute();
            $updated = $stmt->affected_rows === 1;
            $stmt->close();
            if (!$updated) {
                error_log('Password upgrade did not update the authenticated account row.');
            }
        } catch (Throwable $error) {
            error_log('Password upgrade failed for an authenticated account.');
        }
    }
    return true;
}
