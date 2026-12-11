<?php

declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

header('Content-Type: application/json; charset=utf-8');

if (
    !isset($_SESSION['user_id'])
    || strtolower(trim((string) ($_SESSION['role'] ?? ''))) !== 'admin'
) {
    http_response_code(403);
    echo json_encode([
        'error'   => 'Forbidden. Admin access is required.',
        'message' => 'Forbidden. Admin access is required.',
        'reason'  => 'admin_required',
    ]);
    exit;
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

require_once dirname(__DIR__, 2) . '/login-regist/connection.php';
require_once dirname(__DIR__, 2) . '/includes/dashboard-service.php';

try {
    echo json_encode(
        getDashboardPayload($pdo, $_SESSION['csrf_token']),
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
    );
} catch (Throwable $ex) {
    error_log('[dashboard-data] ' . $ex->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Failed to load dashboard data.']);
}