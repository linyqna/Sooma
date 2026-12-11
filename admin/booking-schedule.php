<?php
session_start();
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../login-regist/connection.php';

function jsonResponse(bool $success, string $message, array $data = [], int $status = 200): void
{
    http_response_code($status);
    echo json_encode([
        'success' => $success,
        'message' => $message,
        'data' => $data
    ]);
    exit;
}

$isAdminSession = isset($_SESSION['user_id'])
    && strtolower((string) ($_SESSION['role'] ?? '')) === 'admin';

try {
    $pdo->exec("SET search_path TO sooma_wellness, public");

    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $isPublicTimetable = (($_GET['public'] ?? '') === '1');

        if (!$isPublicTimetable && !$isAdminSession) {
            jsonResponse(false, 'Forbidden. Admin access is required.', ['reason' => 'admin_required'], 403);
        }
        $whereClause = $isPublicTimetable
            ? "WHERE LOWER(COALESCE(cs.class_type, 'regular')) NOT LIKE '%private%'"
            : '';

        $hasPaymentsTable = (bool) $pdo->query("SELECT to_regclass('sooma_wellness.payments')")->fetchColumn();
        $hasRequestClassesTable = (bool) $pdo->query("SELECT to_regclass('sooma_wellness.request_classes')")->fetchColumn();

        $paymentOverdueSubquery = $hasPaymentsTable
            ? "EXISTS (
                SELECT 1
                FROM payments p
                WHERE p.payment_id = bookings.payment_id
                  AND (
                      LOWER(COALESCE(p.verification_status, to_jsonb(p)->>'payment_status', to_jsonb(p)->>'status', '')) IN ('overdue', 'past_due', 'expired')
                      OR (
                          LOWER(COALESCE(p.verification_status, to_jsonb(p)->>'payment_status', to_jsonb(p)->>'status', '')) NOT IN ('paid', 'verified', 'settled')
                          AND NULLIF(COALESCE(
                              to_jsonb(p)->>'payment_deadline',
                              to_jsonb(p)->>'due_date',
                              to_jsonb(p)->>'due_at',
                              to_jsonb(p)->>'expired_at',
                              to_jsonb(p)->>'expires_at',
                              ''
                          ), '')::timestamptz < NOW()
                      )
                  )
            )"
            : "FALSE";

        $requestPastDueJoin = $hasRequestClassesTable
            ? "LEFT JOIN (
                SELECT
                    preferred_date,
                    preferred_time,
                    class_id,
                    COUNT(*) FILTER (
                        WHERE LOWER(COALESCE(status, '')) IN ('past_due', 'overdue', 'expired')
                           OR (
                               LOWER(COALESCE(status, '')) IN ('approved', 'waiting_payment', 'unpaid')
                               AND NULLIF(COALESCE(
                                   to_jsonb(request_classes)->>'payment_deadline',
                                   to_jsonb(request_classes)->>'due_at',
                                   to_jsonb(request_classes)->>'expires_at',
                                   ''
                               ), '')::timestamptz < NOW()
                           )
                    ) AS req_past_due_count
                FROM request_classes
                GROUP BY preferred_date, preferred_time, class_id
            ) rc ON LOWER(COALESCE(cs.class_type, '')) LIKE '%private%'
                AND rc.preferred_date = cs.schedule_date
                AND rc.preferred_time = cs.start_time
                AND rc.class_id = cs.class_id"
            : "";

        $reqPastDueSelect = $hasRequestClassesTable
            ? "COALESCE(rc.req_past_due_count, 0) AS req_past_due_count"
            : "0 AS req_past_due_count";

        $isPastDueCondition = "COALESCE((
            LOWER(COALESCE(booking_status, '')) IN ('past_due', 'overdue', 'expired')
            OR LOWER(COALESCE(to_jsonb(bookings)->>'payment_status', '')) IN ('past_due', 'overdue', 'expired')
            OR (
                LOWER(COALESCE(booking_status, '')) IN ('unpaid', 'pending', 'waiting_payment')
                AND LOWER(COALESCE(to_jsonb(bookings)->>'payment_status', '')) NOT IN ('paid', 'verified', 'settled')
                AND (
                    NULLIF(COALESCE(
                        to_jsonb(bookings)->>'expires_at',
                        to_jsonb(bookings)->>'payment_deadline',
                        to_jsonb(bookings)->>'due_date',
                        to_jsonb(bookings)->>'due_at',
                        to_jsonb(bookings)->>'expired_at',
                        ''
                    ), '')::timestamptz < NOW()
                    OR {$paymentOverdueSubquery}
                )
            )
        ), FALSE)";

        $sql = "SELECT
                    cs.schedule_id,
                    cs.class_id,
                    mc.class_name,
                    mc.price,
                    cs.instructor_id,
                    u.name AS instructor_name,
                    cs.class_type,
                    cs.level,
                    cs.schedule_date,
                    cs.start_time,
                    cs.end_time,
                    cs.member_slot,
                    COALESCE(b.booked_count, 0) AS booked_count,
                    COALESCE(b.paid_count, 0) AS paid_count,
                    COALESCE(b.unpaid_count, 0) AS unpaid_count,
                    COALESCE(b.past_due_count, 0) AS past_due_count,
                    {$reqPastDueSelect}
                FROM class_schedules cs
                JOIN master_classes mc ON cs.class_id = mc.class_id
                JOIN instructors i ON cs.instructor_id = i.instructor_id
                JOIN users u ON i.user_id = u.user_id
                LEFT JOIN (
                    SELECT
                        COALESCE(bookings.reschedule_schedule_id, bookings.schedule_id) AS schedule_id,
                        COALESCE(SUM(COALESCE(att.qty, 1)) FILTER (
                            WHERE LOWER(COALESCE(bookings.booking_status, '')) NOT IN ('cancelled', 'rejected', 'expired', 'past_due', 'overdue')
                              AND NOT {$isPastDueCondition}
                        ), 0) AS booked_count,
                        COALESCE(SUM(COALESCE(att.qty, 1)) FILTER (
                            WHERE LOWER(COALESCE(bookings.booking_status, '')) IN ('paid', 'confirmed', 'completed')
                               OR LOWER(COALESCE(to_jsonb(bookings)->>'payment_status', '')) IN ('paid', 'verified', 'settled')
                        ), 0) AS paid_count,
                        COALESCE(SUM(COALESCE(att.qty, 1)) FILTER (
                            WHERE LOWER(COALESCE(bookings.booking_status, '')) IN ('unpaid', 'pending', 'waiting_payment')
                              AND NOT {$isPastDueCondition}
                        ), 0) AS unpaid_count,
                        COALESCE(SUM(COALESCE(att.qty, 1)) FILTER (
                            WHERE {$isPastDueCondition}
                        ), 0) AS past_due_count
                    FROM bookings
                    LEFT JOIN (
                        SELECT booking_id, GREATEST(COUNT(attendee_id), 1) AS qty
                        FROM booking_attendees
                        GROUP BY booking_id
                    ) att ON att.booking_id = bookings.booking_id
                    WHERE LOWER(COALESCE(bookings.booking_status, '')) NOT IN ('cancelled', 'rejected')
                    GROUP BY COALESCE(bookings.reschedule_schedule_id, bookings.schedule_id)
                ) b ON cs.schedule_id = b.schedule_id
                {$requestPastDueJoin}
                {$whereClause}
                ORDER BY cs.schedule_date ASC, cs.start_time ASC";

        $stmt = $pdo->query($sql);
        $schedules = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $result = array_map(function ($row) {
            $shortClass = stripos($row['class_name'], 'yoga') !== false ? 'Yoga' : 'Pilates';
            $isPrivate = stripos((string) $row['class_type'], 'private') !== false;
            $paidCount = (int) $row['paid_count'];
            $pastDueCount = (int) $row['past_due_count'];
            $reqPastDueCount = (int) $row['req_past_due_count'];
            $totalPastDue = max($pastDueCount, $reqPastDueCount);
            $isPastDue = $isPrivate && $paidCount === 0 && $totalPastDue > 0;

            return [
                'scheduleId'   => (int) $row['schedule_id'],
                'classId'      => (int) $row['class_id'],
                'className'    => $row['class_name'],
                'shortClass'   => $shortClass,
                'classType'    => $row['class_type'],
                'level'        => $row['level'],
                'instructorId' => (int) $row['instructor_id'],
                'instructor'   => $row['instructor_name'],
                'date'         => $row['schedule_date'],
                'startTime'    => substr((string) $row['start_time'], 0, 5),
                'endTime'      => substr((string) $row['end_time'], 0, 5),
                'price'        => (float) $row['price'],
                'memberSlot'   => (int) $row['member_slot'],
                'bookedCount'  => (int) $row['booked_count'],
                'paidCount'    => $paidCount,
                'unpaidCount'  => (int) $row['unpaid_count'],
                'pastDueCount' => $totalPastDue,
                'isPastDue'    => $isPastDue,
            ];
        }, $schedules);

        jsonResponse(true, 'Schedules loaded.', $result);
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        jsonResponse(false, 'Invalid request method.', [], 405);
    }

    // Semua aksi tulis (create / update / delete) wajib admin + token CSRF valid.
    if (!$isAdminSession) {
        jsonResponse(false, 'Forbidden. Admin access is required.', ['reason' => 'admin_required'], 403);
    }

    $csrfExpected = (string) ($_SESSION['csrf_token'] ?? '');
    $csrfSent     = (string) ($_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if ($csrfExpected === '' || $csrfSent === '' || !hash_equals($csrfExpected, $csrfSent)) {
        jsonResponse(false, 'Invalid security token. Please refresh the page and try again.', ['reason' => 'csrf_invalid'], 403);
    }

    $action = $_POST['action'] ?? 'create';

    if ($action === 'delete') {
        $scheduleId = filter_var($_POST['scheduleId'] ?? null, FILTER_VALIDATE_INT);
        if (!$scheduleId) {
            jsonResponse(false, 'Invalid schedule ID.', [], 400);
        }

        $pdo->beginTransaction();

        $schedStmt = $pdo->prepare("
            SELECT schedule_id, class_type, schedule_date
            FROM class_schedules
            WHERE schedule_id = :schedule_id
            FOR UPDATE
        ");
        $schedStmt->execute([':schedule_id' => $scheduleId]);
        $schedule = $schedStmt->fetch(PDO::FETCH_ASSOC);

        if (!$schedule) {
            $pdo->rollBack();
            jsonResponse(false, 'Schedule not found.', [], 404);
        }

        $tz = new DateTimeZone('Asia/Jakarta');
        $tomorrowWib = (new DateTimeImmutable('today', $tz))->modify('+1 day');
        $existingSchedDay = DateTimeImmutable::createFromFormat('Y-m-d', (string) $schedule['schedule_date'], $tz);
        if ($existingSchedDay && $existingSchedDay < $tomorrowWib) {
            $pdo->rollBack();
            jsonResponse(false, 'Today\'s or past schedules cannot be deleted.', [], 409);
        }

        $isPrivate = stripos(trim((string) ($schedule['class_type'] ?? '')), 'private') !== false;

        $activeBookingsStmt = $pdo->prepare("
            SELECT *
            FROM bookings
            WHERE COALESCE(reschedule_schedule_id, schedule_id) = :schedule_id
              AND LOWER(COALESCE(booking_status, '')) NOT IN ('cancelled', 'expired', 'rejected')
        ");
        $activeBookingsStmt->execute([':schedule_id' => $scheduleId]);
        $activeBookings = $activeBookingsStmt->fetchAll(PDO::FETCH_ASSOC);

        if (!empty($activeBookings)) {
            if (!$isPrivate) {
                $pdo->rollBack();
                jsonResponse(false, 'Cannot delete schedule because there are already participants booked.', [], 409);
            }

            $hasPaymentsTable = (bool) $pdo->query("SELECT to_regclass('sooma_wellness.payments')")->fetchColumn();
            $paymentStmt = $hasPaymentsTable
                ? $pdo->prepare("SELECT * FROM payments WHERE payment_id = :payment_id")
                : null;

            $allOverdue = true;

            foreach ($activeBookings as $booking) {
                $bookingStatus = strtolower(trim((string) ($booking['booking_status'] ?? '')));
                $bookingPayStatus = strtolower(trim((string) ($booking['payment_status'] ?? '')));

                $isBookingOverdue = in_array($bookingStatus, ['overdue', 'past_due', 'expired'], true)
                    || in_array($bookingPayStatus, ['overdue', 'past_due'], true);

                if (!$isBookingOverdue && !in_array($bookingPayStatus, ['paid', 'verified', 'settled'], true)) {
                    foreach (['payment_deadline', 'due_date', 'due_at', 'expired_at', 'expires_at'] as $col) {
                        if (!empty($booking[$col]) && strtotime((string) $booking[$col]) < time()) {
                            $isBookingOverdue = true;
                            break;
                        }
                    }
                }

                if (!$isBookingOverdue && $paymentStmt && !empty($booking['payment_id'])) {
                    $paymentStmt->execute([':payment_id' => $booking['payment_id']]);
                    $payments = $paymentStmt->fetchAll(PDO::FETCH_ASSOC);

                    foreach ($payments as $pay) {
                        $pStatus = strtolower(trim((string) ($pay['verification_status'] ?? $pay['payment_status'] ?? $pay['status'] ?? '')));
                        if (in_array($pStatus, ['overdue', 'past_due'], true)) {
                            $isBookingOverdue = true;
                            break;
                        }
                        if (!in_array($pStatus, ['paid', 'verified', 'settled'], true)) {
                            foreach (['payment_deadline', 'due_date', 'due_at', 'expired_at', 'expires_at'] as $col) {
                                if (!empty($pay[$col]) && strtotime((string) $pay[$col]) < time()) {
                                    $isBookingOverdue = true;
                                    break 2;
                                }
                            }
                        }
                    }
                }

                if (!$isBookingOverdue) {
                    $allOverdue = false;
                    break;
                }
            }

            if (!$allOverdue) {
                $pdo->rollBack();
                jsonResponse(false, 'Cannot delete schedule because there are already participants booked.', [], 409);
            }

            $allBookingsStmt = $pdo->prepare("SELECT booking_id, payment_id FROM bookings WHERE schedule_id = :schedule_id");
            $allBookingsStmt->execute([':schedule_id' => $scheduleId]);
            $allBookingRows = $allBookingsStmt->fetchAll(PDO::FETCH_ASSOC);

            $allBookingIds = array_column($allBookingRows, 'booking_id');
            $allPaymentIds = array_values(array_filter(array_column($allBookingRows, 'payment_id')));

            if (!empty($allBookingIds)) {
                $bookPlaceholders = implode(',', array_fill(0, count($allBookingIds), '?'));
                $delBookStmt = $pdo->prepare("DELETE FROM bookings WHERE booking_id IN ($bookPlaceholders)");
                $delBookStmt->execute($allBookingIds);
            }

            if ($hasPaymentsTable && !empty($allPaymentIds)) {
                $payPlaceholders = implode(',', array_fill(0, count($allPaymentIds), '?'));
                $delPayStmt = $pdo->prepare("DELETE FROM payments WHERE payment_id IN ($payPlaceholders)");
                $delPayStmt->execute($allPaymentIds);
            }
        }

        $stmt = $pdo->prepare("DELETE FROM class_schedules WHERE schedule_id = :schedule_id");
        $stmt->execute([':schedule_id' => $scheduleId]);

        $pdo->commit();
        jsonResponse(true, 'Schedule deleted successfully.');
    }

    $classId      = filter_var($_POST['classId'] ?? null, FILTER_VALIDATE_INT);
    $instructorId = filter_var($_POST['instructorId'] ?? null, FILTER_VALIDATE_INT);
    $classType    = trim($_POST['classType'] ?? '');
    $level        = trim($_POST['level'] ?? '');
    $memberSlot   = filter_var($_POST['memberSlot'] ?? null, FILTER_VALIDATE_INT);
    $date         = $_POST['scheduleDate'] ?? '';
    $startTime    = $_POST['startTime'] ?? '';
    $endTime      = $_POST['endTime'] ?? '';

    if (
        !$classId ||
        !$instructorId ||
        $classType === '' ||
        $level === '' ||
        !$memberSlot || $memberSlot < 1 || $memberSlot > 30 ||
        !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) ||
        !preg_match('/^\d{2}:\d{2}$/', $startTime) ||
        !preg_match('/^\d{2}:\d{2}$/', $endTime) ||
        $endTime <= $startTime
    ) {
        jsonResponse(false, 'Please check all schedule fields (ensure End Time is after Start Time).', [], 422);
    }

    $tz = new DateTimeZone('Asia/Jakarta');
    $todayWib = new DateTimeImmutable('today', $tz);
    $tomorrowWib = $todayWib->modify('+1 day');

    $schedDay = DateTimeImmutable::createFromFormat('Y-m-d', $date, $tz);
    if (!$schedDay || $schedDay->format('Y-m-d') !== $date) {
        jsonResponse(false, 'Invalid schedule date.', [], 422);
    }

    if ($action === 'create') {
        if ($schedDay < $tomorrowWib) {
            jsonResponse(
                false,
                'Schedules can only be created starting tomorrow (H+1). Same-day scheduling is not allowed.',
                [],
                422
            );
        }
    } elseif ($action === 'update') {
        $scheduleId = filter_var($_POST['scheduleId'] ?? null, FILTER_VALIDATE_INT);
        if (!$scheduleId) {
            jsonResponse(false, 'Invalid schedule ID.', [], 400);
        }

        $existingStmt = $pdo->prepare("SELECT schedule_date, start_time FROM class_schedules WHERE schedule_id = :id");
        $existingStmt->execute([':id' => $scheduleId]);
        $existingRow = $existingStmt->fetch(PDO::FETCH_ASSOC);

        if (!$existingRow) {
            jsonResponse(false, 'Schedule not found.', [], 404);
        }

        $existingDay = DateTimeImmutable::createFromFormat('Y-m-d', (string) $existingRow['schedule_date'], $tz);
        if ($existingDay && $existingDay < $tomorrowWib) {
            jsonResponse(false, 'Today\'s or past schedules cannot be modified.', [], 422);
        }

        if ($schedDay < $tomorrowWib) {
            jsonResponse(
                false,
                'Schedule date must be at least tomorrow (H+1).',
                [],
                422
            );
        }

        $bookedCheckStmt = $pdo->prepare("
            SELECT COALESCE(SUM(sub.qty), 0)
            FROM (
                SELECT b.booking_id, GREATEST(COUNT(ba.attendee_id), 1) AS qty
                FROM bookings b
                LEFT JOIN booking_attendees ba ON ba.booking_id = b.booking_id
                WHERE COALESCE(b.reschedule_schedule_id, b.schedule_id) = :id
                  AND LOWER(COALESCE(b.booking_status, '')) NOT IN ('cancelled', 'rejected', 'expired', 'past_due', 'overdue')
                GROUP BY b.booking_id
            ) sub
        ");
        $bookedCheckStmt->execute([':id' => $scheduleId]);
        $activeBookedCount = (int) $bookedCheckStmt->fetchColumn();

        if ($memberSlot < $activeBookedCount) {
            jsonResponse(
                false,
                "Member slot cannot be less than currently booked participants ({$activeBookedCount}).",
                [],
                422
            );
        }
    }

    $scheduleIdForCheck = ($action === 'update') ? (int) ($_POST['scheduleId'] ?? 0) : 0;
    $conflictStmt = $pdo->prepare("
        SELECT COUNT(*) FROM class_schedules
        WHERE instructor_id = :instructor_id
          AND schedule_date = :schedule_date
          AND schedule_id != :schedule_id
          AND (:start_time < end_time AND :end_time > start_time)
    ");
    $conflictStmt->execute([
        ':instructor_id' => $instructorId,
        ':schedule_date' => $date,
        ':schedule_id'   => $scheduleIdForCheck,
        ':start_time'    => $startTime,
        ':end_time'      => $endTime
    ]);

    if ((int) $conflictStmt->fetchColumn() > 0) {
        jsonResponse(false, 'Instructor already has another class scheduled at this time.', [], 409);
    }

    if ($action === 'update') {
        $scheduleId = filter_var($_POST['scheduleId'] ?? null, FILTER_VALIDATE_INT);
        if (!$scheduleId) {
            jsonResponse(false, 'Invalid schedule ID.', [], 400);
        }

        $sql = "UPDATE class_schedules SET
                    class_id = :class_id,
                    instructor_id = :instructor_id,
                    class_type = :class_type,
                    level = :level,
                    schedule_date = :schedule_date,
                    start_time = :start_time,
                    end_time = :end_time,
                    member_slot = :member_slot
                WHERE schedule_id = :schedule_id";

        $stmt = $pdo->prepare($sql);
        $stmt->execute([
            ':class_id'      => $classId,
            ':instructor_id' => $instructorId,
            ':class_type'    => $classType,
            ':level'         => $level,
            ':schedule_date' => $date,
            ':start_time'    => $startTime,
            ':end_time'      => $endTime,
            ':member_slot'   => $memberSlot,
            ':schedule_id'   => $scheduleId
        ]);

        jsonResponse(true, 'Schedule updated successfully!');
    }

    if ($action === 'create') {
        $sql = "INSERT INTO class_schedules (
                    class_id, instructor_id, class_type, level,
                    schedule_date, start_time, end_time, member_slot
                ) VALUES (
                    :class_id, :instructor_id, :class_type, :level,
                    :schedule_date, :start_time, :end_time, :member_slot
                )";

        $stmt = $pdo->prepare($sql);
        $stmt->execute([
            ':class_id'      => $classId,
            ':instructor_id' => $instructorId,
            ':class_type'    => $classType,
            ':level'         => $level,
            ':schedule_date' => $date,
            ':start_time'    => $startTime,
            ':end_time'      => $endTime,
            ':member_slot'   => $memberSlot
        ]);

        jsonResponse(true, 'New schedule added successfully!');
    }

    jsonResponse(false, 'Unknown action.', [], 400);
} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('Schedule operation failed: ' . $e->getMessage());
    jsonResponse(false, 'Database error: ' . $e->getMessage(), [], 500);
}