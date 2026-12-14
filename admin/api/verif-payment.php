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

$reqMatches   = [];
$isPrivateReq = (bool) preg_match('/^req-(\d+)$/i', $rawId, $reqMatches);

$allowedReasons = [
    'wrong_receipt'      => 'Invalid / Wrong Receipt',
    'insufficient_funds' => 'Insufficient Amount',
    'schedule_conflict'  => 'Schedule Conflict',
];

$allowedReasonsForType = $isPrivateReq
    ? ['schedule_conflict' => 'Schedule Conflict']
    : [
        'wrong_receipt'      => 'Invalid / Wrong Receipt',
        'insufficient_funds' => 'Insufficient Amount',
    ];

$reasonKey = '';
if ($status === 'rejected') {
    if (isset($allowedReasons[$rawReason])) {
        $reasonKey = $rawReason;
    } elseif (str_contains($rawReason, 'nota') || str_contains($rawReason, 'receipt')) {
        $reasonKey = 'wrong_receipt';
    } elseif (str_contains($rawReason, 'dana') || str_contains($rawReason, 'fund') || str_contains($rawReason, 'kurang') || str_contains($rawReason, 'insufficient')) {
        $reasonKey = 'insufficient_funds';
    } elseif (str_contains($rawReason, 'jadwal') || str_contains($rawReason, 'schedule') || str_contains($rawReason, 'bentrok') || str_contains($rawReason, 'conflict')) {
        $reasonKey = 'schedule_conflict';
    }
}

if ($rawId === '' || !in_array($status, ['confirmed', 'rejected'], true)) {
    sendJson(422, ['success' => false, 'message' => 'Invalid request parameters.']);
}

if ($status === 'rejected' && ($reasonKey === '' || !isset($allowedReasonsForType[$reasonKey]))) {
    sendJson(422, [
        'success' => false,
        'message' => $isPrivateReq
            ? 'Please select a valid private request rejection category (Schedule Conflict).'
            : 'Please select a valid payment rejection category.',
    ]);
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

    if ($isPrivateReq) {
        $requestId = (int) $reqMatches[1];

        try {
            $pdo->exec('alter table sooma_wellness.request_classes add column if not exists admin_note text');
            $pdo->exec('alter table sooma_wellness.request_classes add column if not exists rejection_category text');
        } catch (Throwable $ddlEx) {
        }

        $reqCols   = getTableColumns($pdo, 'sooma_wellness', 'request_classes');
        $schedCols = getTableColumns($pdo, 'sooma_wellness', 'class_schedules');
        $bookCols  = getTableColumns($pdo, 'sooma_wellness', 'bookings');
        $attCols   = getTableColumns($pdo, 'sooma_wellness', 'booking_attendees');

        $pdo->beginTransaction();

        $stReq = $pdo->prepare("
            select rc.*,
                   to_jsonb(rc) as rc_json,
                   c.user_id,
                   u.name as user_name,
                   u.email as user_email,
                   coalesce(u.phone_number, '') as user_phone,
                   mc.class_name,
                   coalesce(to_jsonb(mc)->>'level', 'Beginner') as class_level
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
            $reasonLabel = $allowedReasonsForType[$reasonKey] ?? 'Schedule Conflict';
            $finalNote   = $note !== '' ? ($reasonLabel . ' - ' . $note) : $reasonLabel;

            $rejSetParts = ["status = 'rejected'"];
            $rejSetArgs  = [':rid' => $requestId];

            if (isset($reqCols['rejection_category'])) {
                $rejSetParts[]          = 'rejection_category = :rej_cat';
                $rejSetArgs[':rej_cat'] = $reasonKey;
            }
            if (isset($reqCols['rejection_reason'])) {
                $rejSetParts[]             = 'rejection_reason = :rej_reason';
                $rejSetArgs[':rej_reason'] = $reasonKey;
            }
            if (isset($reqCols['admin_note'])) {
                $rejSetParts[]       = 'admin_note = :note';
                $rejSetArgs[':note'] = $finalNote;
            }

            $upd = $pdo->prepare(sprintf(
                'update sooma_wellness.request_classes set %s where request_id = :rid',
                implode(', ', $rejSetParts)
            ));
            $upd->execute($rejSetArgs);

            $pdo->commit();
            sendJson(200, [
                'success'            => true,
                'status'             => 'rejected',
                'rejection_category' => $reasonKey,
                'rejection_reason'   => $reasonKey,
                'message'            => 'Private class request rejected.',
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

        $startDt   = new DateTimeImmutable($req['preferred_date'] . ' ' . $req['preferred_time'], $studioTz);
        $endDt     = $startDt->modify('+1 hour');
        $startTime = $startDt->format('H:i:s');
        $endTime   = $endDt->format('H:i:s');

        $coachRaw   = trim((string) ($req['preferred_coach'] ?? ''));
        $coachClean = trim((string) preg_replace('/^coach\s+/i', '', $coachRaw));
        $instructorId = null;

        if ($coachClean !== '' && strcasecmp($coachClean, 'Any Available Coach') !== 0) {
            $stInst = $pdo->prepare("
                select inst.instructor_id
                  from sooma_wellness.instructors inst
                  join sooma_wellness.users u on u.user_id = inst.user_id
                 where lower(trim(u.name)) in (lower(:raw_name), lower(:cname))
                 limit 1
            ");
            $stInst->execute([':raw_name' => $coachRaw, ':cname' => $coachClean]);
            $foundInst = $stInst->fetchColumn();
            if ($foundInst !== false) {
                $instructorId = (int) $foundInst;
            }
        }

        if ($instructorId === null) {
            $normClass = strtolower(trim((string) preg_replace('/^(private|regular)\s+/i', '', (string) $req['class_name'])));
            $isYoga    = str_contains($normClass, 'yoga');
            $isPilates = str_contains($normClass, 'pilates') || str_contains($normClass, 'reformer');

            $stAutoCoach = $pdo->prepare("
                select i.instructor_id
                  from sooma_wellness.instructors i
                  join sooma_wellness.users u on u.user_id = i.user_id
                 where not exists (
                     select 1
                       from sooma_wellness.class_schedules cs_busy
                      where cs_busy.instructor_id = i.instructor_id
                        and cs_busy.schedule_date = cast(:sdate as date)
                        and cs_busy.start_time < cast(:etime as time)
                        and cs_busy.end_time > cast(:stime as time)
                 )
                 order by
                       case
                           when (:is_pilates = true and lower(coalesce(i.specialization, '')) ~ '(pilates|reformer)') then 0
                           when (:is_yoga = true and lower(coalesce(i.specialization, '')) like '%yoga%') then 0
                           else 1
                       end asc,
                       i.instructor_id asc
                 limit 1
            ");
            $stAutoCoach->execute([
                ':is_pilates' => $isPilates ? 'true' : 'false',
                ':is_yoga'    => $isYoga ? 'true' : 'false',
                ':sdate'      => $startDt->format('Y-m-d'),
                ':stime'      => $startTime,
                ':etime'      => $endTime,
            ]);
            $foundAuto    = $stAutoCoach->fetchColumn();
            $instructorId = $foundAuto !== false
                ? (int) $foundAuto
                : (int) $pdo->query('select instructor_id from sooma_wellness.instructors order by instructor_id asc limit 1')->fetchColumn();
        }

        $rcMeta        = json_decode((string) ($req['rc_json'] ?? '{}'), true) ?: [];
        $reqPayChoice  = strtolower(trim((string) ($rcMeta['payment_type_choice'] ?? $rcMeta['payment_type'] ?? $rcMeta['payment_method'] ?? '')));
        $reqUserPkgId  = !empty($rcMeta['user_package_id']) ? (int) $rcMeta['user_package_id'] : 0;
        $reqPackageId  = !empty($rcMeta['package_id']) ? (int) $rcMeta['package_id'] : 0;
        $activePackage = null;

        if ($reqPayChoice === 'package' || $reqUserPkgId > 0 || $reqPackageId > 0) {
            if ($reqUserPkgId > 0) {
                $stPkg = $pdo->prepare("
                    select up.user_package_id,
                           up.remaining_sessions,
                           p.package_name
                      from sooma_wellness.user_packages up
                      join sooma_wellness.packages p on p.package_id = up.package_id
                      left join sooma_wellness.payments pay on pay.payment_id = up.payment_id
                     where up.user_package_id = :upid
                       and up.customer_id = :cid
                       and up.remaining_sessions > 0
                       and up.expired_at > clock_timestamp()
                       and (up.payment_id is null or lower(coalesce(pay.verification_status, 'verified')) in ('verified', 'paid', 'settled'))
                     for update of up
                ");
                $stPkg->execute([
                    ':upid' => $reqUserPkgId,
                    ':cid'  => (int) $req['customer_id'],
                ]);
                $activePackage = $stPkg->fetch(PDO::FETCH_ASSOC) ?: null;
            } elseif ($reqPackageId > 0) {
                $stPkg = $pdo->prepare("
                    select up.user_package_id,
                           up.remaining_sessions,
                           p.package_name
                      from sooma_wellness.user_packages up
                      join sooma_wellness.packages p on p.package_id = up.package_id
                      left join sooma_wellness.payments pay on pay.payment_id = up.payment_id
                     where up.package_id = :pkgid
                       and up.customer_id = :cid
                       and up.remaining_sessions > 0
                       and up.expired_at > clock_timestamp()
                       and (up.payment_id is null or lower(coalesce(pay.verification_status, 'verified')) in ('verified', 'paid', 'settled'))
                     order by up.purchased_at asc, up.user_package_id asc
                     limit 1
                     for update of up
                ");
                $stPkg->execute([
                    ':pkgid' => $reqPackageId,
                    ':cid'   => (int) $req['customer_id'],
                ]);
                $activePackage = $stPkg->fetch(PDO::FETCH_ASSOC) ?: null;
            } else {
                $stPkg = $pdo->prepare("
                    select up.user_package_id,
                           up.remaining_sessions,
                           p.package_name
                      from sooma_wellness.user_packages up
                      join sooma_wellness.packages p on p.package_id = up.package_id
                      left join sooma_wellness.payments pay on pay.payment_id = up.payment_id
                     where up.customer_id = :cid
                       and (p.class_id = :class_id or p.class_id is null)
                       and lower(coalesce(p.package_name, '') || ' ' || coalesce(to_jsonb(p)->>'class_type', '') || ' ' || coalesce(to_jsonb(p)->>'package_type', '')) like '%private%'
                       and up.remaining_sessions > 0
                       and up.expired_at > clock_timestamp()
                       and (up.payment_id is null or lower(coalesce(pay.verification_status, 'verified')) in ('verified', 'paid', 'settled'))
                     order by up.purchased_at asc, up.user_package_id asc
                     limit 1
                     for update of up
                ");
                $stPkg->execute([
                    ':cid'      => (int) $req['customer_id'],
                    ':class_id' => (int) $req['class_id'],
                ]);
                $activePackage = $stPkg->fetch(PDO::FETCH_ASSOC) ?: null;
            }
        }

        $isPaidWithPackage = ($activePackage !== null);

        $attendees = [];
        if (!empty($req['attendees_data'])) {
            $decoded = json_decode((string) $req['attendees_data'], true);
            if (is_array($decoded)) {
                $attendees = $decoded;
            }
        }
        if (empty($attendees)) {
            $attendees[] = [
                'name'    => (string) $req['user_name'],
                'phone'   => (string) ($req['user_phone'] ?: '-'),
                'email'   => (string) $req['user_email'],
                'medical' => (string) ($req['medical_notes'] ?? ''),
            ];
        }

        $slotCount = max(1, (int) ($req['attendee_count'] ?? count($attendees)));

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
            ':stime'    => $startTime,
            ':etime'    => $endTime,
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

        $paymentChoice = $isPaidWithPackage ? 'package' : 'dropin';
        $bookingStatus = $isPaidWithPackage ? 'confirmed' : 'waiting_payment';

        if ($isPaidWithPackage) {
            $pdo->prepare("
                update sooma_wellness.user_packages
                   set remaining_sessions = remaining_sessions - 1
                 where user_package_id = :upid
            ")->execute([':upid' => (int) $activePackage['user_package_id']]);
        }

        $bCols = ['customer_id', 'schedule_id', 'payment_type_choice', 'booking_status'];
        $bVals = [':cid', ':sid', ':pchoice', ':bstatus'];
        $bArgs = [
            ':cid'     => (int) $req['customer_id'],
            ':sid'     => $scheduleId,
            ':pchoice' => $paymentChoice,
            ':bstatus' => $bookingStatus,
        ];

        if ($isPaidWithPackage && isset($bookCols['user_package_id'])) {
            $bCols[] = 'user_package_id';
            $bVals[] = ':upid';
            $bArgs[':upid'] = (int) $activePackage['user_package_id'];
        }
        if (isset($bookCols['class_type'])) {
            $bCols[] = 'class_type';
            $bVals[] = ':bctype';
            $bArgs[':bctype'] = 'Private';
        }
        if (isset($bookCols['booked_at'])) {
            $bCols[] = 'booked_at';
            $bVals[] = 'clock_timestamp()';
        }
        if (!$isPaidWithPackage && isset($bookCols['expires_at'])) {
            $bCols[] = 'expires_at';
            $bVals[] = "clock_timestamp() + interval '30 minutes'";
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
            $insAtt->bindValue(':phone', trim((string) ($att['phone'] ?? ($req['user_phone'] ?: '-'))));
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
            'status'       => $bookingStatus,
            'payment_type' => $paymentChoice,
            'package_name' => $isPaidWithPackage ? (string) $activePackage['package_name'] : null,
            'booking_id'   => $bookingId,
            'booking_code' => $bookingCode,
            'level'        => $resolvedLevel,
            'message'      => $isPaidWithPackage
                ? 'Private request approved and automatically confirmed via Package Plan.'
                : 'Private request approved. Customer can now proceed with payment.',
        ]);
    }

    if (!ctype_digit($rawId)) {
        sendJson(422, ['success' => false, 'message' => 'Invalid booking ID.']);
    }

    try {
        $pdo->exec('alter table sooma_wellness.payments add column if not exists rejection_reason text');
        $pdo->exec('alter table sooma_wellness.payments add column if not exists admin_note text');
    } catch (Throwable $ddlEx) {
    }

    $payCols  = getTableColumns($pdo, 'sooma_wellness', 'payments');
    $bookCols = getTableColumns($pdo, 'sooma_wellness', 'bookings');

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
               set booking_status = 'confirmed'
             where booking_id = :bid
        ")->execute([':bid' => $bookingId]);

        if ($paymentId !== null) {
            $paySet = ["verification_status = 'verified'", "verified_at = clock_timestamp()"];
            if (isset($payCols['rejection_reason'])) {
                $paySet[] = 'rejection_reason = null';
            }
            if (isset($payCols['rejection_category'])) {
                $paySet[] = 'rejection_category = null';
            }
            if (isset($payCols['admin_note'])) {
                $paySet[] = 'admin_note = null';
            }
            $pdo->prepare(sprintf(
                'update sooma_wellness.payments set %s where payment_id = :pid',
                implode(', ', $paySet)
            ))->execute([':pid' => $paymentId]);
        }

        $pdo->commit();
        sendJson(200, [
            'success'    => true,
            'booking_id' => $bookingId,
            'status'     => 'confirmed',
        ]);
    }

    $reasonLabel = $allowedReasonsForType[$reasonKey] ?? $rawReason;
    $finalNote   = $note !== '' ? ($reasonLabel . ' - ' . $note) : $reasonLabel;
    $canReupload = in_array($reasonKey, ['wrong_receipt', 'insufficient_funds'], true);

    $bookSet = ["booking_status = 'payment_rejected'"];
    if (isset($bookCols['updated_at'])) {
        $bookSet[] = 'updated_at = clock_timestamp()';
    }
    if ($canReupload && isset($bookCols['expires_at'])) {
        $bookSet[] = "expires_at = greatest(coalesce(expires_at, clock_timestamp()), clock_timestamp() + interval '30 minutes')";
    }

    $pdo->prepare(sprintf(
        'update sooma_wellness.bookings set %s where booking_id = :bid',
        implode(', ', $bookSet)
    ))->execute([':bid' => $bookingId]);

    if ($paymentId !== null) {
        $paySet  = ["verification_status = 'rejected'"];
        $payArgs = [':pid' => $paymentId];

        if (isset($payCols['rejection_reason'])) {
            $paySet[]          = 'rejection_reason = :reason';
            $payArgs[':reason'] = $reasonKey;
        }
        if (isset($payCols['rejection_category'])) {
            $paySet[]           = 'rejection_category = :rej_cat';
            $payArgs[':rej_cat'] = $reasonKey;
        }
        if (isset($payCols['admin_note'])) {
            $paySet[]        = 'admin_note = :note';
            $payArgs[':note'] = $finalNote;
        }
        if (isset($payCols['verified_at'])) {
            $paySet[] = 'verified_at = clock_timestamp()';
        }

        $pdo->prepare(sprintf(
            'update sooma_wellness.payments set %s where payment_id = :pid',
            implode(', ', $paySet)
        ))->execute($payArgs);
    } else {
        $insCols = ['gross_amount', 'payment_method', 'verification_status', 'uploaded_at'];
        $insVals = ['0', "'qris'", "'rejected'", 'clock_timestamp()'];
        $insArgs = [];

        if (isset($payCols['rejection_reason'])) {
            $insCols[]          = 'rejection_reason';
            $insVals[]          = ':reason';
            $insArgs[':reason'] = $reasonKey;
        }
        if (isset($payCols['rejection_category'])) {
            $insCols[]           = 'rejection_category';
            $insVals[]           = ':rej_cat';
            $insArgs[':rej_cat'] = $reasonKey;
        }
        if (isset($payCols['admin_note'])) {
            $insCols[]        = 'admin_note';
            $insVals[]        = ':note';
            $insArgs[':note'] = $finalNote;
        }

        $insPay = $pdo->prepare(sprintf(
            'insert into sooma_wellness.payments (%s) values (%s) returning payment_id',
            implode(', ', $insCols),
            implode(', ', $insVals)
        ));
        $insPay->execute($insArgs);
        $newPaymentId = (int) $insPay->fetchColumn();

        $pdo->prepare("
            update sooma_wellness.bookings
               set payment_id = :pid
             where booking_id = :bid
        ")->execute([':pid' => $newPaymentId, ':bid' => $bookingId]);
    }

    $pdo->commit();
    sendJson(200, [
        'success'            => true,
        'booking_id'         => $bookingId,
        'status'             => 'payment_rejected',
        'rejection_category' => $reasonKey,
        'rejection_reason'   => $reasonKey,
        'retry_url'          => 'payment.php?id=' . $bookingId,
        'can_reupload'       => $canReupload,
        'message'            => ($reasonKey === 'wrong_receipt')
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