<?php
declare(strict_types=1);

namespace Cvms\Admin;

use Cvms\Auth\RbacService;
use Cvms\Core\AuditLogger;
use Cvms\Core\Database;
use Cvms\Core\Security;
use Cvms\Core\SettingsRepository;
use InvalidArgumentException;
use PDO;

/**
 * Provides real database-driven KPIs, dashboard visual analytics (M-13),
 * and the 8 operational report suites + CSV-injection-safe export datasets (M-20).
 */
final class AdminAnalyticsService
{
    public const REPORT_TYPES = [
        'DAILY_VISITORS'        => 'Daily Visitor Report',
        'WEEKLY_VISITORS'       => 'Weekly Visitor Report',
        'MONTHLY_VISITORS'      => 'Monthly Visitor Report',
        'CATEGORY_DISTRIBUTION' => 'Visitor-Category Report',
        'ENTRY_EXIT_SUMMARY'    => 'Entry & Exit Report',
        'POLICE_ACTIVITY'       => 'Police Activity Report',
        'FAILED_SCANS'          => 'Failed Scan Report',
        'CAMPUS_OCCUPANCY'      => 'Campus Occupancy Report',
    ];

    public function __construct(
        private Database $db,
        private SettingsRepository $settings,
        private AuditLogger $audit
    ) {
    }

    /**
     * Real-time database KPIs & operational queue/alert figures for M-13 Dashboard.
     */
    public function getDashboardOverview(): array
    {
        $pdo = $this->db->pdo();
        $today = date('Y-m-d');

        $totalVisitors = (int) $pdo->query('SELECT COUNT(*) FROM visitor_applications')->fetchColumn();
        $stmtToday = $pdo->prepare('SELECT COUNT(*) FROM visitor_applications WHERE requested_visit_date = :today');
        $stmtToday->execute([':today' => $today]);
        $visitorsToday = (int) $stmtToday->fetchColumn();

        $insideNow = (int) $pdo->query(
            "SELECT COUNT(*) FROM campus_movements WHERE exit_at IS NULL AND movement_status = 'INSIDE'"
        )->fetchColumn();

        $totalEntries = (int) $pdo->query('SELECT COUNT(*) FROM campus_movements')->fetchColumn();
        $totalExits = (int) $pdo->query(
            "SELECT COUNT(*) FROM campus_movements WHERE movement_status = 'EXITED'"
        )->fetchColumn();
        $manualClosures = (int) $pdo->query(
            "SELECT COUNT(*) FROM campus_movements WHERE movement_status = 'MANUALLY_CLOSED'"
        )->fetchColumn();

        $pendingApps = (int) $pdo->query(
            "SELECT COUNT(*) FROM visitor_applications
             WHERE requires_admin_approval = TRUE AND workflow_status IN ('SUBMITTED', 'UNDER_VERIFICATION')"
        )->fetchColumn();
        $approvedApps = (int) $pdo->query(
            "SELECT COUNT(*) FROM visitor_applications WHERE workflow_status IN ('APPROVED', 'PASS_GENERATED')"
        )->fetchColumn();
        $rejectedApps = (int) $pdo->query(
            "SELECT COUNT(*) FROM visitor_applications WHERE workflow_status = 'REJECTED'"
        )->fetchColumn();

        $activePolice = (int) $pdo->query(
            "SELECT COUNT(*) FROM police_profiles pp
             JOIN users u ON u.user_id = pp.user_id
             WHERE u.account_status = 'ACTIVE'"
        )->fetchColumn();
        $pendingPolice = (int) $pdo->query(
            "SELECT COUNT(*) FROM police_profiles WHERE verification_status = 'PENDING_VERIFICATION'"
        )->fetchColumn();

        $activeEmployees = (int) $pdo->query(
            "SELECT COUNT(*) FROM employee_profiles ep
             JOIN users u ON u.user_id = ep.user_id
             WHERE u.account_status = 'ACTIVE'"
        )->fetchColumn();
        $pendingEmployees = (int) $pdo->query(
            "SELECT COUNT(*) FROM employee_profiles WHERE verification_status = 'PENDING_VERIFICATION'"
        )->fetchColumn();

        $activePasses = (int) $pdo->query(
            "SELECT COUNT(*) FROM visitor_passes WHERE pass_status = 'ACTIVE'"
        )->fetchColumn();

        $pendingDocs = (int) $pdo->query(
            "SELECT COUNT(*) FROM documents WHERE verification_status = 'PENDING' AND is_purged = FALSE"
        )->fetchColumn();

        $failedScansTotal = (int) $pdo->query(
            "SELECT COUNT(*) FROM scan_logs WHERE scan_outcome = 'FAILED'"
        )->fetchColumn();

        $todayUtcStart = (new \DateTimeImmutable($today . ' 00:00:00'))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:sP');
        $stmtFailToday = $pdo->prepare(
            "SELECT COUNT(*) FROM scan_logs WHERE scan_outcome = 'FAILED' AND scanned_at >= :ts"
        );
        $stmtFailToday->execute([':ts' => $todayUtcStart]);
        $failedScansToday = (int) $stmtFailToday->fetchColumn();

        // Compute overstays accurately from open INSIDE movements without auto-closing
        $overstayGrace = max(0, $this->settings->getInt('campus.overstay_alert_minutes', 30));
        $nowTs = time();
        $openRows = $pdo->query(
            "SELECT cm.entry_at, vp.valid_until_date, vp.valid_until_time
             FROM campus_movements cm
             JOIN visitor_passes vp ON vp.pass_id = cm.pass_id
             WHERE cm.exit_at IS NULL AND cm.movement_status = 'INSIDE'"
        )->fetchAll(PDO::FETCH_ASSOC);

        $overstayCount = 0;
        foreach ($openRows as $r) {
            $validEndDt = strtotime((string) $r['valid_until_date'] . ' ' . (string) $r['valid_until_time']) ?: $nowTs;
            if ($today > (string) $r['valid_until_date'] || $nowTs > ($validEndDt + ($overstayGrace * 60))) {
                $overstayCount++;
            }
        }

        // Latest integration health metrics
        $intStmt = $pdo->query(
            'SELECT service_name, outcome_status, latency_ms, logged_at
             FROM integration_logs
             ORDER BY logged_at DESC
             LIMIT 10'
        )->fetchAll(PDO::FETCH_ASSOC);
        $notifFailed = (int) $pdo->query(
            "SELECT COUNT(*) FROM notifications WHERE current_status = 'FAILED'"
        )->fetchColumn();

        return [
            'generated_at_local'       => date('Y-m-d H:i:s'),
            'total_registered_visitors'=> $totalVisitors,
            'total_visitors_today'     => $visitorsToday,
            'currently_inside_campus'  => $insideNow,
            'total_entries'            => $totalEntries,
            'total_exits'              => $totalExits,
            'manual_occupancy_closures'=> $manualClosures,
            'pending_applications'     => $pendingApps,
            'approved_applications'    => $approvedApps,
            'rejected_applications'    => $rejectedApps,
            'active_police_accounts'   => $activePolice,
            'pending_police_accounts'  => $pendingPolice,
            'active_employee_accounts' => $activeEmployees,
            'pending_employee_accounts'=> $pendingEmployees,
            'active_passes'            => $activePasses,
            'pending_documents'        => $pendingDocs,
            'failed_scans_total'       => $failedScansTotal,
            'failed_scans_today'       => $failedScansToday,
            'overstay_count'           => $overstayCount,
            'failed_notifications'     => $notifFailed,
            'recent_integrations'      => $intStmt,
        ];
    }

    /**
     * Builds Daily (14d), Weekly (8w), Monthly (6m), Category Distribution,
     * and Entry/Exit Trend datasets from live database records for M-13 charts.
     */
    public function getDashboardCharts(): array
    {
        $pdo = $this->db->pdo();
        $today = new \DateTimeImmutable('today');

        // 1. Daily Visitors (last 14 days including today)
        $dailyStart = $today->modify('-13 days');
        $dailyMap = [];
        for ($i = 0; $i < 14; $i++) {
            $d = $dailyStart->modify("+{$i} days")->format('Y-m-d');
            $dailyMap[$d] = 0;
        }
        $stmtD = $pdo->prepare(
            'SELECT requested_visit_date, COUNT(*) AS cnt
             FROM visitor_applications
             WHERE requested_visit_date >= :df AND requested_visit_date <= :dt
             GROUP BY requested_visit_date
             ORDER BY requested_visit_date ASC'
        );
        $stmtD->execute([
            ':df' => $dailyStart->format('Y-m-d'),
            ':dt' => $today->format('Y-m-d'),
        ]);
        foreach ($stmtD->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $k = (string) $row['requested_visit_date'];
            if (isset($dailyMap[$k])) {
                $dailyMap[$k] = (int) $row['cnt'];
            }
        }
        $dailySeries = [];
        foreach ($dailyMap as $dateStr => $cnt) {
            $dailySeries[] = [
                'label' => substr($dateStr, 5),
                'date'  => $dateStr,
                'count' => $cnt,
            ];
        }

        // 2. Weekly Visitors (last 8 ISO weeks)
        $weekStart = $today->modify('monday this week')->modify('-7 weeks');
        $weeklyMap = [];
        for ($w = 0; $w < 8; $w++) {
            $ws = $weekStart->modify("+{$w} weeks");
            $weeklyMap[$ws->format('o-\WW')] = ['label' => $ws->format('M d'), 'count' => 0];
        }
        $stmtW = $pdo->prepare(
            'SELECT requested_visit_date FROM visitor_applications WHERE requested_visit_date >= :wf'
        );
        $stmtW->execute([':wf' => $weekStart->format('Y-m-d')]);
        foreach ($stmtW->fetchAll(PDO::FETCH_COLUMN) as $vd) {
            $dtObj = \DateTimeImmutable::createFromFormat('Y-m-d', (string) $vd);
            if ($dtObj !== false) {
                $wkKey = $dtObj->format('o-\WW');
                if (isset($weeklyMap[$wkKey])) {
                    $weeklyMap[$wkKey]['count']++;
                }
            }
        }
        $weeklySeries = array_values($weeklyMap);

        // 3. Monthly Visitors (last 6 months)
        $monthStart = new \DateTimeImmutable($today->format('Y-m-01'));
        $monthOrigin = $monthStart->modify('-5 months');
        $monthlyMap = [];
        for ($m = 0; $m < 6; $m++) {
            $ms = $monthOrigin->modify("+{$m} months");
            $monthlyMap[$ms->format('Y-m')] = ['label' => $ms->format('M Y'), 'count' => 0];
        }
        $stmtM = $pdo->prepare(
            'SELECT requested_visit_date FROM visitor_applications WHERE requested_visit_date >= :mf'
        );
        $stmtM->execute([':mf' => $monthOrigin->format('Y-m-d')]);
        foreach ($stmtM->fetchAll(PDO::FETCH_COLUMN) as $vd) {
            $ym = substr((string) $vd, 0, 7);
            if (isset($monthlyMap[$ym])) {
                $monthlyMap[$ym]['count']++;
            }
        }
        $monthlySeries = array_values($monthlyMap);

        // 4. Category-wise distribution
        $catRows = $pdo->query(
            'SELECT vc.category_code, vc.display_name, COUNT(va.application_id) AS total
             FROM visitor_categories vc
             LEFT JOIN visitor_applications va ON va.category_id = vc.category_id
             GROUP BY vc.category_id, vc.category_code, vc.display_name, vc.sort_order
             ORDER BY vc.sort_order ASC'
        )->fetchAll(PDO::FETCH_ASSOC);
        $categorySeries = array_map(static fn(array $r): array => [
            'code'  => (string) $r['category_code'],
            'label' => (string) $r['display_name'],
            'count' => (int) $r['total'],
        ], $catRows);

        // 5. Entry and Exit Trends (last 14 days, local court date)
        $trendMap = [];
        foreach ($dailyMap as $dateStr => $_) {
            $trendMap[$dateStr] = ['label' => substr($dateStr, 5), 'date' => $dateStr, 'in' => 0, 'out' => 0, 'failed' => 0];
        }
        $utcOrigin = $dailyStart->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:sP');
        $stmtMov = $pdo->prepare(
            'SELECT entry_at, exit_at, movement_status FROM campus_movements WHERE entry_at >= :u OR exit_at >= :u2'
        );
        $stmtMov->execute([':u' => $utcOrigin, ':u2' => $utcOrigin]);
        foreach ($stmtMov->fetchAll(PDO::FETCH_ASSOC) as $mov) {
            $inTs = strtotime((string) $mov['entry_at']);
            if ($inTs !== false) {
                $inDay = date('Y-m-d', $inTs);
                if (isset($trendMap[$inDay])) {
                    $trendMap[$inDay]['in']++;
                }
            }
            if (!empty($mov['exit_at']) && (string) $mov['movement_status'] === 'EXITED') {
                $outTs = strtotime((string) $mov['exit_at']);
                if ($outTs !== false) {
                    $outDay = date('Y-m-d', $outTs);
                    if (isset($trendMap[$outDay])) {
                        $trendMap[$outDay]['out']++;
                    }
                }
            }
        }
        $stmtFail = $pdo->prepare(
            "SELECT scanned_at FROM scan_logs WHERE scan_outcome = 'FAILED' AND scanned_at >= :u"
        );
        $stmtFail->execute([':u' => $utcOrigin]);
        foreach ($stmtFail->fetchAll(PDO::FETCH_COLUMN) as $st) {
            $fTs = strtotime((string) $st);
            if ($fTs !== false) {
                $fDay = date('Y-m-d', $fTs);
                if (isset($trendMap[$fDay])) {
                    $trendMap[$fDay]['failed']++;
                }
            }
        }

        return [
            'daily_visitors'        => $dailySeries,
            'weekly_visitors'       => $weeklySeries,
            'monthly_visitors'      => $monthlySeries,
            'category_distribution' => $categorySeries,
            'entry_exit_trends'     => array_values($trendMap),
        ];
    }

    /**
     * Generates one of the 8 approved M-20 analytical report suites with bounded date validation.
     */
    public function generateReport(string $reportType, array $filters = []): array
    {
        $type = strtoupper(trim($reportType));
        if (!isset(self::REPORT_TYPES[$type])) {
            throw new InvalidArgumentException('Unsupported report type selected.');
        }

        $today = date('Y-m-d');
        $defaultFrom = date('Y-m-d', strtotime($today . ' -29 days'));
        [$dateFrom, $dateTo] = $this->validateBoundedRange(
            (string) ($filters['date_from'] ?? $defaultFrom),
            (string) ($filters['date_to'] ?? $today)
        );
        $gateId = (int) ($filters['gate_id'] ?? 0);
        $categoryCode = trim((string) ($filters['category_code'] ?? ''));
        $officerId = trim((string) ($filters['officer_user_id'] ?? ''));
        if ($officerId !== '' && !$this->isValidUuid($officerId)) {
            throw new InvalidArgumentException('Invalid Police officer identifier.');
        }

        return match ($type) {
            'DAILY_VISITORS'        => $this->buildVisitorPeriodReport($type, 'DAY', $dateFrom, $dateTo, $categoryCode),
            'WEEKLY_VISITORS'       => $this->buildVisitorPeriodReport($type, 'WEEK', $dateFrom, $dateTo, $categoryCode),
            'MONTHLY_VISITORS'      => $this->buildVisitorPeriodReport($type, 'MONTH', $dateFrom, $dateTo, $categoryCode),
            'CATEGORY_DISTRIBUTION' => $this->buildCategoryReport($dateFrom, $dateTo),
            'ENTRY_EXIT_SUMMARY'    => $this->buildEntryExitReport($dateFrom, $dateTo, $gateId),
            'POLICE_ACTIVITY'       => $this->buildPoliceActivityReport($dateFrom, $dateTo, $gateId, $officerId),
            'FAILED_SCANS'          => $this->buildFailedScansReport($dateFrom, $dateTo, $gateId, $officerId),
            'CAMPUS_OCCUPANCY'      => $this->buildOccupancyReport($dateFrom, $dateTo, $gateId),
        };
    }

    /**
     * Records a mandatory M-21 audit log when an Admin exports a report CSV/print output.
     */
    public function logReportExport(array $adminUser, string $reportType, array $filters, int $rowCount): void
    {
        $adminId = (string) ($adminUser['user_id'] ?? '');
        $this->audit->logStandalone(
            $adminId !== '' ? $adminId : null,
            (string) ($adminUser['roles'][0] ?? RbacService::ROLE_ADMIN),
            (string) ($adminUser['email'] ?? $adminId),
            'REPORT_EXPORT',
            'REPORT_EXPORTED',
            'reports',
            $reportType,
            'SUCCESS',
            'Exported ' . (self::REPORT_TYPES[$reportType] ?? $reportType) . " ({$rowCount} rows)",
            null,
            [
                'report_type' => $reportType,
                'date_from'   => $filters['date_from'] ?? '',
                'date_to'     => $filters['date_to'] ?? '',
                'row_count'   => $rowCount,
            ]
        );
    }

    /**
     * Neutralizes CSV formula injection (=, +, -, @, tab, CR) per M-20 security rules.
     */
    public static function sanitizeCsvCell(mixed $value): string
    {
        $str = (string) $value;
        if ($str !== '' && preg_match('/^[=+\-@\t\r]/', $str)) {
            return "'" . $str;
        }
        return $str;
    }

    private function buildVisitorPeriodReport(
        string $reportType,
        string $bucketMode,
        string $dateFrom,
        string $dateTo,
        string $categoryCode
    ): array {
        $pdo = $this->db->pdo();
        $where = ['va.requested_visit_date >= :df', 'va.requested_visit_date <= :dt'];
        $params = [':df' => $dateFrom, ':dt' => $dateTo];

        if ($categoryCode !== '') {
            $where[] = 'vc.category_code = :cc';
            $params[':cc'] = $categoryCode;
        }

        $sql = 'SELECT va.requested_visit_date, va.workflow_status, va.requires_admin_approval,
                       vp.pass_id, vp.pass_status
                FROM visitor_applications va
                JOIN visitor_categories vc ON vc.category_id = va.category_id
                LEFT JOIN visitor_passes vp ON vp.pass_id = (
                    SELECT p2.pass_id FROM visitor_passes p2
                    WHERE p2.application_id = va.application_id
                    ORDER BY p2.issued_at DESC LIMIT 1
                )
                WHERE ' . implode(' AND ', $where) . '
                ORDER BY va.requested_visit_date ASC';

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $buckets = [];
        $totals = ['apps' => 0, 'passes' => 0, 'approved' => 0, 'rejected' => 0, 'pending' => 0];

        foreach ($rows as $r) {
            $d = (string) $r['requested_visit_date'];
            $key = match ($bucketMode) {
                'WEEK'  => (\DateTimeImmutable::createFromFormat('Y-m-d', $d)?->format('o-\WW')) ?? substr($d, 0, 7),
                'MONTH' => substr($d, 0, 7),
                default => $d,
            };
            $label = match ($bucketMode) {
                'WEEK'  => 'Week ' . $key,
                'MONTH' => (\DateTimeImmutable::createFromFormat('Y-m-d', substr($d, 0, 7) . '-01')?->format('M Y')) ?? $key,
                default => $d,
            };

            if (!isset($buckets[$key])) {
                $buckets[$key] = [
                    'period'   => $label,
                    'total'    => 0,
                    'auto'     => 0,
                    'gated'    => 0,
                    'approved' => 0,
                    'rejected' => 0,
                    'pending'  => 0,
                    'passes'   => 0,
                ];
            }

            $buckets[$key]['total']++;
            $totals['apps']++;
            if (!empty($r['requires_admin_approval'])) {
                $buckets[$key]['gated']++;
            } else {
                $buckets[$key]['auto']++;
            }

            $ws = (string) $r['workflow_status'];
            if (in_array($ws, ['APPROVED', 'PASS_GENERATED'], true)) {
                $buckets[$key]['approved']++;
                $totals['approved']++;
            } elseif ($ws === 'REJECTED') {
                $buckets[$key]['rejected']++;
                $totals['rejected']++;
            } else {
                $buckets[$key]['pending']++;
                $totals['pending']++;
            }

            if (!empty($r['pass_id'])) {
                $buckets[$key]['passes']++;
                $totals['passes']++;
            }
        }

        ksort($buckets);
        $tableRows = [];
        foreach ($buckets as $b) {
            $tableRows[] = [
                $b['period'],
                $b['total'],
                $b['auto'],
                $b['gated'],
                $b['approved'],
                $b['rejected'],
                $b['pending'],
                $b['passes'],
            ];
        }

        return [
            'report_type' => $reportType,
            'title'       => self::REPORT_TYPES[$reportType],
            'date_from'   => $dateFrom,
            'date_to'     => $dateTo,
            'summary'     => [
                ['label' => 'Total Applications', 'value' => $totals['apps']],
                ['label' => 'Passes Issued', 'value' => $totals['passes']],
                ['label' => 'Approved / Passed', 'value' => $totals['approved']],
                ['label' => 'Rejected', 'value' => $totals['rejected']],
            ],
            'columns' => ['Period', 'Total Applications', 'Auto-Validated', 'Admin-Gated', 'Approved / Passed', 'Rejected', 'Pending', 'Passes Issued'],
            'rows'    => $tableRows,
            'chart'   => array_values(array_map(static fn(array $b): array => [
                'label' => $b['period'],
                'value' => $b['total'],
            ], $buckets)),
        ];
    }

    private function buildCategoryReport(string $dateFrom, string $dateTo): array
    {
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare(
            'SELECT vc.display_name AS category_name, vc.primary_group,
                    COUNT(va.application_id) AS total_apps,
                    SUM(CASE WHEN va.application_mode = \'ON_BEHALF\' THEN 1 ELSE 0 END) AS on_behalf_count,
                    SUM(CASE WHEN va.workflow_status = \'PASS_GENERATED\' THEN 1 ELSE 0 END) AS pass_count,
                    SUM(CASE WHEN va.workflow_status = \'REJECTED\' THEN 1 ELSE 0 END) AS rejected_count,
                    COUNT(cr.case_record_id) AS manual_case_count
             FROM visitor_categories vc
             LEFT JOIN visitor_applications va
                    ON va.category_id = vc.category_id
                   AND va.requested_visit_date >= :df
                   AND va.requested_visit_date <= :dt
             LEFT JOIN case_records cr ON cr.application_id = va.application_id
             GROUP BY vc.category_id, vc.display_name, vc.primary_group, vc.sort_order
             ORDER BY vc.sort_order ASC'
        );
        $stmt->execute([':df' => $dateFrom, ':dt' => $dateTo]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $tableRows = [];
        $chart = [];
        $grandTotal = 0;
        $manualCaseTotal = 0;
        foreach ($rows as $r) {
            $tot = (int) $r['total_apps'];
            $grandTotal += $tot;
            $manualCaseTotal += (int) ($r['manual_case_count'] ?? 0);
            $tableRows[] = [
                (string) $r['category_name'],
                (string) $r['primary_group'],
                $tot,
                (int) ($r['on_behalf_count'] ?? 0),
                (int) ($r['pass_count'] ?? 0),
                (int) ($r['rejected_count'] ?? 0),
                (int) ($r['manual_case_count'] ?? 0),
            ];
            $chart[] = ['label' => (string) $r['category_name'], 'value' => $tot];
        }

        return [
            'report_type' => 'CATEGORY_DISTRIBUTION',
            'title'       => self::REPORT_TYPES['CATEGORY_DISTRIBUTION'],
            'date_from'   => $dateFrom,
            'date_to'     => $dateTo,
            'summary'     => [
                ['label' => 'Total Applications', 'value' => $grandTotal],
                ['label' => 'Categories Tracked', 'value' => count($rows)],
                ['label' => 'Manual Case Records', 'value' => $manualCaseTotal],
            ],
            'columns' => ['Category', 'Group', 'Applications', 'On-Behalf', 'Passes Generated', 'Rejected', 'Manual Case Records'],
            'rows'    => $tableRows,
            'chart'   => $chart,
        ];
    }

    private function buildEntryExitReport(string $dateFrom, string $dateTo, int $gateId): array
    {
        $pdo = $this->db->pdo();
        [$utcFrom, $utcToExcl] = $this->utcRangeFromLocalDates($dateFrom, $dateTo);

        $where = ['cm.entry_at >= :df', 'cm.entry_at < :dt'];
        $params = [':df' => $utcFrom, ':dt' => $utcToExcl];
        if ($gateId > 0) {
            $where[] = '(cm.entry_gate_id = :gid OR cm.exit_gate_id = :gid2)';
            $params[':gid'] = $gateId;
            $params[':gid2'] = $gateId;
        }

        $sql = 'SELECT cm.entry_at, cm.exit_at, cm.movement_status, cg.gate_name AS entry_gate_name
                FROM campus_movements cm
                JOIN campus_gates cg ON cg.gate_id = cm.entry_gate_id
                WHERE ' . implode(' AND ', $where) . '
                ORDER BY cm.entry_at ASC';
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $byDate = [];
        $totalIn = 0;
        $totalExited = 0;
        $totalManual = 0;
        $totalStillIn = 0;
        $durMinutesSum = 0;
        $durCount = 0;

        foreach ($rows as $r) {
            $inTs = strtotime((string) $r['entry_at']) ?: time();
            $day = date('Y-m-d', $inTs);
            if (!isset($byDate[$day])) {
                $byDate[$day] = ['date' => $day, 'in' => 0, 'exited' => 0, 'manual' => 0, 'inside' => 0, 'dur_sum' => 0, 'dur_cnt' => 0];
            }
            $byDate[$day]['in']++;
            $totalIn++;

            $st = (string) $r['movement_status'];
            if ($st === 'EXITED') {
                $byDate[$day]['exited']++;
                $totalExited++;
                $outTs = !empty($r['exit_at']) ? strtotime((string) $r['exit_at']) : false;
                if ($outTs !== false && $outTs >= $inTs) {
                    $mins = intdiv($outTs - $inTs, 60);
                    $byDate[$day]['dur_sum'] += $mins;
                    $byDate[$day]['dur_cnt']++;
                    $durMinutesSum += $mins;
                    $durCount++;
                }
            } elseif ($st === 'MANUALLY_CLOSED') {
                $byDate[$day]['manual']++;
                $totalManual++;
            } else {
                $byDate[$day]['inside']++;
                $totalStillIn++;
            }
        }

        ksort($byDate);
        $tableRows = [];
        $chart = [];
        foreach ($byDate as $b) {
            $avgStr = $b['dur_cnt'] > 0 ? (round($b['dur_sum'] / $b['dur_cnt']) . ' min') : '—';
            $tableRows[] = [$b['date'], $b['in'], $b['exited'], $b['manual'], $b['inside'], $avgStr];
            $chart[] = ['label' => substr($b['date'], 5), 'value' => $b['in']];
        }
        $overallAvg = $durCount > 0 ? (round($durMinutesSum / $durCount) . ' min') : '0 min';

        return [
            'report_type' => 'ENTRY_EXIT_SUMMARY',
            'title'       => self::REPORT_TYPES['ENTRY_EXIT_SUMMARY'],
            'date_from'   => $dateFrom,
            'date_to'     => $dateTo,
            'summary'     => [
                ['label' => 'Confirmed IN', 'value' => $totalIn],
                ['label' => 'Normal Gate EXITED', 'value' => $totalExited],
                ['label' => 'Admin Manually Closed', 'value' => $totalManual],
                ['label' => 'Still Inside (No OUT)', 'value' => $totalStillIn],
                ['label' => 'Avg Valid Stay Duration', 'value' => $overallAvg],
            ],
            'columns' => ['Date', 'Confirmed IN', 'Gate EXITED', 'Admin Corrected', 'Still Inside', 'Avg Valid Stay'],
            'rows'    => $tableRows,
            'chart'   => $chart,
        ];
    }

    private function buildPoliceActivityReport(string $dateFrom, string $dateTo, int $gateId, string $officerId): array
    {
        $pdo = $this->db->pdo();
        [$utcFrom, $utcToExcl] = $this->utcRangeFromLocalDates($dateFrom, $dateTo);

        $where = ['sl.scanned_at >= :df', 'sl.scanned_at < :dt'];
        $params = [':df' => $utcFrom, ':dt' => $utcToExcl];
        if ($gateId > 0) {
            $where[] = 'sl.gate_id = :gid';
            $params[':gid'] = $gateId;
        }
        if ($officerId !== '') {
            $where[] = 'sl.officer_user_id = ' . $this->db->castUuid(':oid');
            $params[':oid'] = $officerId;
        }

        $sql = "SELECT u.user_id, u.full_name, u.login_identifier,
                       pp.rank_title, pp.station_or_unit,
                       COUNT(sl.scan_id) AS total_scans,
                       SUM(CASE WHEN sl.attempted_action = 'ENTRY_IN' AND sl.scan_outcome = 'SUCCESS' THEN 1 ELSE 0 END) AS entries_in,
                       SUM(CASE WHEN sl.attempted_action = 'EXIT_OUT' AND sl.scan_outcome = 'SUCCESS' THEN 1 ELSE 0 END) AS exits_out,
                       SUM(CASE WHEN sl.scan_outcome = 'FAILED' THEN 1 ELSE 0 END) AS failed_scans
                FROM users u
                JOIN police_profiles pp ON pp.user_id = u.user_id
                LEFT JOIN scan_logs sl ON sl.officer_user_id = u.user_id AND " . implode(' AND ', $where) . "
                GROUP BY u.user_id, u.full_name, u.login_identifier, pp.rank_title, pp.station_or_unit
                ORDER BY total_scans DESC, u.full_name ASC";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $tableRows = [];
        $chart = [];
        $totScans = 0;
        $totFailed = 0;
        foreach ($rows as $r) {
            $sc = (int) ($r['total_scans'] ?? 0);
            $fl = (int) ($r['failed_scans'] ?? 0);
            $totScans += $sc;
            $totFailed += $fl;
            $tableRows[] = [
                (string) $r['login_identifier'],
                (string) $r['full_name'] . ' (' . (string) $r['rank_title'] . ')',
                (string) $r['station_or_unit'],
                $sc,
                (int) ($r['entries_in'] ?? 0),
                (int) ($r['exits_out'] ?? 0),
                $fl,
            ];
            if ($sc > 0) {
                $chart[] = ['label' => (string) $r['login_identifier'], 'value' => $sc];
            }
        }

        return [
            'report_type' => 'POLICE_ACTIVITY',
            'title'       => self::REPORT_TYPES['POLICE_ACTIVITY'],
            'date_from'   => $dateFrom,
            'date_to'     => $dateTo,
            'summary'     => [
                ['label' => 'Police Officers Listed', 'value' => count($rows)],
                ['label' => 'Total Scans Recorded', 'value' => $totScans],
                ['label' => 'Rejected / Failed Scans', 'value' => $totFailed],
            ],
            'columns' => ['Badge ID', 'Officer Name & Rank', 'Station / Unit', 'Total Scans', 'Entries (IN)', 'Exits (OUT)', 'Failed / Rejected'],
            'rows'    => $tableRows,
            'chart'   => $chart,
        ];
    }

    private function buildFailedScansReport(string $dateFrom, string $dateTo, int $gateId, string $officerId): array
    {
        $pdo = $this->db->pdo();
        [$utcFrom, $utcToExcl] = $this->utcRangeFromLocalDates($dateFrom, $dateTo);

        $where = ["sl.scan_outcome = 'FAILED'", 'sl.scanned_at >= :df', 'sl.scanned_at < :dt'];
        $params = [':df' => $utcFrom, ':dt' => $utcToExcl];
        if ($gateId > 0) {
            $where[] = 'sl.gate_id = :gid';
            $params[':gid'] = $gateId;
        }
        if ($officerId !== '') {
            $where[] = 'sl.officer_user_id = ' . $this->db->castUuid(':oid');
            $params[':oid'] = $officerId;
        }

        $sql = 'SELECT sl.scanned_at, sl.failure_reason_code, sl.failure_detail, sl.attempted_action,
                       sl.scan_input_mode, cg.gate_name, u.login_identifier AS officer_badge,
                       vp.pass_number, holder.full_name AS visitor_name
                FROM scan_logs sl
                JOIN campus_gates cg ON cg.gate_id = sl.gate_id
                JOIN users u ON u.user_id = sl.officer_user_id
                LEFT JOIN visitor_passes vp ON vp.pass_id = sl.pass_id
                LEFT JOIN visitor_persons holder ON holder.person_id = vp.pass_holder_person_id
                WHERE ' . implode(' AND ', $where) . '
                ORDER BY sl.scanned_at DESC
                LIMIT 250';
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $byCode = [];
        $tableRows = [];
        foreach ($rows as $r) {
            $code = (string) ($r['failure_reason_code'] ?? 'UNKNOWN');
            $byCode[$code] = ($byCode[$code] ?? 0) + 1;
            $tableRows[] = [
                (string) $r['scanned_at'],
                (string) $r['officer_badge'],
                (string) $r['gate_name'],
                (string) ($r['pass_number'] ?? 'INVALID_QR'),
                (string) ($r['visitor_name'] ?? '—'),
                $code,
                (string) ($r['failure_detail'] ?? ''),
            ];
        }

        arsort($byCode);
        $chart = [];
        foreach ($byCode as $code => $cnt) {
            $chart[] = ['label' => $code, 'value' => $cnt];
        }

        return [
            'report_type' => 'FAILED_SCANS',
            'title'       => self::REPORT_TYPES['FAILED_SCANS'],
            'date_from'   => $dateFrom,
            'date_to'     => $dateTo,
            'summary'     => [
                ['label' => 'Total Failed Scans', 'value' => count($rows)],
                ['label' => 'Distinct Failure Codes', 'value' => count($byCode)],
                ['label' => 'Top Reason', 'value' => $chart[0]['label'] ?? 'None'],
            ],
            'columns' => ['Timestamp (UTC)', 'Officer Badge', 'Gate', 'Pass No', 'Visitor', 'Reason Code', 'Failure Detail'],
            'rows'    => $tableRows,
            'chart'   => $chart,
        ];
    }

    private function buildOccupancyReport(string $dateFrom, string $dateTo, int $gateId): array
    {
        $pdo = $this->db->pdo();
        $whereLive = ["cm.exit_at IS NULL", "cm.movement_status = 'INSIDE'"];
        $paramsLive = [];
        if ($gateId > 0) {
            $whereLive[] = 'cm.entry_gate_id = :gid';
            $paramsLive[':gid'] = $gateId;
        }
        $stmtLive = $pdo->prepare(
            'SELECT cm.entry_at, cm.movement_status, vp.pass_number, vp.valid_until_date, vp.valid_until_time,
                    vc.display_name AS category_name, holder.full_name AS visitor_name,
                    cg.gate_name AS entry_gate_name, u.login_identifier AS entry_officer_badge
             FROM campus_movements cm
             JOIN visitor_passes vp ON vp.pass_id = cm.pass_id
             JOIN visitor_applications va ON va.application_id = cm.application_id
             JOIN visitor_categories vc ON vc.category_id = va.category_id
             JOIN visitor_persons holder ON holder.person_id = cm.pass_holder_person_id
             JOIN campus_gates cg ON cg.gate_id = cm.entry_gate_id
             JOIN users u ON u.user_id = cm.entry_officer_user_id
             WHERE ' . implode(' AND ', $whereLive) . '
             ORDER BY cm.entry_at ASC'
        );
        $stmtLive->execute($paramsLive);
        $insideRows = $stmtLive->fetchAll(PDO::FETCH_ASSOC);

        [$utcFrom, $utcToExcl] = $this->utcRangeFromLocalDates($dateFrom, $dateTo);
        $stmtCorr = $pdo->prepare(
            'SELECT COUNT(*) FROM occupancy_corrections WHERE corrected_at >= :df AND corrected_at < :dt'
        );
        $stmtCorr->execute([':df' => $utcFrom, ':dt' => $utcToExcl]);
        $correctionsCount = (int) $stmtCorr->fetchColumn();

        $today = date('Y-m-d');
        $nowTs = time();
        $grace = max(0, $this->settings->getInt('campus.overstay_alert_minutes', 30));

        $overstays = 0;
        $byCat = [];
        $tableRows = [];
        foreach ($insideRows as $r) {
            $entryTs = strtotime((string) $r['entry_at']) ?: $nowTs;
            $mins = max(0, intdiv($nowTs - $entryTs, 60));
            $validEndDt = strtotime((string) $r['valid_until_date'] . ' ' . (string) $r['valid_until_time']) ?: $nowTs;
            $isOverstay = ($today > (string) $r['valid_until_date']) || ($nowTs > ($validEndDt + ($grace * 60)));
            if ($isOverstay) {
                $overstays++;
            }
            $cat = (string) $r['category_name'];
            $byCat[$cat] = ($byCat[$cat] ?? 0) + 1;

            $tableRows[] = [
                (string) $r['pass_number'],
                (string) $r['visitor_name'],
                $cat,
                (string) $r['entry_gate_name'],
                (string) $r['entry_officer_badge'],
                (string) $r['entry_at'],
                $mins . ' min',
                $isOverstay ? 'OVERSTAY (Missing OUT)' : 'INSIDE (Normal)',
            ];
        }

        $chart = [];
        foreach ($byCat as $cat => $cnt) {
            $chart[] = ['label' => $cat, 'value' => $cnt];
        }

        return [
            'report_type' => 'CAMPUS_OCCUPANCY',
            'title'       => self::REPORT_TYPES['CAMPUS_OCCUPANCY'],
            'date_from'   => $dateFrom,
            'date_to'     => $dateTo,
            'summary'     => [
                ['label' => 'Currently Inside Campus', 'value' => count($insideRows)],
                ['label' => 'Overstay / Missing-OUT Flags', 'value' => $overstays],
                ['label' => 'Audited Manual Closures (Range)', 'value' => $correctionsCount],
            ],
            'columns' => ['Pass No', 'Visitor Name', 'Category', 'Entry Gate', 'Officer Badge', 'Entered At (UTC)', 'Elapsed', 'Occupancy Flag'],
            'rows'    => $tableRows,
            'chart'   => $chart,
        ];
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function validateBoundedRange(string $rawFrom, string $rawTo): array
    {
        $from = $this->validateDate($rawFrom, 'Date From');
        $to = $this->validateDate($rawTo, 'Date To');
        if ($from > $to) {
            throw new InvalidArgumentException('Date From cannot be later than Date To.');
        }
        $d1 = new \DateTimeImmutable($from);
        $d2 = new \DateTimeImmutable($to);
        if ((int) $d1->diff($d2)->days > 366) {
            throw new InvalidArgumentException('Report date range cannot exceed 366 days.');
        }
        return [$from, $to];
    }

    private function validateDate(string $val, string $label): string
    {
        $clean = trim($val);
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $clean, $m)
            || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])
        ) {
            throw new InvalidArgumentException("{$label} must be a valid YYYY-MM-DD date.");
        }
        return $clean;
    }

    /**
     * Converts inclusive local YYYY-MM-DD bounds to [UTC start, UTC exclusive end].
     *
     * @return array{0: string, 1: string}
     */
    private function utcRangeFromLocalDates(string $dateFrom, string $dateTo): array
    {
        $utcTz = new \DateTimeZone('UTC');
        $start = (new \DateTimeImmutable($dateFrom . ' 00:00:00'))->setTimezone($utcTz)->format('Y-m-d H:i:sP');
        $endExcl = (new \DateTimeImmutable($dateTo . ' 00:00:00'))->modify('+1 day')->setTimezone($utcTz)->format('Y-m-d H:i:sP');
        return [$start, $endExcl];
    }

    private function isValidUuid(string $val): bool
    {
        return (bool) preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $val);
    }
}
