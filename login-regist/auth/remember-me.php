<?php

const SW_REMEMBER_COOKIE_NAME = 'sooma_remember';
const SW_REMEMBER_DAYS = 7;

function sw_send_remember_cookie(string $value, int $expiresTimestamp): void
{
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['SERVER_PORT'] ?? null) == 443);

    setcookie(SW_REMEMBER_COOKIE_NAME, $value, [
        'expires'  => $expiresTimestamp,
        'path'     => '/',
        'secure'   => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

function sw_set_remember_me(PDO $pdo, int $userId): void
{
    $selector  = bin2hex(random_bytes(12));
    $validator = bin2hex(random_bytes(32));
    $tokenHash = hash('sha256', $validator);
    $expiresTs = time() + (86400 * SW_REMEMBER_DAYS);
    $expiresAt = gmdate('Y-m-d H:i:sP', $expiresTs);

    // Bersihkan token lama yang sudah kedaluwarsa milik user ini
    $cleanupStmt = $pdo->prepare(
        "DELETE FROM sooma_wellness.remember_tokens
         WHERE user_id = :user_id AND expires_at <= NOW()"
    );
    $cleanupStmt->execute([':user_id' => $userId]);

    $insertStmt = $pdo->prepare(
        "INSERT INTO sooma_wellness.remember_tokens (user_id, selector, token_hash, expires_at)
         VALUES (:user_id, :selector, :token_hash, :expires_at)"
    );
    $insertStmt->execute([
        ':user_id'    => $userId,
        ':selector'   => $selector,
        ':token_hash' => $tokenHash,
        ':expires_at' => $expiresAt,
    ]);

    sw_send_remember_cookie($selector . ':' . $validator, $expiresTs);
}

function sw_clear_remember_me(PDO $pdo): void
{
    $rawCookie = $_COOKIE[SW_REMEMBER_COOKIE_NAME] ?? '';

    if ($rawCookie !== '' && str_contains($rawCookie, ':')) {
        [$selector] = explode(':', $rawCookie, 2);
        if (ctype_xdigit($selector)) {
            $stmt = $pdo->prepare(
                "DELETE FROM sooma_wellness.remember_tokens WHERE selector = :selector"
            );
            $stmt->execute([':selector' => $selector]);
        }
    }

    unset($_COOKIE[SW_REMEMBER_COOKIE_NAME]);
    sw_send_remember_cookie('', time() - 3600);
}

function sw_check_remember_me(PDO $pdo): bool
{
    if (!empty($_SESSION['user_id'])) {
        return true;
    }

    $rawCookie = $_COOKIE[SW_REMEMBER_COOKIE_NAME] ?? '';
    if ($rawCookie === '' || !str_contains($rawCookie, ':')) {
        return false;
    }

    [$selector, $validator] = explode(':', $rawCookie, 2);
    if (!ctype_xdigit($selector) || !ctype_xdigit($validator)) {
        sw_clear_remember_me($pdo);
        return false;
    }

    try {
        $stmt = $pdo->prepare(
            "SELECT
                rt.token_id,
                rt.token_hash,
                u.user_id,
                u.name,
                u.email,
                u.phone_number,
                u.avatar_url,
                i.photo AS instructor_photo,
                r.role_name AS role
             FROM sooma_wellness.remember_tokens rt
             JOIN sooma_wellness.users u ON rt.user_id = u.user_id
             JOIN sooma_wellness.roles r ON u.role_id = r.role_id
             LEFT JOIN sooma_wellness.instructors i ON u.user_id = i.user_id
             WHERE rt.selector = :selector
               AND rt.expires_at > NOW()
             LIMIT 1"
        );
        $stmt->execute([':selector' => $selector]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$row || !hash_equals($row['token_hash'], hash('sha256', $validator))) {
            sw_clear_remember_me($pdo);
            return false;
        }

        $role = strtolower(trim($row['role'] ?? ''));
        if (!in_array($role, ['admin', 'customer', 'instructor'], true)) {
            sw_clear_remember_me($pdo);
            return false;
        }

        $newValidator = bin2hex(random_bytes(32));
        $newHash      = hash('sha256', $newValidator);
        $newExpiresTs = time() + (86400 * SW_REMEMBER_DAYS);

        $rotateStmt = $pdo->prepare(
            "UPDATE sooma_wellness.remember_tokens
             SET token_hash = :token_hash,
                 expires_at = :expires_at
             WHERE token_id = :token_id"
        );
        $rotateStmt->execute([
            ':token_hash' => $newHash,
            ':expires_at' => gmdate('Y-m-d H:i:sP', $newExpiresTs),
            ':token_id'   => $row['token_id'],
        ]);

        sw_send_remember_cookie($selector . ':' . $newValidator, $newExpiresTs);

        session_regenerate_id(true);

        $_SESSION['user_id'] = (int) $row['user_id'];
        $_SESSION['name']    = $row['name'];
        $_SESSION['email']   = $row['email'];
        $_SESSION['phone']   = $row['phone_number'];
        $_SESSION['role']    = $role;

        if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }

        $_SESSION['user'] = [
            'id'               => $row['user_id'],
            'user_id'          => $row['user_id'],
            'full_name'        => $row['name'],
            'name'             => $row['name'],
            'email'            => $row['email'],
            'phone'            => $row['phone_number'],
            'phone_number'     => $row['phone_number'],
            'role'             => $row['role'],
            'avatar_url'       => $row['avatar_url'],
            'instructor_photo' => $row['instructor_photo'] ?? null,
        ];

        return true;
    } catch (Throwable $e) {
        error_log('REMEMBER ME ERROR: ' . $e->getMessage());
        return false;
    }
}