<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . '/../login-regist/connection.php';

if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(16));
}

$userId = $_SESSION['user_id']
    ?? $_SESSION['id']
    ?? ($_SESSION['user']['user_id'] ?? ($_SESSION['user']['id'] ?? null));

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'reschedule') {
    $csrfToken = (string) ($_POST['csrf'] ?? '');
    $bookingId = (int) ($_POST['id'] ?? 0);

    if (
        $userId &&
        $bookingId > 0 &&
        hash_equals((string) $_SESSION['csrf'], $csrfToken) &&
        isset($pdo) &&
        $pdo instanceof PDO
    ) {
        try {
            $pdo->exec("set search_path to sooma_wellness, public");

            $tzWib = new DateTimeZone('Asia/Jakarta');
            $tomorrowWibStr = (new DateTimeImmutable('tomorrow', $tzWib))->format('Y-m-d');

            $stmt = $pdo->prepare("
                select
                    b.booking_id,
                    coalesce(b.reschedule_schedule_id, b.schedule_id) as current_schedule_id,
                    mc.class_name,
                    coalesce(cs_resched.level, cs.level) as level,
                    coalesce(cs_resched.class_type, cs.class_type) as class_type,
                    coalesce(u_coach_resched.name, u_coach.name) as coach_name,
                    coalesce(cs_resched.schedule_date, cs.schedule_date) as active_date,
                    coalesce(cs_resched.start_time, cs.start_time) as active_start_time,
                    coalesce(cs_resched.end_time, cs.end_time) as active_end_time,
                    greatest(count(ba.attendee_id), 1) as attendee_count
                from bookings b
                join customers c on b.customer_id = c.customer_id
                join class_schedules cs on b.schedule_id = cs.schedule_id
                join master_classes mc on cs.class_id = mc.class_id
                join instructors i on cs.instructor_id = i.instructor_id
                join users u_coach on i.user_id = u_coach.user_id
                left join class_schedules cs_resched on b.reschedule_schedule_id = cs_resched.schedule_id
                left join instructors i_resched on cs_resched.instructor_id = i_resched.instructor_id
                left join users u_coach_resched on i_resched.user_id = u_coach_resched.user_id
                left join booking_attendees ba on b.booking_id = ba.booking_id
                where b.booking_id = :booking_id
                  and c.user_id = :user_id
                  and b.booking_status = 'confirmed'
                  and coalesce(b.is_rescheduled, false) = false
                  and lower(coalesce(cs_resched.class_type, cs.class_type, '')) <> 'private'
                  and coalesce(cs_resched.schedule_date, cs.schedule_date) >= :tomorrow_wib
                group by
                    b.booking_id,
                    b.reschedule_schedule_id,
                    b.schedule_id,
                    mc.class_name,
                    cs_resched.level,
                    cs.level,
                    cs_resched.class_type,
                    cs.class_type,
                    u_coach_resched.name,
                    u_coach.name,
                    cs_resched.schedule_date,
                    cs.schedule_date,
                    cs_resched.start_time,
                    cs.start_time,
                    cs_resched.end_time,
                    cs.end_time
                limit 1
            ");
            $stmt->execute([
                ':booking_id'   => $bookingId,
                ':user_id'      => (int) $userId,
                ':tomorrow_wib' => $tomorrowWibStr,
            ]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($row) {
                $classTitle = trim((string) $row['class_name'] . (!empty($row['level']) ? ' ' . $row['level'] : ''));
                $dateStr = !empty($row['active_date']) ? date('d M Y', strtotime((string) $row['active_date'])) : '-';
                $startStr = !empty($row['active_start_time']) ? date('H.i', strtotime((string) $row['active_start_time'])) : '';
                $endStr = !empty($row['active_end_time']) ? date('H.i', strtotime((string) $row['active_end_time'])) : '';

                $_SESSION['reschedule_context'] = [
                    'booking_id'          => (int) $row['booking_id'],
                    'booking_code'        => '#BK-' . str_pad((string) $row['booking_id'], 4, '0', STR_PAD_LEFT),
                    'current_schedule_id' => (int) $row['current_schedule_id'],
                    'class_title'         => $classTitle,
                    'class_type'          => (string) ($row['class_type'] ?? 'Regular'),
                    'coach_name'          => (string) ($row['coach_name'] ?? '-'),
                    'date_label'          => $dateStr,
                    'time_label'          => trim($startStr . ($endStr ? ' - ' . $endStr : '') . ' WIB'),
                    'attendee_count'      => (int) $row['attendee_count'],
                ];

                header('Location: timetable.php?mode=reschedule', true, 303);
                exit;
            }
        } catch (Throwable $e) {
            error_log('Timetable reschedule init error: ' . $e->getMessage());
        }
    }

    header('Location: profile-schedule.php', true, 303);
    exit;
}

if (($_GET['mode'] ?? '') !== 'reschedule') {
    unset($_SESSION['reschedule_context']);
}

$rescheduleCtx = $_SESSION['reschedule_context'] ?? null;
if (is_array($rescheduleCtx) && strcasecmp((string) ($rescheduleCtx['class_type'] ?? ''), 'private') === 0) {
    unset($_SESSION['reschedule_context']);
    $rescheduleCtx = null;
}
$isRescheduleMode = is_array($rescheduleCtx) && !empty($rescheduleCtx['booking_id']);

$pageTitle = $isRescheduleMode ? 'Reschedule Class — Timetable' : 'Timetable';
$bodyClass = 'timetable-page';
$headerType = 'customer';
$headerLogo = 'black';
$basePath = '../assets/';
require_once __DIR__ . '/../includes/header.php';
?>
<link rel="stylesheet" href="../assets/css/timetable.css?v=5">

<main class="timetable-main">
  <section class="timetable-heading">
    <h1><?= $isRescheduleMode ? 'Reschedule Schedule' : 'Timetable' ?></h1>
    <p><?= $isRescheduleMode ? 'Choose a new available class session for your confirmed booking' : 'Class schedules and booking page' ?></p>
  </section>

  <?php if ($isRescheduleMode): ?>
    <section class="reschedule-banner" aria-label="Active reschedule session">
      <div class="reschedule-banner__info">
        <span class="reschedule-banner__eyebrow">&#8635; Reschedule Mode &bull; <?= htmlspecialchars($rescheduleCtx['booking_code'], ENT_QUOTES, 'UTF-8') ?></span>
        <strong class="reschedule-banner__title">
          <?= htmlspecialchars($rescheduleCtx['class_title'], ENT_QUOTES, 'UTF-8') ?> with <?= htmlspecialchars($rescheduleCtx['coach_name'], ENT_QUOTES, 'UTF-8') ?>
        </strong>
        <p class="reschedule-banner__meta">
          Current schedule: <?= htmlspecialchars($rescheduleCtx['date_label'] . ', ' . $rescheduleCtx['time_label'], ENT_QUOTES, 'UTF-8') ?>
          &bull; No additional payment or admin re-verification required.
        </p>
      </div>
      <a href="profile-schedule.php" class="reschedule-banner__cancel">Cancel Reschedule</a>
    </section>
  <?php endif; ?>

  <section class="timetable-calendar" aria-label="Calendar month">
    <div class="calendar-month-row">
      <h2 class="calendar-month-title">
        <img src="../assets/images/calendar.svg" alt="" class="calendar-icon">
        <span id="monthLabel"></span>
      </h2>
      <?php if (!$isRescheduleMode): ?>
        <a href="request-private.php"
           class="private-request-btn js-require-login"
           data-login-redirect="customer/request-private.php"
           style="text-decoration: none; display: inline-flex; align-items: center;">
          ✚ Request Private
        </a>
      <?php endif; ?>
    </div>
  </section>

  <div class="date-strip" role="group" aria-label="Choose a date">
    <button class="date-nav-btn" id="previousWeek" type="button" aria-label="Previous week"><span class="chevron chevron-left"></span></button>
    <div class="date-list" id="dateList"></div>
    <button class="date-nav-btn" id="nextWeek" type="button" aria-label="Next week"><span class="chevron chevron-right"></span></button>
  </div>

  <section class="timetable-filters" aria-label="Filter classes">
    <select id="classFilter" aria-label="Class">
      <option value="">Class</option>
      <option>Pilates</option>
      <option>Yoga</option>
    </select>
    <select id="levelFilter" aria-label="Level">
      <option value="">Level</option>
      <option>Beginner</option>
      <option>Intermediate</option>
      <option>Advanced</option>
    </select>
    <select id="instructorFilter" aria-label="Instructor">
      <option value="">Instructor</option>
      <option>Alifa</option>
      <option>Bintari</option>
      <option>Bunga</option>
      <option>Grace</option>
      <option>Ulung</option>
    </select>
  </section>
  <div class="timetable-divider"></div>
  <section id="scheduleList" class="schedule-list" aria-live="polite"></section>
</main>

<?php if ($isRescheduleMode): ?>
  <div class="reschedule-modal-overlay" id="rescheduleConfirmModal" hidden aria-hidden="true">
    <div class="reschedule-modal" role="dialog" aria-modal="true" aria-labelledby="rescheduleModalTitle">
      <h3 class="reschedule-modal__title" id="rescheduleModalTitle">Confirm Class Reschedule</h3>
      <p class="reschedule-modal__subtitle">
        Your Booking ID (<strong><?= htmlspecialchars($rescheduleCtx['booking_code'], ENT_QUOTES, 'UTF-8') ?></strong>) and confirmed payment will be carried over automatically.
      </p>

      <div class="reschedule-compare">
        <div class="reschedule-compare__box">
          <span class="reschedule-compare__label">Previous Schedule</span>
          <strong><?= htmlspecialchars($rescheduleCtx['class_title'], ENT_QUOTES, 'UTF-8') ?></strong>
          <span>Coach <?= htmlspecialchars($rescheduleCtx['coach_name'], ENT_QUOTES, 'UTF-8') ?></span>
          <span><?= htmlspecialchars($rescheduleCtx['date_label'] . ' • ' . $rescheduleCtx['time_label'], ENT_QUOTES, 'UTF-8') ?></span>
        </div>
        <div class="reschedule-compare__box reschedule-compare__box--new">
          <span class="reschedule-compare__label">New Schedule</span>
          <strong id="reschedNewClass">-</strong>
          <span id="reschedNewCoach">-</span>
          <span id="reschedNewDateTime">-</span>
        </div>
      </div>

      <div class="reschedule-modal__actions">
        <button type="button" class="reschedule-modal__btn reschedule-modal__btn--ghost" id="btnCancelReschedModal">Cancel</button>
        <button type="button" class="reschedule-modal__btn reschedule-modal__btn--primary" id="btnConfirmReschedModal">Confirm Reschedule</button>
      </div>
    </div>
  </div>
<?php endif; ?>

<?php require_once __DIR__ . '/../includes/login-required-modal.php'; ?>
<script>
  window.TIMETABLE_MODE = <?= json_encode([
      'isLoggedIn'        => !empty($userId),
      'isReschedule'      => $isRescheduleMode,
      'bookingId'         => $isRescheduleMode ? (int) $rescheduleCtx['booking_id'] : null,
      'bookingCode'       => $isRescheduleMode ? $rescheduleCtx['booking_code'] : null,
      'currentScheduleId' => $isRescheduleMode ? (int) $rescheduleCtx['current_schedule_id'] : null,
      'attendeeCount'     => $isRescheduleMode ? (int) $rescheduleCtx['attendee_count'] : 1,
      'csrf'              => $_SESSION['csrf'],
      'endpoint'          => '../assets/api/reschedule.php',
  ], JSON_UNESCAPED_SLASHES) ?>;
</script>
<script src="../assets/js/timetable.js?v=6"></script>
<?php require_once __DIR__ . '/../includes/footer.php'; ?>