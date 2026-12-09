<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once dirname(__DIR__, 2) . '/login-regist/connection.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'message' => 'Method not allowed']);
    exit;
}

$csrfSession = (string) ($_SESSION['csrf_token'] ?? '');
$csrfHeader  = (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
$rawBody     = file_get_contents('php://input');
$decoded     = json_decode($rawBody ?: '[]', true);
$input       = is_array($decoded) && !empty($decoded) ? $decoded : $_POST;
$csrfInput   = (string) ($input['csrf_token'] ?? '');

if ($csrfSession !== '' && !hash_equals($csrfSession, $csrfHeader ?: $csrfInput)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'message' => 'Invalid CSRF token']);
    exit;
}

$idRaw     = trim((string) ($input['id'] ?? $input['booking_id'] ?? ''));
$bookingId = (int) preg_replace('/\D+/', '', $idRaw);
$attended  = filter_var($input['is_attended'] ?? $input['attended'] ?? false, FILTER_VALIDATE_BOOLEAN);

if ($bookingId <= 0) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'message' => 'Invalid booking ID']);
    exit;
}

if (!isset($pdo) || !($pdo instanceof PDO)) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'message' => 'Database connection unavailable']);
    exit;
}

try {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $pdo->exec('SET search_path TO sooma_wellness, public');

    $sql = $attended
        ? "UPDATE bookings
              SET is_attended = true,
                  checked_in_at = COALESCE(checked_in_at, clock_timestamp())
            WHERE booking_id = :booking_id
            RETURNING booking_id, is_attended, checked_in_at"
        : "UPDATE bookings
              SET is_attended = false,
                  checked_in_at = NULL
            WHERE booking_id = :booking_id
            RETURNING booking_id, is_attended, checked_in_at";

    $stmt = $pdo->prepare($sql);
    $stmt->execute([':booking_id' => $bookingId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$row) {
        http_response_code(404);
        echo json_encode(['ok' => false, 'message' => 'Booking not found']);
        exit;
    }

    $isNowAttended = in_array($row['is_attended'], [true, 't', 'true', 1, '1'], true);

    echo json_encode([
        'ok'            => true,
        'id'            => (string) $row['booking_id'],
        'booking_id'    => (int) $row['booking_id'],
        'is_attended'   => $isNowAttended,
        'checked_in_at' => $row['checked_in_at'],
    ]);
} catch (Throwable $e) {
    error_log('[update-attendance] ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'message' => 'Database error while updating attendance']);
}