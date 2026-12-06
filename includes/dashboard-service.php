<?php

declare(strict_types=1);

if (!function_exists('getDashboardPayload')) {
    function getDashboardPayload(PDO $pdo, string $csrfToken): array
    {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $pdo->exec('set search_path to sooma_wellness, public');

        $pdo->exec("
            update sooma_wellness.bookings
               set booking_status = 'expired',
                   updated_at = clock_timestamp()
             where booking_status = 'waiting_payment'
               and expires_at is not null
               and expires_at <= clock_timestamp()
        ");

        $totalUsers = (int) $pdo->query("
            select count(*) from sooma_wellness.customers
        ")->fetchColumn();

        $kpiRow = $pdo->query("
            select
                count(*) as total_bookings,
                count(*) filter (
                    where b.booking_status in ('waiting_payment', 'waiting_verification', 'confirmed')
                ) as active_bookings,
                count(*) filter (
                    where (b.booking_status = 'waiting_verification' or (p.payment_proof is not null and p.payment_proof <> ''))
                      and b.booking_status not in ('confirmed', 'completed', 'rejected', 'cancelled', 'expired')
                      and coalesce(p.verification_status, '') not in ('verified', 'rejected')
                ) as need_check,
                count(*) filter (
                    where b.booking_status = 'waiting_payment'
                      and (p.payment_proof is null or p.payment_proof = '')
                      and coalesce(p.verification_status, '') not in ('verified', 'rejected')
                ) as pending,
                count(*) filter (
                    where b.booking_status in ('confirmed', 'completed') or p.verification_status = 'verified'
                ) as confirmed,
                count(*) filter (
                    where b.booking_status = 'rejected' or p.verification_status = 'rejected'
                ) as rejected
            from sooma_wellness.bookings b
            left join sooma_wellness.payments p on p.payment_id = b.payment_id
        ")->fetch(PDO::FETCH_ASSOC);

        $totalRevenue = (int) $pdo->query("
            select coalesce(sum(gross_amount), 0)
              from sooma_wellness.payments
             where verification_status = 'verified'
        ")->fetchColumn();

        $year = (int) date('Y');
        $monthNames = [
            1 => 'January',
            2 => 'February',
            3 => 'March',
            4 => 'April',
            5 => 'May',
            6 => 'June',
            7 => 'July',
            8 => 'August',
            9 => 'September',
            10 => 'October',
            11 => 'November',
            12 => 'December',
        ];

        $monthsChart = [];
        foreach ($monthNames as $mNum => $mLabel) {
            $daysInMonth = cal_days_in_month(CAL_GREGORIAN, $mNum, $year);
            $monthsChart[$mLabel] = [
                'days'   => $daysInMonth,
                'values' => array_fill(0, $daysInMonth, 0),
            ];
        }

        $salesStmt = $pdo->prepare("
            select extract(month from coalesce(p.verified_at, p.uploaded_at, b.booked_at))::int as m,
                   extract(day from coalesce(p.verified_at, p.uploaded_at, b.booked_at))::int   as d,
                   coalesce(sum(p.gross_amount), 0)::bigint                                    as total
              from sooma_wellness.payments p
              left join sooma_wellness.bookings b on b.payment_id = p.payment_id
             where p.verification_status = 'verified'
               and coalesce(p.verified_at, p.uploaded_at, b.booked_at) is not null
               and extract(year from coalesce(p.verified_at, p.uploaded_at, b.booked_at)) = :yr
             group by 1, 2
        ");
        $salesStmt->execute([':yr' => $year]);

        foreach ($salesStmt->fetchAll(PDO::FETCH_ASSOC) as $sRow) {
            $mNum = (int) $sRow['m'];
            $dNum = (int) $sRow['d'];
            if (isset($monthNames[$mNum])) {
                $mLabel = $monthNames[$mNum];
                if ($dNum >= 1 && $dNum <= $monthsChart[$mLabel]['days']) {
                    $monthsChart[$mLabel]['values'][$dNum - 1] = (int) $sRow['total'];
                }
            }
        }

        $defaultMonth = $monthNames[(int) date('n')] ?? 'January';

        $stmt = $pdo->query("
            select b.booking_id,
                   coalesce(b.booking_code, 'BK-' || lpad(b.booking_id::text, 4, '0')) as display_id,
                   b.booking_status,
                   b.payment_type_choice,
                   b.user_package_id,
                   b.is_rescheduled,
                   b.reschedule_schedule_id,
                   coalesce(
                       nullif(trim(cs_resched.class_type), ''),
                       nullif(trim(b.class_type), ''),
                       nullif(trim(cs.class_type), ''),
                       'Regular'
                   ) as class_type,
                   u.name as customer_name,
                   mc.class_name,
                   mc.price,
                   coalesce(
                       nullif(trim(cs_resched.level), ''),
                       case
                           when lower(coalesce(nullif(trim(b.class_type), ''), nullif(trim(cs.class_type), ''), 'Regular')) = 'private'
                            and (nullif(trim(cs.level), '') is null or lower(trim(cs.level)) = 'all level')
                           then (
                               select nullif(trim(rc_match.level), '')
                                 from sooma_wellness.request_classes rc_match
                                where rc_match.customer_id = b.customer_id
                                  and rc_match.class_id = cs.class_id
                                  and rc_match.preferred_date = cs.schedule_date
                                  and rc_match.preferred_time = cs.start_time
                                order by rc_match.request_id desc
                                limit 1
                           )
                           else null
                       end,
                       nullif(trim(cs.level), ''),
                       'All Level'
                   ) as level,
                   coalesce(cs_resched.schedule_date, cs.schedule_date) as schedule_date,
                   to_char(coalesce(cs_resched.schedule_date, cs.schedule_date), 'YYYY-MM-DD') as date_iso,
                   to_char(coalesce(cs_resched.schedule_date, cs.schedule_date), 'DD Mon YYYY') || '<br>' ||
                   to_char(coalesce(cs_resched.start_time, cs.start_time), 'HH24:MI') || ' - ' ||
                   to_char(coalesce(cs_resched.end_time, cs.end_time), 'HH24:MI') as date_table,
                   to_char(coalesce(cs_resched.schedule_date, cs.schedule_date), 'DD Mon YYYY') || ' (' ||
                   to_char(coalesce(cs_resched.start_time, cs.start_time), 'HH24:MI') || ' - ' ||
                   to_char(coalesce(cs_resched.end_time, cs.end_time), 'HH24:MI') || ')' as schedule_full,
                   to_char(cs.schedule_date, 'DD Mon YYYY') || ' (' ||
                   to_char(cs.start_time, 'HH24:MI') || ' - ' ||
                   to_char(cs.end_time, 'HH24:MI') || ')' as original_date_label,
                   coalesce(u_inst_resched.name, u_inst.name, '-') as coach,
                   p.payment_id,
                   p.gross_amount,
                   p.payment_method,
                   p.payment_proof,
                   p.verification_status,
                   p.admin_note,
                   coalesce(
                       nullif(trim(pkg.package_name), ''),
                       (
                           select pkg_fb.package_name
                             from sooma_wellness.user_packages up_fb
                             join sooma_wellness.packages pkg_fb on pkg_fb.package_id = up_fb.package_id
                            where up_fb.customer_id = b.customer_id
                              and lower(coalesce(b.payment_type_choice, p.payment_method, '')) in ('package', 'packages', 'package_plan')
                            order by up_fb.user_package_id desc
                            limit 1
                       ),
                       ''
                   ) as package_name,
                   (
                       select string_agg(nullif(trim(ba.medical_notes), ''), '; ')
                         from sooma_wellness.booking_attendees ba
                        where ba.booking_id = b.booking_id
                   ) as medical_notes,
                   greatest(
                       1,
                       (
                           select count(*)
                             from sooma_wellness.booking_attendees ba
                            where ba.booking_id = b.booking_id
                       )
                   ) as attendee_count,
                   extract(epoch from coalesce(
                       case when b.is_rescheduled is true then b.updated_at::timestamptz else null end,
                       b.booked_at::timestamptz,
                       (coalesce(cs_resched.schedule_date, cs.schedule_date) + coalesce(cs_resched.start_time, cs.start_time))::timestamptz
                   )) as sort_ts
              from sooma_wellness.bookings b
              join sooma_wellness.customers c on c.customer_id = b.customer_id
              join sooma_wellness.users u on u.user_id = c.user_id
              join sooma_wellness.class_schedules cs on cs.schedule_id = b.schedule_id
              join sooma_wellness.master_classes mc on mc.class_id = cs.class_id
              left join sooma_wellness.instructors inst on inst.instructor_id = cs.instructor_id
              left join sooma_wellness.users u_inst on u_inst.user_id = inst.user_id
              left join sooma_wellness.class_schedules cs_resched on cs_resched.schedule_id = b.reschedule_schedule_id
              left join sooma_wellness.instructors inst_resched on inst_resched.instructor_id = cs_resched.instructor_id
              left join sooma_wellness.users u_inst_resched on u_inst_resched.user_id = inst_resched.user_id
              left join sooma_wellness.payments p on p.payment_id = b.payment_id
              left join sooma_wellness.user_packages up on up.user_package_id = b.user_package_id
              left join sooma_wellness.packages pkg on pkg.package_id = up.package_id
             order by
                case when b.is_rescheduled is true then 0 else 1 end asc,
                sort_ts desc,
                b.booking_id desc
        ");

        $combinedItems = [];

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $idStr         = (string) $r['booking_id'];
            $bStatus       = strtolower(trim((string) ($r['booking_status'] ?? 'pending')));
            $vStatus       = strtolower(trim((string) ($r['verification_status'] ?? '')));
            $payChoice     = strtolower(trim((string) ($r['payment_type_choice'] ?? '')));
            $payMethod     = strtolower(trim((string) ($r['payment_method'] ?? '')));
            $packageName   = trim((string) ($r['package_name'] ?? ''));
            $hasUserPkg    = !empty($r['user_package_id']);
            $rawProof      = trim((string) ($r['payment_proof'] ?? ''));
            $hasProof      = $rawProof !== '';
            $classType     = ucfirst(strtolower(trim((string) ($r['class_type'] ?? 'Regular'))));
            $isRescheduled = !empty($r['is_rescheduled']) && $r['is_rescheduled'] !== 'f';

            $isPackage = $hasUserPkg
                      || in_array($payChoice, ['package', 'packages', 'package_plan'], true)
                      || in_array($payMethod, ['package', 'packages', 'package_plan'], true)
                      || ($packageName !== '' && !$hasProof);

            if ($vStatus === 'rejected' || $bStatus === 'rejected') {
                $uiStatus = 'rejected';
            } elseif ($bStatus === 'confirmed' || $bStatus === 'completed' || $vStatus === 'verified') {
                $uiStatus = 'confirmed';
            } elseif ($bStatus === 'waiting_verification' || $hasProof) {
                $uiStatus = 'check';
            } else {
                $uiStatus = 'pending';
            }

            $isAccepted = in_array($bStatus, [
                'accepted',
                'approved',
                'waiting_payment',
                'waiting_verification',
                'confirmed',
                'completed',
            ], true) || $uiStatus === 'confirmed';

            $amount = $r['gross_amount'] !== null
                ? (int) $r['gross_amount']
                : ($isPackage ? 0 : ((int) $r['attendee_count'] * (int) $r['price']));

            if (!$hasProof) {
                $proofUrl = '';
            } elseif (str_starts_with($rawProof, 'data:')) {
                $proofUrl = preg_replace('/\s+/', '', $rawProof) ?? $rawProof;
            } elseif (
                str_starts_with($rawProof, 'http://') ||
                str_starts_with($rawProof, 'https://') ||
                str_starts_with($rawProof, '../') ||
                str_starts_with($rawProof, '/')
            ) {
                $proofUrl = $rawProof;
            } elseif (str_starts_with($rawProof, 'uploads/')) {
                $proofUrl = '../' . $rawProof;
            } else {
                $proofUrl = '../uploads/receipts/' . rawurlencode($rawProof);
            }

            $levelStr = trim((string) ($r['level'] ?? 'All Level')) ?: 'All Level';

            $combinedItems[] = [
                'sort_ts'        => (float) ($r['sort_ts'] ?? 0),
                'priority'       => $isRescheduled ? 0 : 1,
                'is_rescheduled' => $isRescheduled ? 1 : 0,
                'resched_sched'  => (int) ($r['reschedule_schedule_id'] ?? 0),
                'numeric_id'     => (int) $r['booking_id'],
                'data'           => [
                    'id'                  => $idStr,
                    'display_id'          => '#' . ltrim((string) $r['display_id'], '#'),
                    'name'                => (string) $r['customer_name'],
                    'class_name'          => (string) $r['class_name'],
                    'level'               => $levelStr,
                    'class_level'         => $r['class_name'] . ' — ' . $levelStr,
                    'class_type'          => $classType,
                    'booking_status'      => $bStatus,
                    'private_status'      => $bStatus,
                    'is_accepted'         => $isAccepted,
                    'is_private_request'  => false,
                    'payment_type'        => $isPackage ? 'package' : ($payMethod !== '' ? $payMethod : $payChoice),
                    'is_package'          => $isPackage,
                    'package_name'        => $packageName,
                    'date_iso'            => (string) $r['date_iso'],
                    'date_table'          => (string) $r['date_table'],
                    'schedule'            => (string) $r['schedule_full'],
                    'is_rescheduled'      => $isRescheduled,
                    'original_date_label' => $isRescheduled ? (string) ($r['original_date_label'] ?? '') : '',
                    'medical'             => $r['medical_notes'] ?: '-',
                    'coach'               => (string) $r['coach'],
                    'status'              => $uiStatus,
                    'amount'              => 'Rp' . number_format($amount, 0, '.', ','),
                    'receipt'             => $proofUrl,
                    'admin_note'          => (string) ($r['admin_note'] ?? ''),
                ],
            ];
        }

        $reqStmt = $pdo->query("
            select rc.request_id,
                   rc.preferred_date,
                   rc.preferred_time,
                   rc.medical_notes,
                   rc.status,
                   rc.user_package_id,
                   u.name as customer_name,
                   mc.class_name,
                   mc.price,
                   coalesce(nullif(trim(rc.level), ''), 'Beginner') as level,
                   coalesce(nullif(trim(rc.preferred_coach), ''), 'Any Available Coach') as preferred_coach,
                   coalesce(nullif(trim(rc.admin_note), ''), '') as admin_note,
                   lower(coalesce(nullif(trim(rc.payment_method), ''), 'dropin')) as payment_method,
                   coalesce(nullif(trim(pkg.package_name), ''), '') as package_name,
                   greatest(1, coalesce(rc.attendee_count, 1)) as attendee_count,
                   to_char(rc.preferred_date, 'YYYY-MM-DD') as date_iso,
                   to_char(rc.preferred_date, 'DD Mon YYYY') || '<br>' ||
                   to_char(rc.preferred_time, 'HH24:MI') || ' - ' ||
                   to_char((rc.preferred_time + interval '1 hour'), 'HH24:MI') as date_table,
                   to_char(rc.preferred_date, 'DD Mon YYYY') || ' (' ||
                   to_char(rc.preferred_time, 'HH24:MI') || ' - ' ||
                   to_char((rc.preferred_time + interval '1 hour'), 'HH24:MI') || ')' as schedule_full,
                   extract(epoch from coalesce(
                       rc.created_at,
                       (rc.preferred_date + rc.preferred_time)::timestamptz
                   )) as sort_ts
              from sooma_wellness.request_classes rc
              join sooma_wellness.customers c on c.customer_id = rc.customer_id
              join sooma_wellness.users u on u.user_id = c.user_id
              join sooma_wellness.master_classes mc on mc.class_id = rc.class_id
              left join sooma_wellness.user_packages up on up.user_package_id = rc.user_package_id
              left join sooma_wellness.packages pkg on pkg.package_id = up.package_id
             where lower(trim(coalesce(rc.status, 'pending'))) in ('pending', 'rejected')
             order by rc.request_id desc
        ");

        $pendingReqCount  = 0;
        $rejectedReqCount = 0;

        foreach ($reqStmt->fetchAll(PDO::FETCH_ASSOC) as $rc) {
            $reqIdStr  = 'req-' . $rc['request_id'];
            $rcStatus  = strtolower(trim((string) ($rc['status'] ?? 'pending')));
            $uiStatus  = $rcStatus === 'rejected' ? 'rejected' : 'pending';
            $levelStr  = trim((string) ($rc['level'] ?? 'Beginner')) ?: 'Beginner';
            $attCount  = max(1, (int) ($rc['attendee_count'] ?? 1));
            $payMethod = (string) ($rc['payment_method'] ?? 'dropin');
            $isReqPkg  = !empty($rc['user_package_id']) || in_array($payMethod, ['package', 'packages', 'package_plan'], true);
            $amount    = $isReqPkg ? 0 : ($attCount * (int) $rc['price']);

            if ($uiStatus === 'rejected') {
                $rejectedReqCount++;
            } else {
                $pendingReqCount++;
            }

            $combinedItems[] = [
                'sort_ts'        => (float) ($rc['sort_ts'] ?? 0),
                'priority'       => $uiStatus === 'pending' ? 0 : 2,
                'is_rescheduled' => 0,
                'resched_sched'  => 0,
                'numeric_id'     => (int) $rc['request_id'],
                'data'           => [
                    'id'                  => $reqIdStr,
                    'display_id'          => sprintf('#REQ-%04d', (int) $rc['request_id']),
                    'name'                => (string) $rc['customer_name'],
                    'class_name'          => (string) $rc['class_name'],
                    'level'               => $levelStr,
                    'class_level'         => $rc['class_name'] . ' — ' . $levelStr,
                    'class_type'          => 'Private',
                    'booking_status'      => $rcStatus,
                    'private_status'      => $rcStatus,
                    'is_accepted'         => false,
                    'is_private_request'  => true,
                    'payment_type'        => $isReqPkg ? 'package' : $payMethod,
                    'is_package'          => $isReqPkg,
                    'package_name'        => trim((string) ($rc['package_name'] ?? '')),
                    'date_iso'            => (string) $rc['date_iso'],
                    'date_table'          => (string) $rc['date_table'],
                    'schedule'            => (string) $rc['schedule_full'],
                    'is_rescheduled'      => false,
                    'original_date_label' => '',
                    'medical'             => $rc['medical_notes'] ?: '-',
                    'coach'               => (string) $rc['preferred_coach'],
                    'status'              => $uiStatus,
                    'amount'              => 'Rp' . number_format($amount, 0, '.', ','),
                    'receipt'             => '',
                    'admin_note'          => (string) ($rc['admin_note'] ?? ''),
                ],
            ];
        }

        usort($combinedItems, static function (array $a, array $b): int {
            if ($a['priority'] !== $b['priority']) {
                return $a['priority'] <=> $b['priority'];
            }
            if (($a['is_rescheduled'] ?? 0) !== ($b['is_rescheduled'] ?? 0)) {
                return ($b['is_rescheduled'] ?? 0) <=> ($a['is_rescheduled'] ?? 0);
            }
            if ($a['sort_ts'] !== $b['sort_ts']) {
                return $b['sort_ts'] <=> $a['sort_ts'];
            }
            if (($a['resched_sched'] ?? 0) !== ($b['resched_sched'] ?? 0)) {
                return ($b['resched_sched'] ?? 0) <=> ($a['resched_sched'] ?? 0);
            }
            return $b['numeric_id'] <=> $a['numeric_id'];
        });

        $bookings     = [];
        $bookingOrder = [];

        foreach ($combinedItems as $entry) {
            $item           = $entry['data'];
            $bookingOrder[] = $item['id'];
            $bookings[$item['id']] = $item;
        }

        $totalBookingsCount  = (int) ($kpiRow['total_bookings'] ?? 0) + $pendingReqCount + $rejectedReqCount;
        $activeBookingsCount = (int) ($kpiRow['active_bookings'] ?? 0) + $pendingReqCount;
        $pendingTotalCount   = (int) ($kpiRow['pending'] ?? 0) + $pendingReqCount;
        $rejectedTotalCount  = (int) ($kpiRow['rejected'] ?? 0) + $rejectedReqCount;

        return [
            'csrf'         => $csrfToken,
            'perPage'      => 6,
            'statusLabels' => [
                'check'     => 'Check',
                'pending'   => 'Pending',
                'confirmed' => 'Confirmed',
                'rejected'  => 'Rejected',
            ],
            'kpi' => [
                'total_user'      => ['value' => number_format($totalUsers), 'pct' => 'Active', 'dir' => 'up'],
                'active_bookings' => ['value' => (string) $activeBookingsCount, 'pct' => 'Live', 'dir' => 'up'],
                'total_revenue'   => ['value' => 'Rp ' . number_format($totalRevenue, 0, ',', '.'), 'pct' => 'Verified', 'dir' => 'up'],
                'pending_payment' => ['value' => (string) $pendingTotalCount, 'pct' => 'Queue', 'dir' => 'up'],
            ],
            'booking_kpi' => [
                'total_bookings' => ['value' => (string) $totalBookingsCount, 'pct' => '100%', 'dir' => 'up'],
                'check'          => ['value' => (string) ($kpiRow['need_check'] ?? 0), 'pct' => 'To Review', 'dir' => 'up'],
                'confirmed'      => ['value' => (string) ($kpiRow['confirmed'] ?? 0), 'pct' => 'Verified', 'dir' => 'up'],
                'rejected'       => ['value' => (string) $rejectedTotalCount, 'pct' => 'Declined', 'dir' => 'down'],
            ],
            'chart' => [
                'default' => $defaultMonth,
                'months'  => $monthsChart,
            ],
            'booking_order' => $bookingOrder,
            'bookings'      => (object) $bookings,
        ];
    }
}