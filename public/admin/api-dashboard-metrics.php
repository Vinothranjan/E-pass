<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';

use Cvms\Auth\AuthException;
use Cvms\Auth\RbacService;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');

try {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
        http_response_code(405);
        echo json_encode(['ok' => false, 'reason' => 'Method not allowed.'], JSON_THROW_ON_ERROR);
        exit;
    }

    $c = cvms_container();
    $c['middleware']->requireAccess(
        [RbacService::ROLE_SUPER_ADMIN, RbacService::ROLE_ADMIN],
        'admin.dashboard.view'
    );

    $overview = $c['adminAnalytics']->getDashboardOverview();
    $charts = $c['adminAnalytics']->getDashboardCharts();

    http_response_code(200);
    echo json_encode([
        'ok'       => true,
        'overview' => $overview,
        'charts'   => $charts,
    ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
} catch (AuthException $ae) {
    http_response_code($ae->getCode() >= 400 ? $ae->getCode() : 403);
    echo json_encode(['ok' => false, 'reason' => $ae->getMessage()], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'reason' => 'Failed to load dashboard metrics.'], JSON_THROW_ON_ERROR);
}
