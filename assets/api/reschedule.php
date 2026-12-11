<?php

declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

header('Content-Type: application/json; charset=utf-8');

require_once dirname(__DIR__, 2) . '/login-regist/connection.php';

function jsonResponse(array $payload, int $statusCode = 200): void
{
    http_response_code($statusCode);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function isPrivateClassType(mixed $classType): bool
{
    return stripos((string) $classType, 'private') !== false;
}

function pgBool(mixed $value): bool
{
    if (is_bool($value)) {
        return $value;
    }
    return in_array(strtolower(trim((string) $value)), ['1', 't', 'true', 'y', 'yes', 'on'], true);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    jsonResponse(['success' => false, 'message' => 'Method not allowed.'], 405);
}

$userId = $_SESSION['user_id']
    ?? $_SESSION['id']
    ?? ($_SESSION['user']['user_id'] ?? ($_SESSION['user']['id'] ?? null));

if (!$userId) {
    jsonResponse(['success' => false, 'message' => 'Session expired. Please log in again.'], 401);
}

$csrfToken = (string) ($_POST['csrf'] ?? $_POST['csrf_token'] ?? '');
if (empty($_SESSION['csrf']) || !hash_equals((string) $_SESSION['csrf'], $csrfToken)) {
    jsonResponse(['success' => false, 'message' => 'Invalid security token. Please refresh the page.'], 403);
}

$bookingId     = (int) ($_POST['booking_id'] ?? 0);
$newScheduleId = (int) ($_POST['new_schedule_id'] ?? $_POST['schedule_id'] ?? 0);

if ($bookingId <= 0 || $newScheduleId <= 0) {
    jsonResponse(['success' => false, 'message' => 'Invalid booking or schedule selection.'], 400);
}

if (!isset($pdo) || !($pdo instanceof PDO)) {
    jsonResponse(['success' => false, 'message' => 'Database connection is unavailable.'], 500);
}

try {
    $pdo->exec("set search_path to sooma_wellness, public");
    $pdo->beginTransaction();

    $stmtBooking = $pdo->prepare("
        select
            b.booking_id,
            b.schedule_id,
            b.reschedule_schedule_id,
            b.booking_status,
            b.is_rescheduled
        from bookings b
        join customers c on b.customer_id = c.customer_id
        where b.booking_id = :booking_id
          and c.user_id = :user_id
        for update of b
    ");
    $stmtBooking->execute([
        ':booking_id' => $bookingId,
        ':user_id'    => (int) $userId,
    ]);
    $booking = $stmtBooking->fetch(PDO::FETCH_ASSOC);

    if (!$booking) {
        $pdo->rollBack();
        jsonResponse(['success' => false, 'message' => 'Booking not found.'], 404);
    }

    if (strtolower((string) $booking['booking_status']) !== 'confirmed') {
        $pdo->rollBack();
        jsonResponse(['success' => false, 'message' => 'Only confirmed bookings can be rescheduled.'], 422);
    }

    if (pgBool($booking['is_rescheduled'] ?? false)) {
        $pdo->rollBack();
        jsonResponse(['success' => false, 'message' => 'This booking has already been rescheduled once.'], 422);
    }

    $currentScheduleId = (int) ($booking['reschedule_schedule_id'] ?: $booking['schedule_id']);
    if ($currentScheduleId === $newScheduleId) {
        $pdo->rollBack();
        jsonResponse(['success' => false, 'message' => 'Please choose a different schedule from your current slot.'], 422);
    }

    $tz          = new DateTimeZone('Asia/Jakarta');
    $todayWib    = new DateTimeImmutable('today', $tz);
    $tomorrowWib = $todayWib->modify('+1 day');

    $stmtCurSched = $pdo->prepare("
        select class_type, schedule_date
        from class_schedules
        where schedule_id = :schedule_id
    ");
    $stmtCurSched->execute([':schedule_id' => $currentScheduleId]);
    $curSched = $stmtCurSched->fetch(PDO::FETCH_ASSOC);

    if (!$curSched) {
        $pdo->rollBack();
        jsonResponse(['success' => false, 'message' => 'Current class schedule not found.'], 404);
    }

    if (isPrivateClassType($curSched['class_type'] ?? '')) {
        $pdo->rollBack();
        jsonResponse(['success' => false, 'message' => 'Private sessions cannot be rescheduled.'], 422);
    }

    $curDay = DateTimeImmutable::createFromFormat('!Y-m-d', (string) ($curSched['schedule_date'] ?? ''), $tz);
    if (!$curDay || $curDay < $tomorrowWib) {
        $pdo->rollBack();
        jsonResponse([
            'success' => false,
            'message' => 'Same-day or past classes can no longer be rescheduled.',
        ], 422);
    }

    $stmtAtt = $pdo->prepare("
        select greatest(count(attendee_id), 1) as qty
        from booking_attendees
        where booking_id = :booking_id
    ");
    $stmtAtt->execute([':booking_id' => $bookingId]);
    $neededSpots = max(1, (int) $stmtAtt->fetchColumn());

    $stmtTarget = $pdo->prepare("
        select
            schedule_id,
            class_type,
            schedule_date,
            start_time,
            member_slot
        from class_schedules
        where schedule_id = :schedule_id
        for update
    ");
    $stmtTarget->execute([':schedule_id' => $newScheduleId]);
    $targetSched = $stmtTarget->fetch(PDO::FETCH_ASSOC);

    if (!$targetSched) {
        $pdo->rollBack();
        jsonResponse(['success' => false, 'message' => 'Target class schedule not found.'], 404);
    }

    if (isPrivateClassType($targetSched['class_type'] ?? '')) {
        $pdo->rollBack();
        jsonResponse(['success' => false, 'message' => 'Cannot reschedule into a private session.'], 422);
    }

    $targetDay = DateTimeImmutable::createFromFormat('!Y-m-d', (string) ($targetSched['schedule_date'] ?? ''), $tz);
    if (!$targetDay || $targetDay < $tomorrowWib) {
        $pdo->rollBack();
        jsonResponse([
            'success' => false,
            'message' => 'Rescheduling is only available for classes starting tomorrow (H+1) or later. Same-day scheduling is closed.',
        ], 422);
    }

    $stmtDup = $pdo->prepare("
        select b2.booking_id
        from bookings b2
        join customers c2 on c2.customer_id = b2.customer_id
        where c2.user_id = :user_id
          and b2.booking_id <> :booking_id
          and lower(coalesce(b2.booking_status, '')) in ('waiting_payment', 'waiting_verification', 'confirmed')
          and not (
              lower(coalesce(b2.booking_status, '')) = 'waiting_payment'
              and b2.expires_at is not null
              and b2.expires_at <= clock_timestamp()
          )
          and coalesce(b2.reschedule_schedule_id, b2.schedule_id) = :schedule_id
        limit 1
    ");
    $stmtDup->execute([
        ':user_id'     => (int) $userId,
        ':booking_id'  => $bookingId,
        ':schedule_id' => $newScheduleId,
    ]);
    if ($stmtDup->fetchColumn() !== false) {
        $pdo->rollBack();
        jsonResponse([
            'success' => false,
            'message' => 'You already have an active booking in the selected class. Please choose a different schedule.',
        ], 409);
    }

    $stmtBooked = $pdo->prepare("
        select coalesce(sum(sub.qty), 0) as total_booked
        from (
            select
                b2.booking_id,
                greatest(count(ba2.attendee_id), 1) as qty
            from bookings b2
            left join booking_attendees ba2 on b2.booking_id = ba2.booking_id
            where coalesce(b2.reschedule_schedule_id, b2.schedule_id) = :schedule_id
              and b2.booking_id <> :booking_id
              and lower(coalesce(b2.booking_status, '')) not in ('cancelled', 'rejected', 'expired', 'past_due', 'overdue')
              and not (
                  lower(coalesce(b2.booking_status, '')) = 'waiting_payment'
                  and b2.expires_at is not null
                  and b2.expires_at <= clock_timestamp()
              )
            group by b2.booking_id
        ) sub
    ");
    $stmtBooked->execute([
        ':schedule_id' => $newScheduleId,
        ':booking_id'  => $bookingId,
    ]);
    $totalBooked = (int) $stmtBooked->fetchColumn();
    $capacity    = (int) ($targetSched['member_slot'] ?? 0);

    $otherHolds = 0;
    $holdsTableExists = (bool) $pdo->query("select to_regclass('sooma_wellness.slot_holds')")->fetchColumn();
    if ($holdsTableExists) {
        $stmtHolds = $pdo->prepare("
            select coalesce(sum(qty), 0)
            from sooma_wellness.slot_holds
            where schedule_id = :schedule_id
              and user_id <> :user_id
              and expires_at > clock_timestamp()
        ");
        $stmtHolds->execute([
            ':schedule_id' => $newScheduleId,
            ':user_id'     => (int) $userId,
        ]);
        $otherHolds = (int) $stmtHolds->fetchColumn();
    }

    if (($capacity - $totalBooked - $otherHolds) < $neededSpots) {
        $pdo->rollBack();
        jsonResponse([
            'success' => false,
            'message' => 'Sorry, this class does not have enough remaining spots for your booking.',
        ], 409);
    }

    $hasUpdatedAt = (bool) $pdo->query("
        select 1
        from information_schema.columns
        where table_schema = 'sooma_wellness'
          and table_name = 'bookings'
          and column_name = 'updated_at'
        limit 1
    ")->fetchColumn();

    $updateSql = $hasUpdatedAt
        ? "update bookings set reschedule_schedule_id = :new_schedule_id, is_rescheduled = true, updated_at = clock_timestamp() where booking_id = :booking_id"
        : "update bookings set reschedule_schedule_id = :new_schedule_id, is_rescheduled = true where booking_id = :booking_id";

    $stmtUpdate = $pdo->prepare($updateSql);
    $stmtUpdate->execute([
        ':new_schedule_id' => $newScheduleId,
        ':booking_id'      => $bookingId,
    ]);

    $pdo->commit();

    unset($_SESSION['reschedule_context']);

    jsonResponse([
        'success'  => true,
        'redirect' => 'profile-schedule.php?rescheduled=1',
    ]);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('API Reschedule error: ' . $e->getMessage());
    jsonResponse([
        'success' => false,
        'message' => 'Failed to update schedule. Please try again.',
    ], 500);
}