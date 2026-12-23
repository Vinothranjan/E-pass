<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';

use Cvms\Admin\AdminAnalyticsService;
use Cvms\Auth\AuthException;
use Cvms\Auth\RbacService;
use Cvms\Core\Security;
use Cvms\Core\View;

try {
    $c = cvms_container();
    $base = Security::baseUrl($c['config']);

    $exportScope = strtolower(trim((string) ($_GET['scope'] ?? 'report')));

    if ($exportScope === 'audit') {
        $user = $c['middleware']->requireAccess(
            [RbacService::ROLE_SUPER_ADMIN, RbacService::ROLE_ADMIN],
            'admin.audit.view'
        );
        if (!$c['rbac']->hasPermission($user, 'admin.reports.export')) {
            throw new AuthException('Report export permission is required.', 403);
        }

        $filters = [
            'event_category'     => trim((string) ($_GET['event_category'] ?? '')),
            'actor_role_code'    => trim((string) ($_GET['actor_role_code'] ?? '')),
            'outcome'            => trim((string) ($_GET['outcome'] ?? '')),
            'target_entity_type' => trim((string) ($_GET['target_entity_type'] ?? '')),
            'date_from'          => trim((string) ($_GET['date_from'] ?? '')),
            'date_to'            => trim((string) ($_GET['date_to'] ?? '')),
            'q'                  => trim((string) ($_GET['q'] ?? '')),
            'limit'              => 300,
        ];
        $rows = $c['auditQuery']->queryAuditLogs($filters);
        $c['auditQuery']->logAuditExport($user, $filters, count($rows));

        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="cvms-audit-logs-' . date('Ymd-His') . '.csv"');
        header('Cache-Control: no-store, private');

        $out = fopen('php://output', 'wb');
        fputcsv($out, ['Audit ID', 'Occurred At (UTC)', 'Actor Role', 'Actor Identifier', 'Category', 'Action Type', 'Target Type', 'Target ID', 'Outcome', 'Reason', 'Client IP']);
        foreach ($rows as $r) {
            fputcsv($out, array_map([AdminAnalyticsService::class, 'sanitizeCsvCell'], [
                $r['audit_id'],
                $r['occurred_at'],
                $r['actor_role_code'],
                $r['actor_identifier_snapshot'] ?? '',
                $r['event_category'],
                $r['action_type'],
                $r['target_entity_type'],
                $r['target_entity_id'],
                $r['outcome'],
                $r['reason'] ?? '',
                $r['ip_address'] ?? '',
            ]));
        }
        fclose($out);
        exit;
    }

    $user = $c['middleware']->requireAccess(
        [RbacService::ROLE_SUPER_ADMIN, RbacService::ROLE_ADMIN],
        'admin.reports.export'
    );

    $reportType = strtoupper(trim((string) ($_GET['report_type'] ?? 'DAILY_VISITORS')));
    $filters = [
        'date_from'       => (string) ($_GET['date_from'] ?? date('Y-m-d', strtotime('-29 days'))),
        'date_to'         => (string) ($_GET['date_to'] ?? date('Y-m-d')),
        'gate_id'         => (int) ($_GET['gate_id'] ?? 0),
        'category_code'   => (string) ($_GET['category_code'] ?? ''),
        'officer_user_id' => (string) ($_GET['officer_user_id'] ?? ''),
    ];

    $report = $c['adminAnalytics']->generateReport($reportType, $filters);
    $c['adminAnalytics']->logReportExport($user, $reportType, $filters, count($report['rows']));

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="cvms-' . strtolower($reportType) . '-' . date('Ymd-His') . '.csv"');
    header('Cache-Control: no-store, private');

    $out = fopen('php://output', 'wb');
    fputcsv($out, array_map([AdminAnalyticsService::class, 'sanitizeCsvCell'], $report['columns']));
    foreach ($report['rows'] as $row) {
        fputcsv($out, array_map([AdminAnalyticsService::class, 'sanitizeCsvCell'], $row));
    }
    fclose($out);
    exit;
} catch (AuthException $ae) {
    $base = isset($c['config']) ? Security::baseUrl($c['config']) : '..';
    View::renderAccessDenied($ae, $base . '/admin/login.php', $base . '/index.php');
} catch (Throwable $e) {
    http_response_code(400);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Export failed: ' . $e->getMessage();
}
