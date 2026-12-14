<?php

declare(strict_types=1);

ob_start();

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

header('Content-Type: application/json; charset=utf-8');

/**
 * @return never
 */
function sendJson(int $code, array $payload): void
{
    if (ob_get_length()) {
        ob_clean();
    }
    http_response_code($code);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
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

$connPath = dirname(__DIR__, 2) . '/login-regist/connection.php';
if (!file_exists($connPath)) {
    sendJson(500, ['success' => false, 'message' => 'Database connection file not found.']);
}

require_once $connPath;

if (!isset($pdo) || !$pdo instanceof PDO) {
    sendJson(500, ['success' => false, 'message' => 'PDO connection unavailable.']);
}

/** @var PDO $pdo */

$requestId      = (int) ($_POST['request_id'] ?? 0);
$action         = strtolower(trim((string) ($_POST['action'] ?? '')));
$rawRejCategory = strtolower(trim((string) ($_POST['rejection_category'] ?? $_POST['rejection_reason'] ?? $_POST['reason'] ?? '')));
$adminNote      = trim((string) ($_POST['admin_note'] ?? $_POST['note'] ?? ''));

$rejectionCategory = '';
if ($rawRejCategory !== '') {
    if (
        $rawRejCategory === 'schedule_conflict'
        || str_contains($rawRejCategory, 'schedule')
        || str_contains($rawRejCategory, 'conflict')
        || str_contains($rawRejCategory, 'jadwal')
        || str_contains($rawRejCategory, 'bentrok')
    ) {
        $rejectionCategory = 'schedule_conflict';
    } else {
        sendJson(422, [
            'success' => false,
            'message' => 'Invalid rejection category for private request. Only Schedule Conflict is allowed.',
        ]);
    }
} elseif ($action === 'reject') {
    if (array_key_exists('rejection_category', $_POST)) {
        sendJson(422, [
            'success' => false,
            'message' => 'Please select a rejection category (Schedule Conflict) before rejecting.',
        ]);
    }
    $rejectionCategory = 'schedule_conflict';
}

if ($requestId <= 0 || !in_array($action, ['accept', 'approve', 'reject'], true)) {
    sendJson(422, ['success' => false, 'message' => 'Invalid request_id or action.']);
}

try {
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('set search_path to sooma_wellness, public');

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
               mc.class_name,
               c.user_id as customer_user_id,
               u.name as customer_name,
               u.email as customer_email,
               coalesce(u.phone_number, '') as customer_phone
          from sooma_wellness.request_classes rc
          join sooma_wellness.master_classes mc on mc.class_id = rc.class_id
          join sooma_wellness.customers c on c.customer_id = rc.customer_id
          join sooma_wellness.users u on u.user_id = c.user_id
         where rc.request_id = :rid
         for update of rc
    ");
    $stReq->execute([':rid' => $requestId]);
    $req = $stReq->fetch(PDO::FETCH_ASSOC);

    if (!$req) {
        $pdo->rollBack();
        sendJson(404, ['success' => false, 'message' => 'Private class request not found.']);
    }

    if (strtolower(trim((string) ($req['status'] ?? 'pending'))) !== 'pending') {
        $pdo->rollBack();
        sendJson(409, ['success' => false, 'message' => 'This request has already been processed (' . $req['status'] . ').']);
    }

    if ($action === 'reject') {
        $reasonLabel = 'Schedule Conflict';
        $finalNote   = $adminNote !== '' ? ($reasonLabel . ' - ' . $adminNote) : $reasonLabel;

        $rejSetParts = ["status = 'rejected'"];
        $rejSetArgs  = [':rid' => $requestId];

        if (isset($reqCols['rejection_category'])) {
            $rejSetParts[]          = 'rejection_category = :rej_cat';
            $rejSetArgs[':rej_cat'] = $rejectionCategory;
        }
        if (isset($reqCols['rejection_reason'])) {
            $rejSetParts[]             = 'rejection_reason = :rej_reason';
            $rejSetArgs[':rej_reason'] = $rejectionCategory;
        }
        if (isset($reqCols['admin_note'])) {
            $rejSetParts[]       = 'admin_note = :note';
            $rejSetArgs[':note'] = $finalNote;
        }

        $stRej = $pdo->prepare(sprintf(
            'update sooma_wellness.request_classes set %s where request_id = :rid',
            implode(', ', $rejSetParts)
        ));
        $stRej->execute($rejSetArgs);

        $pdo->commit();
        sendJson(200, [
            'success'            => true,
            'status'             => 'rejected',
            'rejection_category' => $rejectionCategory,
            'rejection_reason'   => $rejectionCategory,
            'message'            => 'Private class request rejected.',
        ]);
    }

    $studioTz   = new DateTimeZone('Asia/Jakarta');
    $todayWib   = new DateTimeImmutable('today', $studioTz);
    $minWib     = $todayWib->modify('+1 day');
    $prefDate   = trim((string) ($req['preferred_date'] ?? ''));
    $reqDateObj = DateTimeImmutable::createFromFormat('!Y-m-d', $prefDate, $studioTz);

    if (!$reqDateObj || $reqDateObj < $minWib) {
        $pdo->rollBack();
        sendJson(422, [
            'success' => false,
            'message' => 'Cannot approve this private request because the preferred date ('
                . ($prefDate !== '' ? $prefDate : '-')
                . ') is already on the same day or has passed (minimum H+1 WIB). Please reject this request.',
        ]);
    }

    $startDt   = new DateTimeImmutable($prefDate . ' ' . $req['preferred_time'], $studioTz);
    $endDt     = $startDt->modify('+1 hour');
    $startTime = $startDt->format('H:i:s');
    $endTime   = $endDt->format('H:i:s');

    $rawCoachChoice = trim((string) ($req['preferred_coach'] ?? ''));
    $isAnyCoach     = ($rawCoachChoice === '' || strcasecmp($rawCoachChoice, 'Any Available Coach') === 0);
    $assignedCoach  = null;

    if (!$isAnyCoach) {
        $cleanCoachName = trim((string) preg_replace('/^coach\s+/i', '', $rawCoachChoice));

        $stCoach = $pdo->prepare("
            select i.instructor_id,
                   u.name as coach_name
              from sooma_wellness.instructors i
              join sooma_wellness.users u on u.user_id = i.user_id
             where lower(trim(u.name)) in (lower(:raw_name), lower(:clean_name))
               and coalesce(nullif(to_jsonb(i)->>'status', ''), 'active') not ilike 'inactive%'
             limit 1
        ");
        $stCoach->execute([
            ':raw_name'   => $rawCoachChoice,
            ':clean_name' => $cleanCoachName,
        ]);
        $coachRow = $stCoach->fetch(PDO::FETCH_ASSOC);

        if (!$coachRow) {
            $pdo->rollBack();
            sendJson(404, [
                'success' => false,
                'message' => 'Requested coach (' . $rawCoachChoice . ') was not found or is inactive.',
            ]);
        }

        $stConflict = $pdo->prepare("
            select count(*)
              from sooma_wellness.class_schedules cs
             where cs.instructor_id = :iid
               and cs.schedule_date = cast(:sdate as date)
               and cs.start_time < cast(:etime as time)
               and cs.end_time > cast(:stime as time)
        ");
        $stConflict->execute([
            ':iid'   => (int) $coachRow['instructor_id'],
            ':sdate' => $prefDate,
            ':stime' => $startTime,
            ':etime' => $endTime,
        ]);

        if ((int) $stConflict->fetchColumn() > 0) {
            $pdo->rollBack();
            sendJson(409, [
                'success' => false,
                'message' => 'Coach ' . $coachRow['coach_name'] . ' already has another class at ' . $startDt->format('H.i') . ' - ' . $endDt->format('H.i') . ' WIB.',
            ]);
        }

        $assignedCoach = $coachRow;
    } else {
        $normClass = strtolower(trim((string) preg_replace('/^(private|regular)\s+/i', '', (string) $req['class_name'])));
        $isYoga    = str_contains($normClass, 'yoga');
        $isPilates = str_contains($normClass, 'pilates') || str_contains($normClass, 'reformer');

        $stAutoCoach = $pdo->prepare("
            with candidate_coaches as (
                select i.instructor_id,
                       u.name as coach_name,
                       case
                           when (:is_pilates = true and (
                               lower(coalesce(i.specialization, '')) ~ '(pilates|reformer)'
                               or exists (
                                   select 1
                                     from sooma_wellness.class_schedules cs_hist
                                     join sooma_wellness.master_classes mc_hist on mc_hist.class_id = cs_hist.class_id
                                    where cs_hist.instructor_id = i.instructor_id
                                      and lower(mc_hist.class_name) ~ '(pilates|reformer)'
                               )
                           )) then 0
                           when (:is_yoga = true and (
                               lower(coalesce(i.specialization, '')) like '%yoga%'
                               or exists (
                                   select 1
                                     from sooma_wellness.class_schedules cs_hist
                                     join sooma_wellness.master_classes mc_hist on mc_hist.class_id = cs_hist.class_id
                                    where cs_hist.instructor_id = i.instructor_id
                                      and lower(mc_hist.class_name) like '%yoga%'
                               )
                           )) then 0
                           else 1
                       end as class_mismatch,
                       (
                           select count(*)
                             from sooma_wellness.class_schedules cs_priv
                            where cs_priv.instructor_id = i.instructor_id
                              and lower(coalesce(cs_priv.class_type, '')) = 'private'
                       ) as private_count,
                       (
                           select count(*)
                             from sooma_wellness.class_schedules cs_week
                            where cs_week.instructor_id = i.instructor_id
                              and cs_week.schedule_date >= date_trunc('week', cast(:sdate as timestamp))::date
                              and cs_week.schedule_date < (date_trunc('week', cast(:sdate as timestamp)) + interval '7 days')::date
                       ) as weekly_schedule_count
                  from sooma_wellness.instructors i
                  join sooma_wellness.users u on u.user_id = i.user_id
                 where coalesce(nullif(to_jsonb(i)->>'status', ''), 'active') not ilike 'inactive%'
                   and not exists (
                       select 1
                         from sooma_wellness.class_schedules cs_busy
                        where cs_busy.instructor_id = i.instructor_id
                          and cs_busy.schedule_date = cast(:sdate as date)
                          and cs_busy.start_time < cast(:etime as time)
                          and cs_busy.end_time > cast(:stime as time)
                   )
            )
            select instructor_id,
                   coach_name,
                   private_count,
                   weekly_schedule_count
              from candidate_coaches
             where class_mismatch = 0
             order by
                   case when private_count = 0 then 0 else 1 end asc,
                   weekly_schedule_count asc,
                   private_count asc,
                   instructor_id asc
             limit 1
        ");
        $stAutoCoach->execute([
            ':is_pilates' => $isPilates ? 'true' : 'false',
            ':is_yoga'    => $isYoga ? 'true' : 'false',
            ':sdate'      => $prefDate,
            ':stime'      => $startTime,
            ':etime'      => $endTime,
        ]);
        $assignedCoach = $stAutoCoach->fetch(PDO::FETCH_ASSOC) ?: null;

        if (!$assignedCoach) {
            $pdo->rollBack();
            sendJson(409, [
                'success' => false,
                'message' => 'No available coach found for ' . $req['class_name'] . ' on ' . $startDt->format('d M Y H.i') . ' WIB.',
            ]);
        }
    }

    $assignedInstructorId = (int) $assignedCoach['instructor_id'];
    $assignedCoachName    = (string) $assignedCoach['coach_name'];

    $attendeesList = json_decode((string) ($req['attendees_data'] ?? '[]'), true);
    if (!is_array($attendeesList) || empty($attendeesList)) {
        $attendeesList = [[
            'name'    => $req['customer_name'],
            'phone'   => $req['customer_phone'] ?: '-',
            'email'   => $req['customer_email'],
            'medical' => $req['medical_notes'] ?? '',
        ]];
    }

    $attendeeCount = max(1, (int) ($req['attendee_count'] ?? count($attendeesList)));
    $resolvedLevel = trim((string) ($req['level'] ?? '')) ?: 'Beginner';

    $sCols = ['class_id', 'instructor_id', 'schedule_date', 'start_time', 'end_time', 'member_slot'];
    $sVals = [':class_id', ':instructor_id', 'cast(:schedule_date as date)', 'cast(:start_time as time)', 'cast(:end_time as time)', ':member_slot'];
    $sArgs = [
        ':class_id'      => (int) $req['class_id'],
        ':instructor_id' => $assignedInstructorId,
        ':schedule_date' => $prefDate,
        ':start_time'    => $startTime,
        ':end_time'      => $endTime,
        ':member_slot'   => $attendeeCount,
    ];

    if (isset($schedCols['class_type'])) {
        $sCols[] = 'class_type';
        $sVals[] = ':class_type';
        $sArgs[':class_type'] = 'Private';
    }
    if (isset($schedCols['level'])) {
        $sCols[] = 'level';
        $sVals[] = ':level';
        $sArgs[':level'] = $resolvedLevel;
    }

    $stInsSched = $pdo->prepare(sprintf(
        'insert into sooma_wellness.class_schedules (%s) values (%s) returning schedule_id',
        implode(', ', $sCols),
        implode(', ', $sVals)
    ));
    $stInsSched->execute($sArgs);
    $scheduleId = (int) $stInsSched->fetchColumn();

    $rcMeta        = json_decode((string) ($req['rc_json'] ?? '{}'), true) ?: [];
    $reqPayChoice  = strtolower(trim((string) ($rcMeta['payment_type_choice'] ?? $rcMeta['payment_type'] ?? '')));
    $reqUserPkgId  = !empty($rcMeta['user_package_id']) ? (int) $rcMeta['user_package_id'] : 0;
    $reqPackageId  = !empty($rcMeta['package_id']) ? (int) $rcMeta['package_id'] : 0;
    $activePackage = null;

    if ($reqPayChoice !== 'dropin') {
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
                 order by up.expired_at asc, up.user_package_id asc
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
                   and p.class_id = :class_id
                   and up.remaining_sessions > 0
                   and up.expired_at > clock_timestamp()
                   and (up.payment_id is null or lower(coalesce(pay.verification_status, 'verified')) in ('verified', 'paid', 'settled'))
                 order by
                       case when lower(p.package_name) like '%private%' then 0 else 1 end asc,
                       up.expired_at asc,
                       up.user_package_id asc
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
    $paymentChoice     = $isPaidWithPackage ? 'package' : 'dropin';
    $bookingStatus     = $isPaidWithPackage ? 'confirmed' : 'waiting_payment';

    if ($isPaidWithPackage) {
        $pdo->prepare("
            update sooma_wellness.user_packages
               set remaining_sessions = remaining_sessions - 1
             where user_package_id = :upid
        ")->execute([':upid' => (int) $activePackage['user_package_id']]);
    }

    $bCols = ['customer_id', 'schedule_id', 'payment_type_choice', 'booking_status'];
    $bVals = [':customer_id', ':schedule_id', ':pchoice', ':bstatus'];
    $bArgs = [
        ':customer_id' => (int) $req['customer_id'],
        ':schedule_id' => $scheduleId,
        ':pchoice'     => $paymentChoice,
        ':bstatus'     => $bookingStatus,
    ];

    if ($isPaidWithPackage && isset($bookCols['user_package_id'])) {
        $bCols[] = 'user_package_id';
        $bVals[] = ':upid';
        $bArgs[':upid'] = (int) $activePackage['user_package_id'];
    }
    if (isset($bookCols['class_type'])) {
        $bCols[] = 'class_type';
        $bVals[] = ':b_class_type';
        $bArgs[':b_class_type'] = 'Private';
    }
    if (!$isPaidWithPackage && isset($bookCols['expires_at'])) {
        $bCols[] = 'expires_at';
        $bVals[] = "clock_timestamp() + interval '24 hours'";
    }

    $stInsBooking = $pdo->prepare(sprintf(
        'insert into sooma_wellness.bookings (%s) values (%s) returning booking_id',
        implode(', ', $bCols),
        implode(', ', $bVals)
    ));
    $stInsBooking->execute($bArgs);
    $bookingId   = (int) $stInsBooking->fetchColumn();
    $bookingCode = sprintf('BK-%04d', $bookingId);

    if (isset($bookCols['booking_code'])) {
        $pdo->prepare('update sooma_wellness.bookings set booking_code = :code where booking_id = :bid')
            ->execute([':code' => $bookingCode, ':bid' => $bookingId]);
    }

    $findUser = $pdo->prepare('select user_id from sooma_wellness.users where lower(email) = lower(:e) limit 1');

    foreach ($attendeesList as $idx => $att) {
        if ($idx === 0) {
            $attUid = (int) $req['customer_user_id'];
        } else {
            $findUser->execute([':e' => trim((string) ($att['email'] ?? ''))]);
            $found  = $findUser->fetchColumn();
            $attUid = $found !== false ? (int) $found : null;
        }

        $aCols = ['booking_id', 'user_id', 'attendee_name', 'phone', 'email', 'medical_notes'];
        $aVals = [':booking_id', ':user_id', ':attendee_name', ':phone', ':email', ':medical_notes'];

        if (isset($attCols['not_pregnant'])) {
            $aCols[] = 'not_pregnant';
            $aVals[] = ':not_pregnant';
        }

        $stInsAtt = $pdo->prepare(sprintf(
            'insert into sooma_wellness.booking_attendees (%s) values (%s)',
            implode(', ', $aCols),
            implode(', ', $aVals)
        ));

        $medVal = trim((string) ($att['medical'] ?? ''));
        $stInsAtt->bindValue(':booking_id', $bookingId, PDO::PARAM_INT);
        $stInsAtt->bindValue(':user_id', $attUid, $attUid !== null ? PDO::PARAM_INT : PDO::PARAM_NULL);
        $stInsAtt->bindValue(':attendee_name', trim((string) ($att['name'] ?? $req['customer_name'])));
        $stInsAtt->bindValue(':phone', trim((string) ($att['phone'] ?? ($req['customer_phone'] ?: '-'))));
        $stInsAtt->bindValue(':email', trim((string) ($att['email'] ?? $req['customer_email'])));
        $stInsAtt->bindValue(':medical_notes', $medVal !== '' ? $medVal : null, $medVal !== '' ? PDO::PARAM_STR : PDO::PARAM_NULL);

        if (isset($attCols['not_pregnant'])) {
            $stInsAtt->bindValue(':not_pregnant', !empty($att['not_pregnant']) ? 'true' : 'false', PDO::PARAM_STR);
        }

        $stInsAtt->execute();
    }

    $reqSetParts = ["status = 'approved'"];
    $reqSetArgs  = [':rid' => $requestId];

    if (isset($reqCols['preferred_coach'])) {
        $reqSetParts[]             = 'preferred_coach = :coach_name';
        $reqSetArgs[':coach_name'] = $assignedCoachName;
    }
    if (isset($reqCols['admin_note'])) {
        $reqSetParts[]             = 'admin_note = :admin_note';
        $reqSetArgs[':admin_note'] = $adminNote !== '' ? $adminNote : null;
    }
    if (isset($reqCols['schedule_id'])) {
        $reqSetParts[]      = 'schedule_id = :sid';
        $reqSetArgs[':sid'] = $scheduleId;
    }
    if (isset($reqCols['booking_id'])) {
        $reqSetParts[]      = 'booking_id = :bid';
        $reqSetArgs[':bid'] = $bookingId;
    }

    $stUpdReq = $pdo->prepare(sprintf(
        'update sooma_wellness.request_classes set %s where request_id = :rid',
        implode(', ', $reqSetParts)
    ));
    $stUpdReq->execute($reqSetArgs);

    $pdo->commit();

    sendJson(200, [
        'success'        => true,
        'status'         => 'approved',
        'booking_status' => $bookingStatus,
        'payment_type'   => $paymentChoice,
        'package_name'   => $isPaidWithPackage ? (string) $activePackage['package_name'] : null,
        'request_id'     => $requestId,
        'schedule_id'    => $scheduleId,
        'booking_id'     => $bookingId,
        'booking_code'   => $bookingCode,
        'level'          => $resolvedLevel,
        'assigned_coach' => $assignedCoachName,
        'message'        => $isPaidWithPackage
            ? 'Private request approved, assigned to Coach ' . $assignedCoachName . ', and confirmed via Package Plan.'
            : 'Private request approved and assigned to Coach ' . $assignedCoachName . '.',
    ]);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('[handler-request-private] ' . $e->getMessage());
    sendJson(500, [
        'success' => false,
        'message' => 'Failed to process private request. Please try again.',
    ]);
}