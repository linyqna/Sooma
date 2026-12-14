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

$txPageUrl      = $rootUrl . '/customer/profile-transaction.php';
$reqPageUrl     = $rootUrl . '/customer/profile-private-request.php';
$schedPageUrl   = $rootUrl . '/customer/profile-schedule.php';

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
           and coalesce(b.expires_at, b.booked_at + interval '30 minutes') <= clock_timestamp()
    ");
    $expireStmt->execute([':user_id' => $userId]);

    $notifications = [];
    $handledUnpaidBookingIds = [];

    $reqStmt = $pdo->prepare("
        select rc.request_id,
               lower(trim(coalesce(rc.status, 'pending'))) as status,
               coalesce(nullif(trim(to_jsonb(rc)->>'admin_note'), ''), '') as admin_note,
               coalesce(nullif(trim(to_jsonb(rc)->>'updated_at'), ''), rc.preferred_date::text) as state_stamp,
               mc.class_name,
               b_link.booking_id as linked_booking_id,
               coalesce(b_link.booking_code, 'BKG-' || b_link.booking_id) as linked_booking_code,
               lower(trim(coalesce(b_link.booking_status, ''))) as linked_booking_status,
               coalesce(b_link.remaining_seconds, 0) as linked_remaining_seconds
          from sooma_wellness.request_classes rc
          join sooma_wellness.customers c on c.customer_id = rc.customer_id
          join sooma_wellness.master_classes mc on mc.class_id = rc.class_id
          left join lateral (
              select b.booking_id,
                     b.booking_code,
                     b.booking_status,
                     greatest(
                         0,
                         ceil(extract(epoch from (coalesce(b.expires_at, b.booked_at + interval '30 minutes') - clock_timestamp())))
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
        $reqId      = (int) $r['request_id'];
        $reqCode    = '#REQ-' . str_pad((string) $reqId, 4, '0', STR_PAD_LEFT);
        $rawStatus  = (string) $r['status'];
        $className  = (string) $r['class_name'];
        $adminNote  = trim((string) ($r['admin_note'] ?? ''));
        $linkedBid  = (int) ($r['linked_booking_id'] ?? 0);
        $linkedSt   = (string) ($r['linked_booking_status'] ?? '');
        $remSec     = (int) ($r['linked_remaining_seconds'] ?? 0);

        if (in_array($rawStatus, ['approved', 'accepted', 'confirmed'], true)) {
            if ($linkedBid > 0 && $linkedSt === 'waiting_payment' && $remSec > 0) {
                $handledUnpaidBookingIds[$linkedBid] = true;
                $notifications[] = [
                    'id'                => 'req_approved_pay_' . $reqId . '_' . $linkedBid,
                    'type'              => 'approved',
                    'persistent'        => false, 
                    'booking_id'        => $linkedBid,
                    'title'             => 'Private Request Approved',
                    'message'           => "Your Private {$className} ({$reqCode}) is approved. Pay within {TIMER} to keep your slot.",
                    'remaining_seconds' => $remSec,
                    'cta_label'         => 'Pay Now',
                    'cta_url'           => $paymentPageUrl . '?id=' . $linkedBid . '&type=private',
                ];
            } else {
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
        } elseif ($rawStatus === 'rejected') {
            $reasonSuffix = $adminNote !== '' ? " Reason: {$adminNote}" : ' Please check details or submit a new request.';
            $notifications[] = [
                'id'                => 'req_rejected_' . $reqId,
                'type'              => 'rejected',
                'persistent'        => false,
                'booking_id'        => 0,
                'title'             => 'Private Request Declined',
                'message'           => "Your Private {$className} ({$reqCode}) was declined.{$reasonSuffix}",
                'remaining_seconds' => null,
                'cta_label'         => 'View',
                'cta_url'           => $reqPageUrl . '?tab=history',
            ];
        }
    }

    $bkgStmt = $pdo->prepare("
        select b.booking_id,
               lower(trim(coalesce(b.booking_status, ''))) as booking_status,
               coalesce(nullif(trim(b.booking_code), ''), 'BKG-' || b.booking_id) as code,
               greatest(
                   0,
                   ceil(extract(epoch from (coalesce(b.expires_at, b.booked_at + interval '30 minutes') - clock_timestamp())))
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
               coalesce(
                   nullif(trim(to_jsonb(p)->>'admin_note'), ''),
                   nullif(trim(to_jsonb(p)->>'rejection_reason'), ''),
                   ''
               ) as admin_note,
               coalesce(p.payment_id, 0) as payment_id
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
           and b.booked_at >= (clock_timestamp() - interval '14 days')
         order by b.booking_id desc
         limit 15
    ");
    $bkgStmt->execute([':user_id' => $userId]);

    foreach ($bkgStmt->fetchAll(PDO::FETCH_ASSOC) as $b) {
        $bid        = (int) $b['booking_id'];
        $bStatus    = (string) $b['booking_status'];
        $vStatus    = (string) $b['verification_status'];
        $code       = '#' . ltrim((string) $b['code'], '#');
        $remSec     = (int) $b['remaining_seconds'];
        $isPrivate  = filter_var($b['is_private'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $className  = (string) $b['class_name'];
        $hasProof   = trim((string) ($b['payment_proof'] ?? '')) !== '';
        $paymentId  = (int) ($b['payment_id'] ?? 0);
        $adminNote  = trim((string) ($b['admin_note'] ?? ''));

        $payUrl = $paymentPageUrl . '?id=' . $bid . ($isPrivate ? '&type=private' : '');

        if ($vStatus === 'rejected' || $bStatus === 'rejected' || $bStatus === 'payment_rejected') {
            $title = $isPrivate ? 'Private Payment Rejected' : 'Payment Receipt Rejected';
            $scope = $isPrivate ? "Private {$className}" : $className;
            $noteTxt = $adminNote !== '' ? " Note: {$adminNote}" : ' Please upload a valid payment receipt.';

            $notifications[] = [
                'id'                => 'pay_rejected_' . $bid . '_' . $paymentId,
                'type'              => 'rejected',
                'persistent'        => false,
                'booking_id'        => $bid,
                'title'             => $title,
                'message'           => "Payment receipt for {$scope} ({$code}) was rejected.{$noteTxt}",
                'remaining_seconds' => null,
                'cta_label'         => 'View',
                'cta_url'           => $txPageUrl . '?tab=history',
            ];
            continue;
        }

        $isConfirmed = in_array($bStatus, ['confirmed', 'completed'], true)
            || in_array($vStatus, ['verified', 'approved', 'confirmed', 'paid'], true);

        if ($isConfirmed && ($hasProof || $paymentId > 0)) {
            $title = $isPrivate ? 'Private Payment Approved' : 'Payment Receipt Approved';
            $scope = $isPrivate ? "Private {$className}" : $className;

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

        if ($bStatus === 'waiting_payment' && $remSec > 0 && !$hasProof && empty($handledUnpaidBookingIds[$bid])) {
            $scope = $isPrivate ? "Private {$className}" : $className;

            $notifications[] = [
                'id'                => 'pay_reminder_' . $bid,
                'type'              => 'reminder',
                'persistent'        => true, // Muncul setiap membuka web selama belum bayar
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