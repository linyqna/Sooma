<?php

declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

header('Content-Type: application/json; charset=utf-8');

require_once dirname(__DIR__, 2) . '/login-regist/connection.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Method not allowed']);
    exit;
}

if (
    !isset($_SESSION['user_id'])
    || strtolower(trim((string) ($_SESSION['role'] ?? ''))) !== 'admin'
) {
    http_response_code(403);
    echo json_encode([
        'success' => false,
        'message' => 'Forbidden. Admin access is required.',
        'reason'  => 'admin_required',
    ]);
    exit;
}

$csrf = (string) ($_POST['csrf_token'] ?? '');
if (empty($_SESSION['csrf_token']) || !hash_equals((string) $_SESSION['csrf_token'], $csrf)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Invalid CSRF token', 'reason' => 'csrf_invalid']);
    exit;
}

$bookingId = (int) ($_POST['booking_id'] ?? 0);
if ($bookingId <= 0) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Invalid booking ID']);
    exit;
}

try {
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('SET search_path TO sooma_wellness, public');
    $pdo->beginTransaction();

    $stInfo = $pdo->prepare("
        select b.schedule_id,
               coalesce(cs.class_type, b.class_type, '') as class_type
          from sooma_wellness.bookings b
          left join sooma_wellness.class_schedules cs on cs.schedule_id = b.schedule_id
         where b.booking_id = :id
           for update of b
    ");
    $stInfo->execute([':id' => $bookingId]);
    $bookingRow = $stInfo->fetch(PDO::FETCH_ASSOC);

    $pdo->prepare("DELETE FROM sooma_wellness.booking_attendees WHERE booking_id = :id")
        ->execute([':id' => $bookingId]);

    $stmt = $pdo->prepare("DELETE FROM sooma_wellness.bookings WHERE booking_id = :id");
    $stmt->execute([':id' => $bookingId]);
    $deleted = ($stmt->rowCount() === 1);

    if ($deleted && $bookingRow && strcasecmp((string) $bookingRow['class_type'], 'Private') === 0 && !empty($bookingRow['schedule_id'])) {
        $pdo->prepare("
            DELETE FROM sooma_wellness.class_schedules
             WHERE schedule_id = :sid
               AND lower(coalesce(class_type, '')) = 'private'
               AND not exists (
                   select 1 from sooma_wellness.bookings where schedule_id = :sid
               )
        ")->execute([':sid' => (int) $bookingRow['schedule_id']]);
    }

    $pdo->commit();
    echo json_encode(['success' => $deleted]);
} catch (Throwable $ex) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('[delete-booking] ' . $ex->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'message' => 'Failed to delete booking.']);
}