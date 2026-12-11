<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

if (
    !isset($_SESSION['user_id'])
    || strtolower(trim((string) ($_SESSION['role'] ?? ''))) !== 'admin'
) {
    header('Location: ../login-regist/index.php?page=login');
    exit;
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

require_once dirname(__DIR__) . '/login-regist/connection.php';

$serviceInIncludes = dirname(__DIR__) . '/includes/dashboard-service.php';
$serviceInApi      = __DIR__ . '/api/dashboard-service.php';
require_once file_exists($serviceInIncludes) ? $serviceInIncludes : $serviceInApi;

$dashboardData = getDashboardPayload($pdo, $_SESSION['csrf_token']);

$pageTitle  = 'Admin Dashboard';
$bodyClass  = 'admin-dashboard-page';
$headerType = 'admin';
$headerLogo = 'black';
$basePath   = '../assets/';

require_once __DIR__ . '/../includes/header.php';

function dash_e(?string $val): string
{
    return htmlspecialchars((string) $val, ENT_QUOTES, 'UTF-8');
}

function dash_is_private_accepted(array $b): bool
{
    $idStr        = (string) ($b['id'] ?? '');
    $isPrivateReq = !empty($b['is_private_request']) || str_starts_with($idStr, 'req-');
    $reqStatus    = strtolower(trim((string) ($b['private_status'] ?? $b['booking_status'] ?? $b['request_status'] ?? $b['approval_status'] ?? '')));

    if (in_array($reqStatus, ['accepted', 'approved', 'confirmed', 'completed', 'waiting_payment', 'waiting_verification'], true)) {
        return true;
    }
    if (!empty($b['is_accepted']) || !empty($b['private_accepted'])) {
        return true;
    }
    if (!$isPrivateReq && $idStr !== '') {
        return true;
    }
    return strtolower(trim((string) ($b['status'] ?? ''))) === 'confirmed';
}

function dash_render_class_type(array $b): string
{
    $rawType = trim((string) ($b['class_type'] ?? $b['type_class'] ?? $b['type'] ?? 'Regular'));
    if ($rawType === '') {
        $rawType = 'Regular';
    }
    if (strcasecmp($rawType, 'private') === 0) {
        if (dash_is_private_accepted($b)) {
            return '<span class="class-type-text" title="Private class (Accepted)">Private</span>';
        }
        return '<span class="class-type-text class-type-text--pending" title="Private class (Waiting for approval)">'
            . '<span>Private</span>'
            . '<i class="ph-bold ph-clock-countdown class-type-text__icon" aria-hidden="true"></i>'
            . '</span>';
    }
    return dash_e(ucfirst(strtolower($rawType)));
}

function dash_render_date_cell(array $b): string
{
    $html      = (string) ($b['date_table'] ?? '');
    $rawFlag   = $b['is_rescheduled'] ?? false;
    $isResched = ($rawFlag === true || $rawFlag === 't' || $rawFlag === 'true' || $rawFlag === 1 || $rawFlag === '1');

    if ($isResched && strpos($html, 'rescheduled-tag') === false) {
        $origTitle = !empty($b['original_date_label'])
            ? ' title="Initial booking: ' . dash_e((string) $b['original_date_label']) . '"'
            : '';
        $html .= '<br><span class="rescheduled-tag"' . $origTitle . '>&#8635; Rescheduled</span>';
    }

    return $html;
}

$kpi = $dashboardData['kpi'];
$kpiCards = [
    'total_user' => [
        'label' => 'Total User',
        'note'  => 'Up from yesterday',
        'mod'   => 'users',
        'icon'  => 'ph-users',
    ],
    'active_bookings' => [
        'label' => 'Active Bookings',
        'note'  => 'Up from past week',
        'mod'   => 'bookings',
        'icon'  => 'ph-package',
    ],
    'total_revenue' => [
        'label' => 'Total Revenue',
        'note'  => 'Up from yesterday',
        'mod'   => 'revenue',
        'icon'  => 'ph-chart-line-up',
    ],
    'pending_payment' => [
        'label' => 'Pending Payment',
        'note'  => 'From yesterday',
        'mod'   => 'pending',
        'icon'  => 'ph-clock-counter-clockwise',
    ],
];
?>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Montserrat:wght@400;500;600;700&family=Nunito+Sans:wght@600&family=Poppins:wght@400;700&display=swap" rel="stylesheet">
<link rel="stylesheet" href="./assets/css/admin-dashboard.css">

<main class="dashboard-page"
    data-fetch-endpoint="./api/dashboard-data.php"
    data-verify-endpoint="./api/verif-payment.php"
    data-delete-endpoint="./api/delete-booking.php">

    <h1 class="dashboard-title">Dashboard</h1>

    <section class="summary-grid" aria-label="Summary statistics">
        <?php foreach ($kpiCards as $key => $meta):
            $stat = $kpi[$key];
            $dir  = $stat['dir'] === 'down' ? 'down' : 'up';
        ?>
            <article class="stat-card" data-kpi-card="<?= dash_e($key) ?>">
                <h2 class="stat-card__label"><?= dash_e($meta['label']) ?></h2>
                <p class="stat-card__value"><?= dash_e($stat['value']) ?></p>
                <p class="stat-card__trend stat-card__trend--<?= dash_e($dir) ?>">
                    <i class="ph ph-trend-<?= dash_e($dir) ?>" style="font-size: 24px;"></i>
                    <span>
                        <strong><?= dash_e($stat['pct']) ?></strong>
                        <span class="stat-card__note"><?= dash_e($meta['note']) ?></span>
                    </span>
                </p>
                <div class="stat-card__icon stat-card__icon--<?= dash_e($meta['mod']) ?>">
                    <i class="ph-fill <?= dash_e($meta['icon']) ?>" style="font-size: 26px;"></i>
                </div>
            </article>
        <?php endforeach; ?>
    </section>

    <section class="sales-card" aria-labelledby="sales-title">
        <header class="sales-card__header">
            <h2 class="sales-card__title" id="sales-title">Sales Details</h2>

            <label class="visually-hidden" for="salesMonth">Select month</label>
            <select class="month-select" id="salesMonth">
                <?php foreach (array_keys($dashboardData['chart']['months']) as $mName): ?>
                    <option value="<?= dash_e($mName) ?>" <?= $mName === $dashboardData['chart']['default'] ? 'selected' : '' ?>>
                        <?= dash_e($mName) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </header>

        <div class="sales-card__chart">
            <canvas id="salesChart" role="img" aria-label="Daily sales for the selected month"></canvas>
            <p class="sales-card__fallback" id="chartFallback" hidden>The chart could not be loaded. Please check your internet connection.</p>
        </div>
    </section>

    <h2 class="section-title" style="margin-top: 20px;">Filter &amp; Search Bar</h2>

    <div class="filter-bar" role="search">
        <label class="filter-control filter-control--search">
            <i class="ph ph-magnifying-glass filter-control__icon" aria-hidden="true"></i>
            <input type="search" id="filterSearch" placeholder="Search name, id ..." autocomplete="off"
                aria-label="Search by booking ID or customer name">
        </label>

        <div class="filter-control filter-control--date">
            <i class="ph ph-calendar-blank filter-control__icon" aria-hidden="true"></i>
            <span class="filter-control__text" id="filterDateText">Date</span>
            <button type="button" class="filter-control__clear" id="filterDateClear" aria-label="Clear date filter" hidden>&times;</button>
            <input type="date" id="filterDate" aria-label="Filter by date">
        </div>

        <label class="filter-control filter-control--status">
            <i class="ph ph-tag filter-control__icon" aria-hidden="true"></i>
            <select id="filterStatus" aria-label="Filter by payment status">
                <option value="">All Status</option>
                <option value="check">Check</option>
                <option value="pending">Pending</option>
                <option value="confirmed">Confirmed</option>
                <option value="rejected">Rejected</option>
            </select>
            <i class="ph ph-caret-down filter-control__chevron" aria-hidden="true"></i>
        </label>
    </div>

    <section class="table-card" aria-label="Bookings">
        <div class="table-card__scroll">
            <table class="bookings-table">
                <colgroup>
                    <col style="width:10.5%">
                    <col style="width:13.5%">
                    <col style="width:14.5%">
                    <col style="width:11.5%">
                    <col style="width:12.5%">
                    <col style="width:14.5%">
                    <col style="width:15.0%">
                    <col style="width:8.0%">
                </colgroup>
                <thead>
                    <tr>
                        <th scope="col">Booking ID</th>
                        <th scope="col">Name</th>
                        <th scope="col">Class &amp; Level</th>
                        <th scope="col">Type Class</th>
                        <th scope="col">Date</th>
                        <th scope="col">Medical Note</th>
                        <th scope="col">Payment Receipt</th>
                        <th scope="col">Action</th>
                    </tr>
                </thead>
                <tbody id="bookingsBody">
                    <?php
                    $bookingsList = (array) $dashboardData['bookings'];
                    foreach ($bookingsList as $b):
                        $statusKey   = $b['status'];
                        $statusLabel = $dashboardData['statusLabels'][$statusKey] ?? ucfirst($statusKey);
                    ?>
                        <tr data-id="<?= dash_e($b['id']) ?>"
                            data-name="<?= dash_e(strtolower($b['name'])) ?>"
                            data-date="<?= dash_e($b['date_iso']) ?>"
                            data-status="<?= dash_e($statusKey) ?>">
                            <td><?= dash_e($b['display_id'] ?? $b['id']) ?></td>
                            <td><?= dash_e($b['name']) ?></td>
                            <td><?= dash_e($b['class_name']) ?><br><?= dash_e($b['level']) ?></td>
                            <td class="js-class-type-cell"><?= dash_render_class_type($b) ?></td>
                            <td><?= dash_render_date_cell($b) ?></td>
                            <td><?= dash_e($b['medical']) ?></td>
                            <td>
                                <button type="button"
                                    class="status-badge status-badge--<?= dash_e($statusKey) ?> js-open-receipt"
                                    data-id="<?= dash_e($b['id']) ?>"
                                    aria-haspopup="dialog">
                                    <?= dash_e($statusLabel) ?>
                                </button>
                            </td>
                            <td>
                                <div class="row-actions">
                                    <button type="button" class="icon-btn js-view-detail" data-id="<?= dash_e($b['id']) ?>" aria-haspopup="dialog" title="View detail">
                                        <i class="ph-fill ph-eye" style="font-size: 24px;"></i>
                                    </button>
                                    <button type="button" class="icon-btn js-delete" data-id="<?= dash_e($b['id']) ?>" title="Delete">
                                        <i class="ph-fill ph-trash" style="font-size: 23px;"></i>
                                    </button>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>

                    <tr class="bookings-empty" id="bookingsEmpty" <?= !empty($bookingsList) ? 'hidden' : '' ?>>
                        <td colspan="8">No bookings found.</td>
                    </tr>
                </tbody>
            </table>
        </div>

        <nav class="table-pagination" id="pagination" aria-label="Bookings pagination">
            <button type="button" class="page-arrow" id="pagePrev" aria-label="Previous page">
                <i class="ph-bold ph-caret-left" style="font-size: 20px;" aria-hidden="true"></i>
            </button>
            <span class="page-numbers" id="pageNumbers"></span>
            <button type="button" class="page-arrow" id="pageNext" aria-label="Next page">
                <i class="ph-bold ph-caret-right" style="font-size: 20px;" aria-hidden="true"></i>
            </button>
        </nav>
    </section>
</main>

<div class="dash-modal-overlay" id="receiptModal" aria-hidden="true">
    <div class="dash-modal" role="dialog" aria-modal="true" aria-labelledby="receiptModalTitle" tabindex="-1">
        <header class="dash-modal__header">
            <div>
                <p class="dash-modal__eyebrow">Verify Payment Receipt</p>
                <h2 class="dash-modal__title" id="receiptModalTitle" data-field="display_id"></h2>
            </div>
            <button type="button" class="dash-modal__close" aria-label="Close" data-close>&times;</button>
        </header>

        <div class="dash-modal__body">
            <dl class="info-grid info-grid--compact">
                <div>
                    <dt>Booking ID</dt>
                    <dd data-field="display_id"></dd>
                </div>
                <div>
                    <dt>Customer</dt>
                    <dd data-field="name"></dd>
                </div>
                <div>
                    <dt>Schedule</dt>
                    <dd data-field="schedule"></dd>
                </div>
                <div>
                    <dt>Coach</dt>
                    <dd data-field="coach"></dd>
                </div>
                <div>
                    <dt>Total Payment</dt>
                    <dd class="info-grid__amount" data-field="amount"></dd>
                </div>
            </dl>

            <figure class="receipt-figure">
                <img id="receiptImage" src="" alt="Payment receipt" hidden>
                <p class="receipt-figure__empty" id="receiptEmpty" hidden>No payment receipt has been uploaded yet.</p>
            </figure>

            <div class="receipt-feedback" id="receiptFeedback">
                <label for="rejectionCategory" class="receipt-feedback__label">
                    Rejection Category <span class="receipt-feedback__hint">(Required if rejected)</span>
                </label>
                <select id="rejectionCategory" name="rejection_category" class="receipt-feedback__input">
                    <option value="">-- Select Rejection Category --</option>
                    <option value="wrong_receipt">Invalid / Wrong Receipt</option>
                    <option value="insufficient_funds">Insufficient Amount</option>
                    <option value="schedule_conflict">Schedule Conflict</option>
                </select>

                <label for="rejectionReason" class="receipt-feedback__label" style="margin-top: 10px;">
                    Admin Note / Rejection Reason <span class="receipt-feedback__hint">(Optional detail)</span>
                </label>
                <textarea
                    id="rejectionReason"
                    class="receipt-feedback__input"
                    rows="3"
                    placeholder="e.g., Transfer amount does not match, blurry receipt, or wrong destination account..."></textarea>
                <p class="receipt-feedback__error" id="rejectionError" hidden>Please select a rejection category before rejecting this payment.</p>
            </div>
        </div>

        <footer class="dash-modal__footer">
            <p class="dash-modal__note" id="receiptNote" hidden></p>
            <button type="button" class="btn-secondary" id="btnCloseReceipt" data-close hidden>Close</button>
            <button type="button" class="btn-reject" id="btnReject">Reject</button>
            <button type="button" class="btn-checked" id="btnApprove">Approve</button>
        </footer>
    </div>
</div>

<div class="dash-modal-overlay" id="detailModal" aria-hidden="true">
    <div class="dash-modal" role="dialog" aria-modal="true" aria-labelledby="detailModalTitle" tabindex="-1">
        <header class="dash-modal__header">
            <div>
                <p class="dash-modal__eyebrow">Booking Detail</p>
                <h2 class="dash-modal__title" id="detailModalTitle" data-field="display_id"></h2>
            </div>
            <button type="button" class="dash-modal__close" aria-label="Close" data-close>&times;</button>
        </header>

        <div class="dash-modal__body">
            <dl class="info-grid">
                <div>
                    <dt>Booking ID</dt>
                    <dd data-field="display_id"></dd>
                </div>
                <div>
                    <dt>Customer Name</dt>
                    <dd data-field="name"></dd>
                </div>
                <div>
                    <dt>Class &amp; Level</dt>
                    <dd data-field="class_level"></dd>
                </div>
                <div>
                    <dt>Type Class</dt>
                    <dd id="detailClassType"></dd>
                </div>
                <div>
                    <dt>Schedule</dt>
                    <dd data-field="schedule"></dd>
                </div>
                <div>
                    <dt>Medical Note</dt>
                    <dd data-field="medical"></dd>
                </div>
                <div>
                    <dt>Coach</dt>
                    <dd data-field="coach"></dd>
                </div>
                <div>
                    <dt>Payment Status</dt>
                    <dd><span class="status-badge status-badge--static" id="detailStatus"></span></dd>
                </div>
            </dl>
        </div>

        <footer class="dash-modal__footer">
            <button type="button" class="btn-secondary" data-close>Close</button>
        </footer>
    </div>
</div>

<p class="dash-toast" id="dashToast" role="status" aria-live="polite" hidden></p>

<script type="application/json" id="dashboard-data">
    <?= json_encode($dashboardData, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>
</script>
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.7/dist/chart.umd.min.js"></script>
<script src="./assets/js/dashboard.js"></script>
<?php require_once __DIR__ . '/../includes/footer.php'; ?>