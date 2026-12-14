<?php

declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

$sessionUser = $_SESSION['user'] ?? [];
$userId = (int) (
    $sessionUser['user_id']
    ?? $sessionUser['id']
    ?? $_SESSION['user_id']
    ?? $_SESSION['id']
    ?? 0
);

if ($userId <= 0) {
    echo json_encode(['ok' => true, 'notifications' => []]);
    exit;
}

$connPath = __DIR__ . '/../../login-regist/connection.php';
if (!file_exists($connPath)) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'notifications' => []]);
    exit;
}

require_once $connPath;

if (!isset($pdo) || !$pdo instanceof PDO) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'notifications' => []]);
    exit;
}

$scriptName = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? ''));
$rootUrl = preg_replace('#/assets/api/customer-notifications\.php$#', '', $scriptName);
$rootUrl = rtrim((string) $rootUrl, '/');

$paymentPageUrl = file_exists(__DIR__ . '/../../booking/payment.php')
    ? $rootUrl . '/booking/payment.php'
    : (file_exists(__DIR__ . '/../../customer/payment.php')
        ? $rootUrl . '/customer/payment.php'
        : $rootUrl . '/payment.php');

$classesPageUrl = file_exists(__DIR__ . '/../../customer/timetable.php')
    ? $rootUrl . '/customer/timetable.php'
    : (file_exists(__DIR__ . '/../../customer/class.php')
        ? $rootUrl . '/customer/class.php'
        : $rootUrl . '/timetable.php');

$hasReqFormPage = file_exists(__DIR__ . '/../../customer/request-private.php');
$reqFormPageUrl = $hasReqFormPage
    ? $rootUrl . '/customer/request-private.php'
    : $rootUrl . '/customer/profile-private-request.php';

$txPageUrl    = $rootUrl . '/customer/profile-transaction.php';
$reqPageUrl   = $rootUrl . '/customer/profile-private-request.php';
$schedPageUrl = $rootUrl . '/customer/profile-schedule.php';

function swNotifDetectRejectKey(string $reasonRaw, string $noteRaw): string
{
    $haystack = strtolower(trim($reasonRaw . ' ' . $noteRaw));
    if ($haystack === '') {
        return 'wrong_receipt';
    }
    if (
        str_contains($haystack, 'insufficient_funds')
        || str_contains($haystack, 'insufficient')
        || str_contains($haystack, 'dana kurang')
        || str_contains($haystack, 'kurang')
    ) {
        return 'insufficient_funds';
    }
    if (
        str_contains($haystack, 'schedule_conflict')
        || str_contains($haystack, 'jadwal bentrok')
        || str_contains($haystack, 'bentrok')
        || str_contains($haystack, 'conflict')
    ) {
        return 'schedule_conflict';
    }
    return 'wrong_receipt';
}

try {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $pdo->exec('set search_path to sooma_wellness, public');

    $expireStmt = $pdo->prepare("
        update sooma_wellness.bookings b
           set booking_status = 'expired',
               updated_at = clock_timestamp()
          from sooma_wellness.customers c
         where b.customer_id = c.customer_id
           and c.user_id = :user_id
           and lower(trim(b.booking_status)) = 'waiting_payment'
           and coalesce(b.expires_at, coalesce(b.booked_at, clock_timestamp()) + interval '30 minutes') <= clock_timestamp()
    ");
    $expireStmt->execute([':user_id' => $userId]);

    $notifications = [];
    $handledUnpaidBookingIds = [];

    $reqStmt = $pdo->prepare("
        select rc.request_id,
               lower(trim(coalesce(rc.status, 'pending'))) as status,
               coalesce(nullif(trim(to_jsonb(rc)->>'admin_note'), ''), '') as admin_note,
               mc.class_name,
               exists (
                   select 1
                     from sooma_wellness.request_classes rc_new
                    where rc_new.customer_id = rc.customer_id
                      and rc_new.request_id > rc.request_id
                      and lower(trim(coalesce(rc_new.status, 'pending'))) not in ('rejected', 'cancelled')
               ) as has_newer_request,
               b_link.booking_id as linked_booking_id,
               lower(trim(coalesce(b_link.booking_status, ''))) as linked_booking_status,
               coalesce(b_link.remaining_seconds, 0) as linked_remaining_seconds
          from sooma_wellness.request_classes rc
          join sooma_wellness.customers c on c.customer_id = rc.customer_id
          join sooma_wellness.master_classes mc on mc.class_id = rc.class_id
          left join lateral (
              select b.booking_id,
                     b.booking_status,
                     greatest(
                         0,
                         ceil(extract(epoch from (coalesce(b.expires_at, coalesce(b.booked_at, clock_timestamp()) + interval '30 minutes') - clock_timestamp())))
                     )::int as remaining_seconds
                from sooma_wellness.bookings b
                join sooma_wellness.class_schedules cs
                  on cs.schedule_id = coalesce(b.reschedule_schedule_id, b.schedule_id)
               where b.customer_id = rc.customer_id
                 and (
                     to_jsonb(rc)->>'booking_id' = b.booking_id::text
                     or to_jsonb(rc)->>'schedule_id' = cs.schedule_id::text
                     or to_jsonb(b)->>'private_request_id' = rc.request_id::text
                     or to_jsonb(b)->>'request_id' = rc.request_id::text
                     or (
                         cs.class_id = rc.class_id
                         and cs.schedule_date = rc.preferred_date
                         and cs.start_time = rc.preferred_time
                     )
                 )
               order by b.booking_id desc
               limit 1
          ) b_link on true
         where c.user_id = :user_id
           and lower(trim(coalesce(rc.status, 'pending'))) in ('approved', 'accepted', 'confirmed', 'rejected')
           and rc.preferred_date >= (current_date - interval '14 days')
         order by rc.request_id desc
         limit 5
    ");
    $reqStmt->execute([':user_id' => $userId]);

    foreach ($reqStmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $reqId       = (int) $r['request_id'];
        $reqCode     = '#REQ-' . str_pad((string) $reqId, 4, '0', STR_PAD_LEFT);
        $rawStatus   = (string) $r['status'];
        $className   = (string) $r['class_name'];
        $adminNote   = trim((string) ($r['admin_note'] ?? ''));
        $linkedBid   = (int) ($r['linked_booking_id'] ?? 0);
        $linkedSt    = (string) ($r['linked_booking_status'] ?? '');
        $remSec      = (int) ($r['linked_remaining_seconds'] ?? 0);
        $hasNewerReq = filter_var($r['has_newer_request'] ?? false, FILTER_VALIDATE_BOOLEAN);

        if (in_array($rawStatus, ['approved', 'accepted', 'confirmed'], true)) {
            if ($linkedBid > 0 && $linkedSt === 'waiting_payment' && $remSec > 0) {
                $handledUnpaidBookingIds[$linkedBid] = true;
                $notifications[] = [
                    'id'                => 'req_approved_pay_' . $reqId . '_' . $linkedBid,
                    'type'              => 'approved',
                    'persistent'        => true,
                    'booking_id'        => $linkedBid,
                    'title'             => 'Private Request Approved',
                    'message'           => "Your Private {$className} ({$reqCode}) is approved. Pay within {TIMER} to keep your slot.",
                    'remaining_seconds' => $remSec,
                    'cta_label'         => 'Pay Now',
                    'cta_url'           => $paymentPageUrl . '?id=' . $linkedBid . '&type=private',
                ];
            } elseif ($linkedSt !== 'expired') {
                $notifications[] = [
                    'id'                => 'req_approved_' . $reqId,
                    'type'              => 'approved',
                    'persistent'        => false, 
                    'booking_id'        => $linkedBid,
                    'title'             => 'Private Request Approved',
                    'message'           => "Your Private {$className} request ({$reqCode}) has been approved by admin.",
                    'remaining_seconds' => null,
                    'cta_label'         => 'View',
                    'cta_url'           => $reqPageUrl . '?tab=history',
                ];
            }
        } elseif ($rawStatus === 'rejected' && !$hasNewerReq) {
            $reasonSuffix = $adminNote !== '' ? " Note: {$adminNote}" : ' Please renew your schedule.';
            $renewUrl     = $hasReqFormPage
                ? $reqFormPageUrl . '?renew_id=' . $reqId
                : $reqPageUrl . '?tab=history';

            $notifications[] = [
                'id'                => 'req_rejected_' . $reqId,
                'type'              => 'rejected',
                'persistent'        => true, 
                'booking_id'        => 0,
                'title'             => 'Private Request Declined',
                'message'           => "Your Private {$className} ({$reqCode}) was declined.{$reasonSuffix}",
                'remaining_seconds' => null,
                'cta_label'         => 'Renew Schedule',
                'cta_url'           => $renewUrl,
            ];
        }
    }

    $bkgStmt = $pdo->prepare("
        select b.booking_id,
               lower(trim(coalesce(b.booking_status, ''))) as booking_status,
               coalesce(nullif(trim(b.booking_code), ''), 'BKG-' || b.booking_id) as code,
               coalesce(b.expires_at, coalesce(b.booked_at, clock_timestamp()) + interval '30 minutes') as effective_expires_at,
               greatest(
                   0,
                   ceil(extract(epoch from (coalesce(b.expires_at, coalesce(b.booked_at, clock_timestamp()) + interval '30 minutes') - clock_timestamp())))
               )::int as remaining_seconds,
               (
                   lower(coalesce(nullif(to_jsonb(b)->>'class_type', ''), cs.class_type, '')) like '%private%'
                   or lower(coalesce(mc.class_name, '')) like '%private%'
                   or upper(ltrim(coalesce(b.booking_code, ''), '#')) like 'REQ%'
                   or coalesce(nullif(to_jsonb(b)->>'private_request_id', ''), nullif(to_jsonb(b)->>'request_id', ''), '') <> ''
               ) as is_private,
               mc.class_name,
               coalesce(
                   nullif(trim(p.payment_proof), ''),
                   nullif(trim(to_jsonb(p)->>'receipt_url'), ''),
                   nullif(trim(to_jsonb(p)->>'proof_url'), ''),
                   nullif(trim(to_jsonb(p)->>'receipt_image'), ''),
                   nullif(trim(to_jsonb(b)->>'payment_proof'), ''),
                   ''
               ) as payment_proof,
               lower(trim(coalesce(p.verification_status, ''))) as verification_status,
               coalesce(nullif(trim(to_jsonb(p)->>'rejection_reason'), ''), '') as rejection_reason,
               coalesce(
                   nullif(trim(to_jsonb(p)->>'admin_note'), ''),
                   nullif(trim(to_jsonb(p)->>'rejection_reason'), ''),
                   ''
               ) as admin_note,
               coalesce(p.payment_id, 0) as payment_id,
               exists (
                   select 1
                     from sooma_wellness.bookings b2
                    where b2.customer_id = b.customer_id
                      and b2.booking_id > b.booking_id
                      and lower(trim(coalesce(b2.booking_status, ''))) not in ('rejected', 'payment_rejected', 'expired', 'cancelled')
               ) as has_newer_booking,
               exists (
                   select 1
                     from sooma_wellness.request_classes rc2
                    where rc2.customer_id = b.customer_id
                      and coalesce(rc2.request_id, 0) > coalesce(nullif(to_jsonb(b)->>'private_request_id', '')::int, nullif(to_jsonb(b)->>'request_id', '')::int, 0)
                      and rc2.preferred_date >= current_date
                      and lower(trim(coalesce(rc2.status, 'pending'))) not in ('rejected', 'cancelled')
               ) as has_newer_private_req
          from sooma_wellness.bookings b
          join sooma_wellness.customers c on c.customer_id = b.customer_id
          join sooma_wellness.class_schedules cs on cs.schedule_id = coalesce(b.reschedule_schedule_id, b.schedule_id)
          join sooma_wellness.master_classes mc on mc.class_id = cs.class_id
          left join lateral (
              select pay_inner.*
                from sooma_wellness.payments pay_inner
               where pay_inner.payment_id = b.payment_id
                  or (b.payment_id is null and to_jsonb(pay_inner)->>'booking_id' = b.booking_id::text)
               order by pay_inner.payment_id desc
               limit 1
          ) p on true
         where c.user_id = :user_id
           and coalesce(b.booked_at, clock_timestamp()) >= (clock_timestamp() - interval '14 days')
         order by b.booking_id desc
         limit 15
    ");
    $bkgStmt->execute([':user_id' => $userId]);

    foreach ($bkgStmt->fetchAll(PDO::FETCH_ASSOC) as $b) {
        $bid           = (int) $b['booking_id'];
        $bStatus       = (string) $b['booking_status'];
        $vStatus       = (string) $b['verification_status'];
        $code          = '#' . ltrim((string) $b['code'], '#');
        $remSec        = (int) $b['remaining_seconds'];
        $isPrivate     = filter_var($b['is_private'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $className     = (string) $b['class_name'];
        $scope         = $isPrivate ? "Private {$className}" : $className;
        $hasProof      = trim((string) ($b['payment_proof'] ?? '')) !== '';
        $paymentId     = (int) ($b['payment_id'] ?? 0);
        $rejectReason  = trim((string) ($b['rejection_reason'] ?? ''));
        $adminNote     = trim((string) ($b['admin_note'] ?? ''));
        $hasNewerBkg   = filter_var($b['has_newer_booking'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $hasNewerPrv   = filter_var($b['has_newer_private_req'] ?? false, FILTER_VALIDATE_BOOLEAN);

        $payUrl = $paymentPageUrl . '?id=' . $bid . ($isPrivate ? '&type=private' : '');

        if ($vStatus === 'rejected' || $bStatus === 'rejected' || $bStatus === 'payment_rejected') {
            $rejectKey = swNotifDetectRejectKey($rejectReason, $adminNote);

            if ($rejectKey === 'schedule_conflict' && ($hasNewerBkg || ($isPrivate && $hasNewerPrv))) {
                continue;
            }

            if ($rejectKey === 'insufficient_funds') {
                $title     = $isPrivate ? 'Private Payment Incomplete' : 'Insufficient Transfer Amount';
                $actionMsg = "Insufficient payment for {$scope} ({$code}). Please transfer the remaining fee.";
                $ctaLabel  = 'Transfer Remaining Fee';
                $ctaUrl    = $payUrl;
            } elseif ($rejectKey === 'schedule_conflict') {
                $title     = $isPrivate ? 'Private Schedule Conflict' : 'Schedule Conflict';
                $actionMsg = $isPrivate
                    ? "Selected schedule for {$scope} ({$code}) is unavailable. Please request a new schedule."
                    : "Selected schedule for {$scope} ({$code}) is unavailable. Please choose another schedule.";
                $ctaLabel  = $isPrivate ? 'Request New Schedule' : 'Choose Another Schedule';
                $ctaUrl    = $isPrivate ? $reqFormPageUrl : $classesPageUrl;
            } else {
                $title     = $isPrivate ? 'Private Payment Rejected' : 'Payment Receipt Rejected';
                $noteTxt   = $adminNote !== '' ? " Note: {$adminNote}" : ' Please upload a valid payment receipt.';
                $actionMsg = "Receipt for {$scope} ({$code}) was rejected.{$noteTxt}";
                $ctaLabel  = 'Upload New Receipt';
                $ctaUrl    = $payUrl;
            }

            $notifications[] = [
                'id'                => 'pay_rejected_' . $bid . '_' . $paymentId . '_' . $rejectKey,
                'type'              => 'rejected',
                'persistent'        => true,
                'booking_id'        => $bid,
                'title'             => $title,
                'message'           => $actionMsg,
                'remaining_seconds' => null,
                'cta_label'         => $ctaLabel,
                'cta_url'           => $ctaUrl,
            ];
            continue;
        }

        if ($bStatus === 'expired') {
            $expTs = strtotime((string) ($b['effective_expires_at'] ?? ''));
            if ($expTs !== false && $expTs >= (time() - 7 * 86400)) {
                $notifications[] = [
                    'id'                => 'pay_expired_' . $bid,
                    'type'              => 'expired',
                    'persistent'        => false, 
                    'booking_id'        => $bid,
                    'title'             => $isPrivate ? 'Private Booking Expired' : 'Payment Expired',
                    'message'           => "Payment time for {$scope} ({$code}) has expired and your slot was released.",
                    'remaining_seconds' => null,
                    'cta_label'         => 'View',
                    'cta_url'           => $txPageUrl . '?tab=history',
                ];
            }
            continue;
        }

        $isConfirmed = in_array($bStatus, ['confirmed', 'completed'], true)
            || in_array($vStatus, ['verified', 'approved', 'confirmed', 'paid'], true);

        if ($isConfirmed && ($hasProof || $paymentId > 0)) {
            $title = $isPrivate ? 'Private Payment Approved' : 'Payment Receipt Approved';

            $notifications[] = [
                'id'                => 'pay_approved_' . $bid . '_' . $paymentId,
                'type'              => 'approved',
                'persistent'        => false, 
                'booking_id'        => $bid,
                'title'             => $title,
                'message'           => "Payment receipt verified for {$scope} ({$code}). Your slot is confirmed!",
                'remaining_seconds' => null,
                'cta_label'         => 'View',
                'cta_url'           => $schedPageUrl . '?tab=upcoming',
            ];
            continue;
        }

        if ($bStatus === 'waiting_payment' && $remSec > 0 && empty($handledUnpaidBookingIds[$bid])) {
            $notifications[] = [
                'id'                => 'pay_reminder_' . $bid,
                'type'              => 'reminder',
                'persistent'        => true, 
                'booking_id'        => $bid,
                'title'             => 'Complete Your Payment',
                'message'           => "Finish payment for {$scope} ({$code}) within {TIMER} before your slot expires.",
                'remaining_seconds' => $remSec,
                'cta_label'         => 'Pay Now',
                'cta_url'           => $payUrl,
            ];
        }
    }

    echo json_encode([
        'ok'            => true,
        'notifications' => $notifications,
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    error_log('customer-notifications error: ' . $e->getMessage());
    echo json_encode([
        'ok'            => false,
        'notifications' => [],
    ]);
}
