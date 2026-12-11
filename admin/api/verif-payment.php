<?php

declare(strict_types=1);

ob_start();

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

header('Content-Type: application/json; charset=utf-8');

function sendJson(int $code, array $payload): void
{
    if (ob_get_length()) {
        ob_clean();
    }
    http_response_code($code);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    sendJson(405, ['success' => false, 'message' => 'Method not allowed.']);
}

if (
    !isset($_SESSION['user_id'])
    || strtolower(trim((string) ($_SESSION['role'] ?? ''))) !== 'admin'
) {
    sendJson(403, [
        'success' => false,
        'message' => 'Forbidden. Admin access is required.',
        'reason'  => 'admin_required',
    ]);
}

$csrf = (string) ($_POST['csrf_token'] ?? '');
if (empty($_SESSION['csrf_token']) || !hash_equals((string) $_SESSION['csrf_token'], $csrf)) {
    sendJson(403, ['success' => false, 'message' => 'Invalid CSRF token.', 'reason' => 'csrf_invalid']);
}

require_once dirname(__DIR__, 2) . '/login-regist/connection.php';

if (!isset($pdo) || !$pdo instanceof PDO) {
    sendJson(500, ['success' => false, 'message' => 'Database connection unavailable.']);
}

$rawId     = trim((string) ($_POST['booking_id'] ?? ''));
$status    = strtolower(trim((string) ($_POST['status'] ?? '')));
$note      = trim((string) ($_POST['note'] ?? ''));
$rawReason = strtolower(trim((string) ($_POST['rejection_category'] ?? $_POST['reject_category'] ?? $_POST['reason'] ?? '')));

$allowedReasons = [
    'wrong_receipt'      => 'Invalid / Wrong Receipt',
    'insufficient_funds' => 'Insufficient Amount',
    'schedule_conflict'  => 'Schedule Conflict',
];

$reasonKey = '';
if ($status === 'rejected') {
    if (isset($allowedReasons[$rawReason])) {
        $reasonKey = $rawReason;
    } elseif (str_contains($rawReason, 'nota') || str_contains($rawReason, 'receipt')) {
        $reasonKey = 'wrong_receipt';
    } elseif (str_contains($rawReason, 'dana') || str_contains($rawReason, 'fund') || str_contains($rawReason, 'kurang')) {
        $reasonKey = 'insufficient_funds';
    } elseif (str_contains($rawReason, 'jadwal') || str_contains($rawReason, 'schedule') || str_contains($rawReason, 'bentrok') || str_contains($rawReason, 'conflict')) {
        $reasonKey = 'schedule_conflict';
    }
}

if ($rawId === '' || !in_array($status, ['confirmed', 'rejected'], true)) {
    sendJson(422, ['success' => false, 'message' => 'Invalid request parameters.']);
}

if ($status === 'rejected' && $reasonKey === '') {
    sendJson(422, ['success' => false, 'message' => 'Please select a valid payment rejection category.']);
}

function getTableColumns(PDO $pdo, string $schema, string $table): array
{
    $stmt = $pdo->prepare("
        select column_name
          from information_schema.columns
         where table_schema = :s
           and table_name = :t
    ");
    $stmt->execute([':s' => $schema, ':t' => $table]);
    return array_flip($stmt->fetchAll(PDO::FETCH_COLUMN));
}

try {
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('set search_path to sooma_wellness, public');

    if (preg_match('/^req-(\d+)$/i', $rawId, $matches)) {
        $requestId = (int) $matches[1];

        try {
            $pdo->exec('alter table sooma_wellness.request_classes add column if not exists admin_note text');
        } catch (Throwable $ddlEx) {
        }

        $reqCols   = getTableColumns($pdo, 'sooma_wellness', 'request_classes');
        $schedCols = getTableColumns($pdo, 'sooma_wellness', 'class_schedules');
        $bookCols  = getTableColumns($pdo, 'sooma_wellness', 'bookings');
        $attCols   = getTableColumns($pdo, 'sooma_wellness', 'booking_attendees');

        $pdo->beginTransaction();

        $stReq = $pdo->prepare("
            select rc.*,
                   c.user_id,
                   u.name as user_name,
                   u.email as user_email,
                   coalesce(to_jsonb(u)->>'phone', '') as user_phone,
                   mc.class_name,
                   coalesce(to_jsonb(mc)->>'level', 'All Level') as class_level
              from sooma_wellness.request_classes rc
              join sooma_wellness.customers c on c.customer_id = rc.customer_id
              join sooma_wellness.users u on u.user_id = c.user_id
              join sooma_wellness.master_classes mc on mc.class_id = rc.class_id
             where rc.request_id = :rid
               for update of rc
        ");
        $stReq->execute([':rid' => $requestId]);
        $req = $stReq->fetch(PDO::FETCH_ASSOC);

        if (!$req) {
            $pdo->rollBack();
            sendJson(404, ['success' => false, 'message' => 'Private class request not found.']);
        }

        $currentReqStatus = strtolower(trim((string) ($req['status'] ?? 'pending')));
        if ($currentReqStatus !== 'pending') {
            $pdo->rollBack();
            sendJson(409, ['success' => false, 'message' => 'This request has already been ' . $currentReqStatus . '.']);
        }

        if ($status === 'rejected') {
            $reasonText = $note !== '' ? $note : ($allowedReasons[$reasonKey] ?? $rawReason);
            if (isset($reqCols['admin_note'])) {
                $upd = $pdo->prepare("
                    update sooma_wellness.request_classes
                       set status = 'rejected',
                           admin_note = :reason
                     where request_id = :rid
                ");
                $upd->execute([':reason' => $reasonText, ':rid' => $requestId]);
            } else {
                $upd = $pdo->prepare("
                    update sooma_wellness.request_classes
                       set status = 'rejected'
                     where request_id = :rid
                ");
                $upd->execute([':rid' => $requestId]);
            }

            $pdo->commit();
            sendJson(200, [
                'success' => true,
                'message' => 'Private class request rejected.',
            ]);
        }

        $studioTz   = new DateTimeZone('Asia/Jakarta');
        $todayWib   = new DateTimeImmutable('today', $studioTz);
        $minWib     = $todayWib->modify('+1 day');
        $reqDateStr = trim((string) ($req['preferred_date'] ?? ''));
        $reqDateObj = DateTimeImmutable::createFromFormat('!Y-m-d', $reqDateStr, $studioTz);

        if (!$reqDateObj || $reqDateObj < $minWib) {
            $pdo->rollBack();
            sendJson(422, [
                'success' => false,
                'message' => 'Cannot approve this private request because the preferred date ('
                    . ($reqDateStr !== '' ? $reqDateStr : '-')
                    . ') is already on the same day or has passed (minimum H+1 WIB). Please reject this request.',
            ]);
        }

        $coachRaw = trim((string) ($req['preferred_coach'] ?? ''));
        $coachClean = trim((string) preg_replace('/^coach\s+/i', '', $coachRaw));
        $instructorId = null;

        if ($coachClean !== '' && strcasecmp($coachClean, 'Any Available Coach') !== 0) {
            $stInst = $pdo->prepare("
                select inst.instructor_id
                  from sooma_wellness.instructors inst
                  join sooma_wellness.users u on u.user_id = inst.user_id
                 where lower(trim(u.name)) = lower(:cname)
                 limit 1
            ");
            $stInst->execute([':cname' => $coachClean]);
            $foundInst = $stInst->fetchColumn();
            if ($foundInst !== false) {
                $instructorId = (int) $foundInst;
            }
        }

        if ($instructorId === null) {
            $instructorId = (int) $pdo->query("
                select instructor_id
                  from sooma_wellness.instructors
                 order by instructor_id asc
                 limit 1
            ")->fetchColumn();
        }

        $attendees = [];
        if (!empty($req['attendees_data'])) {
            $decoded = json_decode((string) $req['attendees_data'], true);
            if (is_array($decoded)) {
                $attendees = $decoded;
            }
        }
        if (empty($attendees)) {
            $attendees[] = [
                'name'         => (string) $req['user_name'],
                'phone'        => (string) ($req['user_phone'] ?: '-'),
                'email'        => (string) $req['user_email'],
                'medical'      => (string) ($req['medical_notes'] ?? ''),
                'not_pregnant' => true,
            ];
        }

        $slotCount = max(1, (int) ($req['attendee_count'] ?? count($attendees)));
        $startDt   = new DateTime($req['preferred_date'] . ' ' . $req['preferred_time']);
        $endDt     = (clone $startDt)->modify('+1 hour');

        $resolvedLevel = trim((string) ($req['level'] ?? ''));
        if ($resolvedLevel === '') {
            $resolvedLevel = trim((string) ($req['class_level'] ?? 'Beginner')) ?: 'Beginner';
        }

        $sCols = ['class_id', 'instructor_id', 'schedule_date', 'start_time', 'end_time', 'member_slot'];
        $sVals = [':class_id', ':inst_id', 'cast(:sdate as date)', 'cast(:stime as time)', 'cast(:etime as time)', ':slots'];
        $sArgs = [
            ':class_id' => (int) $req['class_id'],
            ':inst_id'  => $instructorId,
            ':sdate'    => $startDt->format('Y-m-d'),
            ':stime'    => $startDt->format('H:i:s'),
            ':etime'    => $endDt->format('H:i:s'),
            ':slots'    => $slotCount,
        ];

        if (isset($schedCols['class_type'])) {
            $sCols[] = 'class_type';
            $sVals[] = ':ctype';
            $sArgs[':ctype'] = 'Private';
        }
        if (isset($schedCols['level'])) {
            $sCols[] = 'level';
            $sVals[] = ':lvl';
            $sArgs[':lvl'] = $resolvedLevel;
        }

        $insSched = $pdo->prepare(sprintf(
            'insert into sooma_wellness.class_schedules (%s) values (%s) returning schedule_id',
            implode(', ', $sCols),
            implode(', ', $sVals)
        ));
        $insSched->execute($sArgs);
        $scheduleId = (int) $insSched->fetchColumn();

        $bCols = ['customer_id', 'schedule_id', 'payment_type_choice', 'booking_status'];
        $bVals = [':cid', ':sid', "'dropin'", "'waiting_payment'"];
        $bArgs = [
            ':cid' => (int) $req['customer_id'],
            ':sid' => $scheduleId,
        ];

        if (isset($bookCols['class_type'])) {
            $bCols[] = 'class_type';
            $bVals[] = ':bctype';
            $bArgs[':bctype'] = 'Private';
        }

        $insBook = $pdo->prepare(sprintf(
            'insert into sooma_wellness.bookings (%s) values (%s) returning booking_id',
            implode(', ', $bCols),
            implode(', ', $bVals)
        ));
        $insBook->execute($bArgs);
        $bookingId   = (int) $insBook->fetchColumn();
        $bookingCode = sprintf('BK-%04d', $bookingId);

        if (isset($bookCols['booking_code'])) {
            $pdo->prepare('update sooma_wellness.bookings set booking_code = :code where booking_id = :bid')
                ->execute([':code' => $bookingCode, ':bid' => $bookingId]);
        }

        $findUser = $pdo->prepare('select user_id from sooma_wellness.users where lower(email) = lower(:e) limit 1');
        foreach ($attendees as $idx => $att) {
            if ($idx === 0) {
                $attUid = (int) $req['user_id'];
            } else {
                $findUser->execute([':e' => trim((string) ($att['email'] ?? ''))]);
                $found  = $findUser->fetchColumn();
                $attUid = $found !== false ? (int) $found : null;
            }

            $aCols = ['booking_id', 'attendee_name', 'phone', 'email', 'medical_notes'];
            $aVals = [':bid', ':name', ':phone', ':email', ':med'];
            if (isset($attCols['user_id'])) {
                $aCols[] = 'user_id';
                $aVals[] = ':uid';
            }
            if (isset($attCols['not_pregnant'])) {
                $aCols[] = 'not_pregnant';
                $aVals[] = ':np';
            }

            $insAtt = $pdo->prepare(sprintf(
                'insert into sooma_wellness.booking_attendees (%s) values (%s)',
                implode(', ', $aCols),
                implode(', ', $aVals)
            ));

            $medVal = trim((string) ($att['medical'] ?? ''));
            $insAtt->bindValue(':bid', $bookingId, PDO::PARAM_INT);
            $insAtt->bindValue(':name', trim((string) ($att['name'] ?? $req['user_name'])));
            $insAtt->bindValue(':phone', trim((string) ($att['phone'] ?? '-')));
            $insAtt->bindValue(':email', trim((string) ($att['email'] ?? $req['user_email'])));
            $insAtt->bindValue(':med', $medVal !== '' ? $medVal : null, $medVal !== '' ? PDO::PARAM_STR : PDO::PARAM_NULL);

            if (isset($attCols['user_id'])) {
                $insAtt->bindValue(':uid', $attUid, $attUid !== null ? PDO::PARAM_INT : PDO::PARAM_NULL);
            }
            if (isset($attCols['not_pregnant'])) {
                $npBool = !empty($att['not_pregnant']);
                $insAtt->bindValue(':np', $npBool ? 'true' : 'false', PDO::PARAM_STR);
            }
            $insAtt->execute();
        }

        $reqSetParts = ["status = 'approved'"];
        $reqSetArgs  = [':rid' => $requestId];

        if (isset($reqCols['admin_note']) && $note !== '') {
            $reqSetParts[]       = 'admin_note = :note';
            $reqSetArgs[':note'] = $note;
        }
        if (isset($reqCols['schedule_id'])) {
            $reqSetParts[]      = 'schedule_id = :sid';
            $reqSetArgs[':sid'] = $scheduleId;
        }
        if (isset($reqCols['booking_id'])) {
            $reqSetParts[]      = 'booking_id = :bid';
            $reqSetArgs[':bid'] = $bookingId;
        }

        $updReq = $pdo->prepare(sprintf(
            'update sooma_wellness.request_classes set %s where request_id = :rid',
            implode(', ', $reqSetParts)
        ));
        $updReq->execute($reqSetArgs);

        $pdo->commit();
        sendJson(200, [
            'success'      => true,
            'booking_id'   => $bookingId,
            'booking_code' => $bookingCode,
            'level'        => $resolvedLevel,
            'message'      => 'Private request approved. Customer can now proceed with payment.',
        ]);
    }

    if (!ctype_digit($rawId)) {
        sendJson(422, ['success' => false, 'message' => 'Invalid booking ID.']);
    }

    $bookingId = (int) $rawId;
    $pdo->beginTransaction();

    $stBook = $pdo->prepare('
        select booking_id, payment_id, booking_status
          from sooma_wellness.bookings
         where booking_id = :bid
           for update
    ');
    $stBook->execute([':bid' => $bookingId]);
    $booking = $stBook->fetch(PDO::FETCH_ASSOC);

    if (!$booking) {
        $pdo->rollBack();
        sendJson(404, ['success' => false, 'message' => 'Booking not found.']);
    }

    $paymentId = $booking['payment_id'] !== null ? (int) $booking['payment_id'] : null;

    if ($status === 'confirmed') {
        $pdo->prepare("
            update sooma_wellness.bookings
               set booking_status = 'confirmed',
                   updated_at = clock_timestamp()
             where booking_id = :bid
        ")->execute([':bid' => $bookingId]);

        if ($paymentId !== null) {
            $pdo->prepare("
                update sooma_wellness.payments
                   set verification_status = 'verified',
                       rejection_reason = null,
                       verified_at = clock_timestamp(),
                       admin_note = coalesce(nullif(:note, ''), admin_note)
                 where payment_id = :pid
            ")->execute([':note' => $note, ':pid' => $paymentId]);
        }

        $pdo->commit();
        sendJson(200, [
            'success'    => true,
            'booking_id' => $bookingId,
            'status'     => 'confirmed',
        ]);
    }

    $reasonLabel = $allowedReasons[$reasonKey] ?? $rawReason;
    $finalNote   = $note !== '' ? ($reasonLabel . ' - ' . $note) : $reasonLabel;

    $pdo->prepare("
        update sooma_wellness.bookings
           set booking_status = 'payment_rejected',
               updated_at = clock_timestamp()
         where booking_id = :bid
    ")->execute([':bid' => $bookingId]);

    if ($paymentId !== null) {
        $pdo->prepare("
            update sooma_wellness.payments
               set verification_status = 'rejected',
                   rejection_reason = :rkey,
                   admin_note = :note
             where payment_id = :pid
        ")->execute([
            ':rkey' => $reasonKey,
            ':note' => $finalNote,
            ':pid'  => $paymentId,
        ]);
    } else {
        $insPay = $pdo->prepare("
            insert into sooma_wellness.payments (
                gross_amount,
                payment_method,
                verification_status,
                rejection_reason,
                admin_note,
                uploaded_at
            ) values (
                0,
                'qris',
                'rejected',
                :rkey,
                :note,
                clock_timestamp()
            )
            returning payment_id
        ");
        $insPay->execute([
            ':rkey' => $reasonKey,
            ':note' => $finalNote,
        ]);
        $newPaymentId = (int) $insPay->fetchColumn();
        $pdo->prepare("
            update sooma_wellness.bookings
               set payment_id = :pid
             where booking_id = :bid
        ")->execute([':pid' => $newPaymentId, ':bid' => $bookingId]);
    }

    $pdo->commit();
    sendJson(200, [
        'success'          => true,
        'booking_id'       => $bookingId,
        'status'           => 'payment_rejected',
        'rejection_reason' => $reasonKey,
        'retry_url'        => 'payment.php?id=' . $bookingId,
        'can_reupload'     => ($reasonKey === 'insufficient_funds'),
        'message'          => ($reasonKey === 'wrong_receipt')
            ? 'Upload payment receipt yang bener'
            : $finalNote,
    ]);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('[verif-payment] ' . $e->getMessage());
    sendJson(500, ['success' => false, 'message' => 'Server error. Please try again.']);
}