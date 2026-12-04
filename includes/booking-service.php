<?php

declare(strict_types=1);

const BD_HOLD_MINUTES = 30;

if (!function_exists('e')) {
    function e(?string $v): string
    {
        return htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

function bd_validate_booking_window(string $scheduleDate, string $startTime, string $classType = 'Regular'): ?string
{
    if (stripos($classType, 'private') !== false) {
        return null;
    }

    $tz = new DateTimeZone('Asia/Jakarta');
    $nowWib = new DateTimeImmutable('now', $tz);
    $todayStart = $nowWib->setTime(0, 0, 0);

    $cleanDate = trim($scheduleDate);
    $cleanTime = substr(trim($startTime), 0, 5);

    $startDt = DateTimeImmutable::createFromFormat('!Y-m-d H:i', "{$cleanDate} {$cleanTime}", $tz);
    $schedDay = DateTimeImmutable::createFromFormat('!Y-m-d', $cleanDate, $tz);

    if (!$startDt || !$schedDay || $schedDay->format('Y-m-d') !== $cleanDate) {
        return 'Invalid class schedule date or time.';
    }

    $schedDayStart = $schedDay->setTime(0, 0, 0);
    $dayDiff = (int) $todayStart->diff($schedDayStart)->format('%r%a');

    if ($dayDiff > 3) {
        $daysUntilOpen = $dayDiff - 3;
        $unit = $daysUntilOpen === 1 ? 'day' : 'days';
        return "This class is not open for booking yet. Upcoming in {$daysUntilOpen} {$unit}.";
    }

    $secondsUntilStart = $startDt->getTimestamp() - $nowWib->getTimestamp();
    if ($secondsUntilStart <= 24 * 3600) {
        return 'Booking for this class is unavailable because it starts in less than 24 hours.';
    }

    return null;
}

function bd_pdo(): PDO
{
    static $cachedPdo = null;
    if ($cachedPdo instanceof PDO) {
        return $cachedPdo;
    }

    $connFile = __DIR__ . '/../login-regist/connection.php';
    if (file_exists($connFile)) {
        require_once $connFile;
    }

    $found = null;
    foreach (['pdo', 'conn', 'db', 'koneksi', 'dbh'] as $varName) {
        if (isset($$varName) && $$varName instanceof PDO) {
            $found = $$varName;
            break;
        }
        if (isset($GLOBALS[$varName]) && $GLOBALS[$varName] instanceof PDO) {
            $found = $GLOBALS[$varName];
            break;
        }
    }

    if (!$found instanceof PDO) {
        $url = (string) (getenv('DATABASE_URL') ?: ($_ENV['DATABASE_URL'] ?? $_SERVER['DATABASE_URL'] ?? ''));

        if ($url !== '') {
            $p = parse_url($url);
            if ($p === false || empty($p['host'])) {
                throw new RuntimeException('DATABASE_URL is invalid.');
            }
            parse_str($p['query'] ?? '', $q);
            $host = $p['host'];
            $port = (int) ($p['port'] ?? 5432);
            $name = ltrim((string) ($p['path'] ?? ''), '/');
            $user = urldecode((string) ($p['user'] ?? ''));
            $pass = urldecode((string) ($p['pass'] ?? ''));
            $ssl  = (string) ($q['sslmode'] ?? 'require');
        } else {
            $host = (string) getenv('PGHOST');
            $port = (int) (getenv('PGPORT') ?: 5432);
            $name = (string) getenv('PGDATABASE');
            $user = (string) getenv('PGUSER');
            $pass = (string) getenv('PGPASSWORD');
            $ssl  = (string) (getenv('PGSSLMODE') ?: 'require');
        }

        if ($host === '' || $name === '') {
            throw new RuntimeException('Database PDO instance not found in login-regist/connection.php.');
        }

        $found = new PDO(
            sprintf('pgsql:host=%s;port=%d;dbname=%s;sslmode=%s', $host, $port, $name, $ssl),
            $user,
            $pass
        );
    }

    $found->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $found->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $found->exec('SET search_path TO sooma_wellness, public');

    $cachedPdo = $found;
    return $cachedPdo;
}

function bd_ensure_class_type_schema(PDO $pdo): void
{
    static $checked = false;
    if ($checked) {
        return;
    }
    try {
        $pdo->exec("ALTER TABLE sooma_wellness.class_schedules ADD COLUMN IF NOT EXISTS class_type VARCHAR(20) NOT NULL DEFAULT 'Regular'");
        $pdo->exec("ALTER TABLE sooma_wellness.bookings ADD COLUMN IF NOT EXISTS class_type VARCHAR(20) NOT NULL DEFAULT 'Regular'");
        $pdo->exec("ALTER TABLE sooma_wellness.bookings ADD COLUMN IF NOT EXISTS user_package_id INT NULL");
    } catch (Throwable $e) {
    }
    $checked = true;
}

function bd_resolve_class_type(PDO $pdo, int $scheduleId, array $classQuery): string
{
    if ($scheduleId > 0) {
        try {
            $st = $pdo->prepare(
                "SELECT COALESCE(NULLIF(TRIM(COALESCE(to_jsonb(cs)->>'class_type', to_jsonb(cs)->>'type')), ''), 'Regular')
                   FROM sooma_wellness.class_schedules cs
                  WHERE cs.schedule_id = :sid
                  LIMIT 1"
            );
            $st->execute([':sid' => $scheduleId]);
            $dbType = (string) ($st->fetchColumn() ?: '');
            if ($dbType !== '') {
                return strcasecmp($dbType, 'private') === 0 ? 'Private' : 'Regular';
            }
        } catch (Throwable $e) {
        }
    }

    $raw = trim((string) ($classQuery['type'] ?? $classQuery['class_type'] ?? $classQuery['type_class'] ?? ''));
    if ($raw !== '') {
        return strcasecmp($raw, 'private') === 0 ? 'Private' : 'Regular';
    }

    return 'Regular';
}

function bd_get_or_create_customer_id(PDO $pdo, int $userId): int
{
    $st = $pdo->prepare('SELECT customer_id FROM customers WHERE user_id = :uid LIMIT 1');
    $st->execute([':uid' => $userId]);
    $cid = $st->fetchColumn();
    if ($cid !== false) {
        return (int) $cid;
    }

    $ins = $pdo->prepare('INSERT INTO customers (user_id) VALUES (:uid) RETURNING customer_id');
    $ins->execute([':uid' => $userId]);
    return (int) $ins->fetchColumn();
}

function bd_get_packages(int $userId): array
{
    if ($userId <= 0) {
        return [];
    }
    try {
        $pdo = bd_pdo();
        $st = $pdo->prepare(
            "SELECT up.user_package_id AS id,
                    p.package_name AS name,
                    COALESCE(
                        NULLIF(TRIM(mc.class_name), ''),
                        NULLIF(TRIM(to_jsonb(p)->>'category'), ''),
                        NULLIF(TRIM(to_jsonb(p)->>'class_category'), ''),
                        'All Classes'
                    ) AS category,
                    COALESCE(
                        NULLIF(TRIM(mc.class_name), ''),
                        NULLIF(TRIM(to_jsonb(p)->>'category'), ''),
                        'All Classes'
                    ) AS type,
                    up.remaining_sessions AS remaining,
                    p.total_sessions AS total
               FROM sooma_wellness.user_packages up
               JOIN sooma_wellness.packages p ON p.package_id = up.package_id
               LEFT JOIN sooma_wellness.master_classes mc ON mc.class_id = p.class_id
               JOIN sooma_wellness.customers c ON c.customer_id = up.customer_id
               LEFT JOIN sooma_wellness.payments pay ON pay.payment_id = up.payment_id
              WHERE c.user_id = :uid
                AND COALESCE(NULLIF(TRIM(to_jsonb(up)->>'status'), ''), 'active') = 'active'
                AND up.remaining_sessions > 0
                AND up.expired_at > clock_timestamp()
                AND (up.payment_id IS NULL OR LOWER(COALESCE(pay.verification_status, '')) IN ('verified', 'confirmed', 'approved', 'paid'))
              ORDER BY up.user_package_id DESC"
        );
        $st->execute([':uid' => $userId]);
        $rows = $st->fetchAll();
        if ($rows) {
            return $rows;
        }
    } catch (Throwable $e) {
    }
    return [];
}

function bd_parse_submission(array $post): array
{
    $attendees = [];
    foreach ((array) ($post['attendees'] ?? []) as $row) {
        if (!is_array($row)) {
            continue;
        }
        $attendees[] = [
            'name'         => trim((string) ($row['name'] ?? '')),
            'phone'        => (string) preg_replace('/[^\d+]/', '', (string) ($row['phone'] ?? '')),
            'email'        => trim((string) ($row['email'] ?? '')),
            'medical'      => trim((string) ($row['medical'] ?? '')),
            'not_pregnant' => !empty($row['not_pregnant']) ? '1' : '',
        ];
        if (count($attendees) >= 2) {
            break;
        }
    }

    $method = in_array($post['payment_method'] ?? '', ['dropin', 'package'], true)
        ? (string) $post['payment_method'] : 'dropin';

    return [
        'attendees'      => $attendees,
        'payment_method' => $method,
        'package_id'     => (string) ($post['package_id'] ?? ''),
        'agree'          => !empty($post['agree']),
    ];
}

function bd_validate_submission(array $data, array $packages): array
{
    $errors = [];

    if (!$data['attendees']) {
        $errors['form'] = 'Please add at least one attendee.';
    }
    foreach ($data['attendees'] as $i => $a) {
        if ($a['name'] === '' || strlen($a['name']) > 150) {
            $errors["attendees.$i.name"] = 'Please enter the attendee name.';
        }
        if (!preg_match('/^(\+62|62|0)8\d{7,12}$/', $a['phone'])) {
            $errors["attendees.$i.phone"] = 'Enter a valid Indonesian phone number.';
        }
        if (!filter_var($a['email'], FILTER_VALIDATE_EMAIL) || strlen($a['email']) > 190) {
            $errors["attendees.$i.email"] = 'Enter a valid email address.';
        }
    }

    if ($data['payment_method'] === 'package') {
        $selected = null;
        foreach ($packages as $pkg) {
            if ((string) $pkg['id'] === $data['package_id']) {
                $selected = $pkg;
            }
        }
        if (!$selected) {
            $errors['package'] = 'Please choose a package.';
        } elseif ((int) $selected['remaining'] < count($data['attendees'])) {
            $errors['package'] = 'Your package does not have enough remaining sessions.';
        }
    }

    if (!$data['agree']) {
        $errors['agree'] = 'You must agree to the Terms & Conditions.';
    }
    return $errors;
}

function bd_sanitize_class_query(string $raw): array
{
    parse_str($raw, $q);
    $out = [];
    foreach (['scheduleId', 'schedule_id', 'date', 'start', 'end', 'instructor', 'className', 'category', 'level', 'type', 'class_type', 'slot', 'capacity'] as $k) {
        if (isset($q[$k]) && is_scalar($q[$k])) {
            $out[$k] = substr((string) $q[$k], 0, 60);
        }
    }
    return $out;
}

function bd_active_hold_sql(string $a = 'b'): string
{
    return "({$a}.booking_status IN ('confirmed', 'waiting_verification')"
        . " OR ({$a}.booking_status = 'waiting_payment' AND ({$a}.expires_at IS NULL OR {$a}.expires_at > clock_timestamp())))";
}

function bd_find_or_create_schedule(PDO $pdo, array $q): ?array
{
    $sid = $q['schedule_id'] ?? $q['scheduleId'] ?? '';
    if ($sid !== '' && ctype_digit((string) $sid) && (int) $sid > 0) {
        $st = $pdo->prepare(
            "SELECT cs.schedule_id AS id,
                    cs.schedule_date::text AS schedule_date,
                    SUBSTRING(cs.start_time::text, 1, 5) AS start_time,
                    SUBSTRING(cs.end_time::text, 1, 5) AS end_time,
                    cs.member_slot AS capacity,
                    COALESCE(mc.price, 120000)::int AS price,
                    COALESCE(NULLIF(TRIM(COALESCE(to_jsonb(cs)->>'class_type', to_jsonb(cs)->>'type')), ''), 'Regular') AS class_type
               FROM class_schedules cs
               JOIN master_classes mc ON mc.class_id = cs.class_id
              WHERE cs.schedule_id = :sid LIMIT 1"
        );
        $st->execute([':sid' => (int) $sid]);
        if ($row = $st->fetch()) {
            return $row;
        }
    }

    $st = $pdo->prepare(
        "SELECT cs.schedule_id AS id,
                cs.schedule_date::text AS schedule_date,
                SUBSTRING(cs.start_time::text, 1, 5) AS start_time,
                SUBSTRING(cs.end_time::text, 1, 5) AS end_time,
                cs.member_slot AS capacity,
                COALESCE(mc.price, 120000)::int AS price,
                COALESCE(NULLIF(TRIM(COALESCE(to_jsonb(cs)->>'class_type', to_jsonb(cs)->>'type')), ''), 'Regular') AS class_type
           FROM class_schedules cs
           JOIN master_classes mc ON mc.class_id = cs.class_id
           JOIN instructors inst ON inst.instructor_id = cs.instructor_id
           JOIN users u ON u.user_id = inst.user_id
          WHERE cs.schedule_date = CAST(:d AS date)
            AND cs.start_time = CAST(:s AS time)
            AND LOWER(u.name) = LOWER(:inst)
            AND (LOWER(mc.class_name) = LOWER(:cat) OR LOWER(mc.class_name) = LOWER(:cls))
          LIMIT 1"
    );
    $st->execute([
        ':d'    => (string) ($q['date'] ?? ''),
        ':s'    => (string) ($q['start'] ?? ''),
        ':inst' => (string) ($q['instructor'] ?? ''),
        ':cat'  => (string) ($q['category'] ?? ''),
        ':cls'  => (string) ($q['className'] ?? ''),
    ]);

    return $st->fetch() ?: null;
}

function bd_schedule_availability(PDO $pdo, int $scheduleId, int $excludeBookingId = 0): ?array
{
    $st = $pdo->prepare(
        'SELECT cs.member_slot AS capacity,
                COALESCE(mc.price, 120000)::int AS price,
                COALESCE((
                    SELECT COUNT(ba.attendee_id)
                      FROM booking_attendees ba
                      JOIN bookings b ON b.booking_id = ba.booking_id
                     WHERE b.schedule_id = cs.schedule_id
                       AND b.booking_id <> :ex
                       AND ' . bd_active_hold_sql('b') . '
                ), 0) AS used
           FROM class_schedules cs
           JOIN master_classes mc ON mc.class_id = cs.class_id
          WHERE cs.schedule_id = :id'
    );
    $st->execute([':ex' => $excludeBookingId, ':id' => $scheduleId]);
    $r = $st->fetch();
    if (!$r) {
        return null;
    }

    $capacity = (int) $r['capacity'];
    $used     = (int) $r['used'];
    return [
        'capacity' => $capacity,
        'price'    => (int) $r['price'],
        'used'     => $used,
        'left'     => max(0, $capacity - $used),
    ];
}

function bd_expire_booking_and_refund_package(PDO $pdo, int $bookingId): void
{
    $st = $pdo->prepare(
        "SELECT booking_id, payment_type_choice, booking_status,
                (SELECT COUNT(*) FROM sooma_wellness.booking_attendees ba WHERE ba.booking_id = b.booking_id) AS attendee_cnt,
                NULLIF(to_jsonb(b)->>'user_package_id', '')::int AS up_id
           FROM sooma_wellness.bookings b
          WHERE b.booking_id = :id
            AND b.booking_status = 'waiting_payment'
            AND b.expires_at IS NOT NULL
            AND b.expires_at <= clock_timestamp()
          FOR UPDATE"
    );
    $st->execute([':id' => $bookingId]);
    $b = $st->fetch();
    if (!$b) {
        return;
    }

    $pdo->prepare(
        "UPDATE sooma_wellness.bookings
            SET booking_status = 'expired', updated_at = clock_timestamp()
          WHERE booking_id = :id"
    )->execute([':id' => $bookingId]);

    if ($b['payment_type_choice'] === 'package' && !empty($b['up_id']) && (int) $b['attendee_cnt'] > 0) {
        $pdo->prepare(
            "UPDATE sooma_wellness.user_packages
                SET remaining_sessions = remaining_sessions + :qty,
                    status = CASE WHEN remaining_sessions + :qty > 0 AND expired_at > clock_timestamp() THEN 'active' ELSE status END
              WHERE user_package_id = :upid"
        )->execute([
            ':qty'  => (int) $b['attendee_cnt'],
            ':upid' => (int) $b['up_id'],
        ]);
    }
}

function bd_deduct_user_package(PDO $pdo, int $customerId, int $userPackageId, int $sessionsToDeduct, string $targetCategory = ''): array
{
    if ($userPackageId <= 0) {
        return ['ok' => false, 'message' => 'Please select a valid package.'];
    }

    $st = $pdo->prepare(
        "SELECT up.user_package_id, up.remaining_sessions, up.expired_at,
                COALESCE(NULLIF(TRIM(to_jsonb(up)->>'status'), ''), 'active') AS pkg_status,
                LOWER(COALESCE(NULLIF(TRIM(mc.class_name), ''), NULLIF(TRIM(to_jsonb(p)->>'category'), ''), 'all')) AS pkg_cat
           FROM sooma_wellness.user_packages up
           JOIN sooma_wellness.packages p ON p.package_id = up.package_id
           LEFT JOIN sooma_wellness.master_classes mc ON mc.class_id = p.class_id
          WHERE up.user_package_id = :upid
            AND up.customer_id = :cid
          FOR UPDATE OF up"
    );
    $st->execute([
        ':upid' => $userPackageId,
        ':cid'  => $customerId,
    ]);
    $pkg = $st->fetch();

    if (!$pkg) {
        return ['ok' => false, 'message' => 'Selected package was not found for your account.'];
    }
    if (($pkg['pkg_status'] ?? 'active') !== 'active') {
        return ['ok' => false, 'message' => 'Your selected package is not active yet. Please wait for admin verification.'];
    }
    if (strtotime((string) $pkg['expired_at']) <= time()) {
        return ['ok' => false, 'message' => 'Your selected package has already expired.'];
    }

    $normTarget = strtolower(trim($targetCategory));
    $normPkg    = strtolower(trim((string) ($pkg['pkg_cat'] ?? 'all')));
    $targetKey  = (str_contains($normTarget, 'pilates') || str_contains($normTarget, 'reformer') || str_contains($normTarget, 'mat'))
        ? 'pilates'
        : (str_contains($normTarget, 'yoga') ? 'yoga' : 'all');
    $pkgKey     = (str_contains($normPkg, 'pilates') || str_contains($normPkg, 'reformer') || str_contains($normPkg, 'mat'))
        ? 'pilates'
        : (str_contains($normPkg, 'yoga') ? 'yoga' : 'all');

    if ($pkgKey !== 'all' && $targetKey !== 'all' && $pkgKey !== $targetKey) {
        return ['ok' => false, 'message' => 'Selected package does not match this class category.'];
    }

    if ((int) $pkg['remaining_sessions'] < $sessionsToDeduct) {
        return ['ok' => false, 'message' => 'Your package does not have enough remaining sessions.'];
    }

    $upd = $pdo->prepare(
        "UPDATE sooma_wellness.user_packages
            SET remaining_sessions = remaining_sessions - :qty
          WHERE user_package_id = :upid
            AND COALESCE(NULLIF(TRIM(to_jsonb(user_packages)->>'status'), ''), 'active') = 'active'
            AND remaining_sessions >= :qty
          RETURNING remaining_sessions"
    );
    $upd->execute([
        ':qty'  => $sessionsToDeduct,
        ':upid' => $userPackageId,
    ]);

    if ($upd->fetchColumn() === false) {
        return ['ok' => false, 'message' => 'Unable to deduct package sessions. Please try again.'];
    }

    return ['ok' => true];
}

function bd_reserve_slot(PDO $pdo, int $scheduleId, int $userId, array $data, array $classQuery, int $sessionBookingId = 0): array
{
    $count     = count($data['attendees']);
    $isPackage = $data['payment_method'] === 'package';
    $holdExpr  = sprintf("clock_timestamp() + interval '%d minutes'", BD_HOLD_MINUTES);
    $remaining = "GREATEST(0, CEIL(EXTRACT(EPOCH FROM (expires_at - clock_timestamp()))))::int";
    $step      = 'init';

    try {
        $step = 'reset_transaction';
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $pdo->exec('SET search_path TO sooma_wellness, public');
        bd_ensure_class_type_schema($pdo);

        $pdo->beginTransaction();

        $step = 'find_schedule';
        $schedLookup = $classQuery;
        $schedLookup['schedule_id'] = $scheduleId;
        $schedule = bd_find_or_create_schedule($pdo, $schedLookup);
        if (!$schedule) {
            $pdo->rollBack();
            return ['status' => 'error', 'http' => 404, 'message' => 'This class schedule could not be found.'];
        }

        $resolvedScheduleId = (int) $schedule['id'];
        $classType = bd_resolve_class_type($pdo, $resolvedScheduleId, $classQuery);

        $step = 'validate_booking_window';
        $windowError = bd_validate_booking_window(
            (string) ($schedule['schedule_date'] ?? $classQuery['date'] ?? ''),
            (string) ($schedule['start_time'] ?? $classQuery['start'] ?? ''),
            $classType
        );
        if ($windowError !== null) {
            $pdo->rollBack();
            return [
                'status'  => 'unavailable',
                'http'    => 422,
                'message' => $windowError,
            ];
        }

        $step = 'expire_old_holds';
        $expStmt = $pdo->prepare(
            "SELECT booking_id
               FROM sooma_wellness.bookings
              WHERE schedule_id = :sid
                AND booking_status = 'waiting_payment'
                AND expires_at <= clock_timestamp()"
        );
        $expStmt->execute([':sid' => $resolvedScheduleId]);
        foreach ($expStmt->fetchAll(PDO::FETCH_COLUMN) as $expBookingId) {
            bd_expire_booking_and_refund_package($pdo, (int) $expBookingId);
        }

        $step = 'get_customer';
        $customerId = bd_get_or_create_customer_id($pdo, $userId);

        $step = 'find_existing_booking';
        $st = $pdo->prepare(
            "SELECT booking_id AS id, booking_code, booking_status AS status, payment_type_choice,
                    (SELECT COUNT(*) FROM sooma_wellness.booking_attendees ba WHERE ba.booking_id = bookings.booking_id) AS old_attendee_cnt,
                    NULLIF(to_jsonb(bookings)->>'user_package_id', '')::int AS old_up_id
               FROM sooma_wellness.bookings
              WHERE schedule_id = :sid
                AND booking_status IN ('waiting_payment', 'waiting_verification', 'confirmed')
                AND (booking_id = :sess OR customer_id = :cid)
              ORDER BY booking_id DESC LIMIT 1
              FOR UPDATE"
        );
        $st->execute([':sid' => $resolvedScheduleId, ':sess' => $sessionBookingId, ':cid' => $customerId]);
        $existing = $st->fetch() ?: null;

        if ($existing && $existing['status'] !== 'waiting_payment') {
            $pdo->commit();
            return [
                'status'  => 'existing',
                'booking' => [
                    'id'         => (int) $existing['id'],
                    'code'       => $existing['booking_code'] ?: sprintf('BK-%04d', $existing['id']),
                    'class_type' => $classType,
                ]
            ];
        }
        $excludeId = $existing ? (int) $existing['id'] : 0;

        $step = 'count_used_slots';
        $st = $pdo->prepare(
            'SELECT COALESCE(COUNT(ba.attendee_id), 0)
               FROM sooma_wellness.booking_attendees ba
               JOIN sooma_wellness.bookings b ON b.booking_id = ba.booking_id
              WHERE b.schedule_id = :sid AND b.booking_id <> :ex AND ' . bd_active_hold_sql('b')
        );
        $st->execute([':sid' => $resolvedScheduleId, ':ex' => $excludeId]);
        $used = (int) $st->fetchColumn();
        $left = (int) $schedule['capacity'] - $used;

        if ($left < $count) {
            $pdo->rollBack();
            return [
                'status'     => 'full',
                'http'       => 409,
                'slots_left' => max(0, $left),
                'message'    => $left <= 0
                    ? 'Oops, sorry! The last spot in your selected class has just been booked. Kindly choose another available class.'
                    : sprintf('Only %d slot%s left, but you selected %d attendees.', $left, $left === 1 ? ' is' : 's are', $count),
            ];
        }

        if ($existing && ($existing['payment_type_choice'] ?? '') === 'package' && !empty($existing['old_up_id']) && (int) $existing['old_attendee_cnt'] > 0) {
            $pdo->prepare(
                "UPDATE sooma_wellness.user_packages
                    SET remaining_sessions = remaining_sessions + :qty
                  WHERE user_package_id = :upid"
            )->execute([
                ':qty'  => (int) $existing['old_attendee_cnt'],
                ':upid' => (int) $existing['old_up_id'],
            ]);
        }

        $selectedPackageId = null;
        if ($isPackage) {
            $step = 'deduct_package_sessions';
            $pkgIdInt = (int) ($data['package_id'] ?? 0);
            $targetCat = (string) ($classQuery['category'] ?? $classQuery['className'] ?? '');
            $deductRes = bd_deduct_user_package($pdo, $customerId, $pkgIdInt, $count, $targetCat);
            if (!$deductRes['ok']) {
                $pdo->rollBack();
                return [
                    'status'  => 'error',
                    'http'    => 422,
                    'message' => $deductRes['message'],
                ];
            }
            $selectedPackageId = $pkgIdInt;
        }

        $total = $isPackage ? 0 : (int) $schedule['price'] * $count;

        if ($existing) {
            $step = 'update_existing_booking';
            $bookingId = (int) $existing['id'];
            $st = $pdo->prepare(
                "UPDATE sooma_wellness.bookings
                    SET payment_type_choice = :m,
                        user_package_id = :upid,
                        class_type = :ctype,
                        expires_at = {$holdExpr},
                        updated_at = clock_timestamp()
                  WHERE booking_id = :id
              RETURNING COALESCE(booking_code, 'BK-' || LPAD(booking_id::text, 4, '0')) AS booking_code,
                        {$remaining} AS remaining"
            );
            $st->execute([
                ':m'     => $data['payment_method'],
                ':upid'  => $selectedPackageId,
                ':ctype' => $classType,
                ':id'    => $bookingId,
            ]);
            $row = $st->fetch();

            $step = 'clear_old_attendees';
            $pdo->prepare('DELETE FROM sooma_wellness.booking_attendees WHERE booking_id = :id')
                ->execute([':id' => $bookingId]);
        } else {
            $step = 'insert_new_booking';
            $st = $pdo->prepare(
                "INSERT INTO sooma_wellness.bookings (customer_id, schedule_id, payment_type_choice, user_package_id, class_type, booking_status, expires_at)
                 VALUES (:cid, :sid, :m, :upid, :ctype, 'waiting_payment', {$holdExpr})
                 RETURNING booking_id, {$remaining} AS remaining"
            );
            $st->execute([
                ':cid'   => $customerId,
                ':sid'   => $resolvedScheduleId,
                ':m'     => $data['payment_method'],
                ':upid'  => $selectedPackageId,
                ':ctype' => $classType,
            ]);
            $row       = $st->fetch();
            $bookingId = (int) $row['booking_id'];
            $code      = sprintf('BK-%04d', $bookingId);

            $pdo->prepare('UPDATE sooma_wellness.bookings SET booking_code = :code WHERE booking_id = :id')
                ->execute([':code' => $code, ':id' => $bookingId]);
            $row['booking_code'] = $code;
        }

        $step = 'insert_attendees';
        $findUserByEmail = $pdo->prepare('SELECT user_id FROM sooma_wellness.users WHERE LOWER(email) = LOWER(:e) LIMIT 1');
        $insAttendee = $pdo->prepare(
            'INSERT INTO sooma_wellness.booking_attendees (booking_id, user_id, attendee_name, phone, email, medical_notes, not_pregnant)
             VALUES (:bid, :uid, :name, :phone, :email, :med, :np)'
        );

        foreach ($data['attendees'] as $idx => $a) {
            if ($idx === 0 && $userId > 0) {
                $attendeeUserId = $userId;
            } else {
                $findUserByEmail->execute([':e' => $a['email']]);
                $foundUid = $findUserByEmail->fetchColumn();
                $attendeeUserId = $foundUid !== false ? (int) $foundUid : null;
            }

            $insAttendee->bindValue(':bid', $bookingId, PDO::PARAM_INT);
            $insAttendee->bindValue(':uid', $attendeeUserId, $attendeeUserId !== null ? PDO::PARAM_INT : PDO::PARAM_NULL);
            $insAttendee->bindValue(':name', $a['name']);
            $insAttendee->bindValue(':phone', $a['phone']);
            $insAttendee->bindValue(':email', $a['email']);
            $insAttendee->bindValue(':med', $a['medical'] !== '' ? $a['medical'] : null, $a['medical'] !== '' ? PDO::PARAM_STR : PDO::PARAM_NULL);
            $insAttendee->bindValue(':np', $a['not_pregnant'] === '1' ? 'true' : 'false', PDO::PARAM_STR);
            $insAttendee->execute();
        }

        $pdo->commit();

        return [
            'status'  => 'available',
            'booking' => [
                'id'             => $bookingId,
                'code'           => (string) $row['booking_code'],
                'remaining'      => (int) ($row['remaining'] ?? (BD_HOLD_MINUTES * 60)),
                'total'          => $total,
                'payment_method' => $data['payment_method'],
                'class_type'     => $classType,
            ],
        ];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw new RuntimeException("[{$step}] " . $e->getMessage(), 0, $e);
    }
}

function bd_store_booking_session(array $booking, array $classQuery): void
{
    $_SESSION['booking_draft'] = [
        'booking_id' => $booking['code'],
        'db_id'      => (int) $booking['id'],
        'class'      => $classQuery,
    ];
}

function bd_load_booking(PDO $pdo, int $id, int $userId): ?array
{
    $st = $pdo->prepare(
        "SELECT b.*,
                b.booking_id AS id,
                b.booking_status AS status,
                b.payment_type_choice AS payment_method,
                COALESCE(NULLIF(TRIM(COALESCE(to_jsonb(b)->>'class_type', to_jsonb(cs)->>'class_type')), ''), 'Regular') AS class_type,
                c.user_id,
                (SELECT COUNT(*) FROM booking_attendees ba WHERE ba.booking_id = b.booking_id) AS attendee_count,
                (SELECT COUNT(*) * COALESCE(mc.price, 120000)::int
                   FROM booking_attendees ba
                   JOIN class_schedules cs2 ON cs2.schedule_id = b.schedule_id
                   JOIN master_classes mc ON mc.class_id = cs2.class_id
                  WHERE ba.booking_id = b.booking_id) AS total_payment,
                GREATEST(0, CEIL(EXTRACT(EPOCH FROM (b.expires_at - clock_timestamp()))))::int AS remaining
           FROM bookings b
           JOIN customers c ON c.customer_id = b.customer_id
           LEFT JOIN class_schedules cs ON cs.schedule_id = b.schedule_id
          WHERE b.booking_id = :id"
    );
    $st->execute([':id' => $id]);
    $row = $st->fetch();
    if (!$row) {
        return null;
    }
    if ((int) $row['user_id'] !== $userId) {
        return null;
    }

    if ($row['status'] === 'waiting_payment' && $row['expires_at'] !== null && (int) $row['remaining'] === 0) {
        $pdo->beginTransaction();
        try {
            bd_expire_booking_and_refund_package($pdo, $id);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        $row['status'] = 'expired';
    }
    return $row;
}

function bd_ui_status(string $dbStatus): string
{
    return [
        'waiting_payment'      => 'waiting',
        'waiting_verification' => 'verifying',
        'confirmed'            => 'confirmed',
    ][$dbStatus] ?? 'expired';
}