<?php
declare(strict_types=1);

use Cvms\Admin\AdminAnalyticsService;
use Cvms\Admin\AuditLogQueryService;
use Cvms\Admin\DocumentGovernanceService;
use Cvms\Admin\StaffApprovalService;
use Cvms\Admin\SuperAdminService;
use Cvms\Admin\SystemSettingsService;
use Cvms\Admin\VisitorApprovalService;
use Cvms\Auth\AuthMiddleware;
use Cvms\Auth\AuthService;
use Cvms\Auth\PasswordResetService;
use Cvms\Auth\RbacService;
use Cvms\Auth\SessionManager;
use Cvms\Core\AuditLogger;
use Cvms\Core\Database;
use Cvms\Core\DocumentVault;
use Cvms\Core\PasswordHasher;
use Cvms\Core\RateLimiter;
use Cvms\Core\Security;
use Cvms\Core\SettingsRepository;
use Cvms\Gate\GateScanService;
use Cvms\Gate\ScanHistoryService;
use Cvms\Integration\ManualCaseService;
use Cvms\Notification\NotificationService;
use Cvms\Notification\NotificationTransportInterface;
use Cvms\Ocr\AadhaarPrivacyParser;
use Cvms\Ocr\OcrEngineInterface;
use Cvms\Ocr\TesseractCliOcrAdapter;
use Cvms\Ocr\VisitorDocumentService;
use Cvms\Pass\PassGenerationHandoff;
use Cvms\Pass\PassGenerationService;
use Cvms\Pass\PassPdfRenderer;
use Cvms\Pass\QrMatrixEncoder;
use Cvms\Pass\QrTokenService;
use Cvms\Staff\EmployeeRegistrationService;
use Cvms\Staff\PoliceRegistrationService;
use Cvms\Visitor\ApplicationTrackingService;
use Cvms\Visitor\VisitorCatalogRepository;
use Cvms\Visitor\VisitorRegistrationService;

spl_autoload_register(static function (string $class): void {
    $prefix = 'Cvms\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $rel = str_replace('\\', DIRECTORY_SEPARATOR, substr($class, strlen($prefix)));
    $file = __DIR__ . DIRECTORY_SEPARATOR . $rel . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});

if (PHP_SAPI !== 'cli') {
    Security::sendSecurityHeaders();
}

/**
 * Builds and caches the application service container.
 * Accepts optional injected DB / integration / OCR doubles for isolated automated testing.
 */
function cvms_container(
    ?Database $overrideDb = null,
    bool $cliMode = false,
    mixed $_unusedCaseOverride = null,
    ?OcrEngineInterface $overrideOcrEngine = null,
    ?NotificationTransportInterface $overrideNotifyTransport = null
): array {
    static $cached = null;
    $hasOverrides = $overrideDb !== null
        || $overrideOcrEngine !== null
        || $overrideNotifyTransport !== null;
    if (!$hasOverrides && $cached !== null) {
        return $cached;
    }

    $config = require dirname(__DIR__) . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'app.php';
    date_default_timezone_set((string) ($config['app']['timezone'] ?? 'UTC'));

    $logsDir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'logs';
    if (!is_dir($logsDir)) {
        @mkdir($logsDir, 0770, true);
    }
    if (is_dir($logsDir)) {
        @ini_set('log_errors', '1');
        @ini_set('error_log', $logsDir . DIRECTORY_SEPARATOR . 'php_errors.log');
    }
    if (PHP_SAPI !== 'cli' && empty($config['app']['debug'])) {
        @ini_set('display_errors', '0');
        @ini_set('display_startup_errors', '0');
    }

    $db = $overrideDb ?? Database::connect($config['db']);
    $settings = new SettingsRepository($db);
    $hasher = new PasswordHasher();
    $rateLimiter = new RateLimiter($db);
    $audit = new AuditLogger($db);
    $sessions = new SessionManager($db, $settings, $config['session'], $cliMode || PHP_SAPI === 'cli');
    $rbac = new RbacService($db);
    $auth = new AuthService($db, $hasher, $sessions, $rbac, $rateLimiter, $audit, $settings);
    $middleware = new AuthMiddleware($sessions, $rbac, $audit);
    $notifications = new NotificationService($db, $settings, $config['notifications'] ?? [], $overrideNotifyTransport);
    $pwReset = new PasswordResetService($db, $hasher, $sessions, $rateLimiter, $audit, $settings, $notifications);

    $maxUploadMb = max(1, min(20, $settings->getInt('doc.max_upload_size_mb', max(1, (int) round(((int) $config['vault']['max_auth_doc_bytes']) / 1048576)))));
    $maxUploadBytes = $maxUploadMb * 1048576;
    $safeMimeWhitelist = (array) $config['vault']['allowed_mimes'];
    $decodedMimes = json_decode($settings->getString('doc.allowed_mime_types', '["image/jpeg","image/png","application/pdf"]'), true);
    $effectiveMimes = is_array($decodedMimes) ? array_values(array_intersect($decodedMimes, $safeMimeWhitelist)) : $safeMimeWhitelist;
    if ($effectiveMimes === []) {
        $effectiveMimes = $safeMimeWhitelist;
    }

    $vault = new DocumentVault(
        $db,
        (string) $config['vault']['root_path'],
        $maxUploadBytes,
        $effectiveMimes,
        (string) ($config['vault']['staging_path'] ?? '') ?: null
    );

    $policeReg = new PoliceRegistrationService($db, $hasher, $vault, $audit);
    $empReg = new EmployeeRegistrationService($db, $hasher, $vault, $audit);
    $staffApprovals = new StaffApprovalService($db, $rbac, $sessions, $audit, $notifications);
    $superAdmin = new SuperAdminService($db, $hasher, $rbac, $sessions, $audit);

    // Phase 5 & Phase 6: Visitor Registration, M-24 Manual Case Handling, OCR, M-26 QR, M-27 Notifications, M-6 Pass Generation, M-7 Tracking, M-14 Admin Review
    $manualCase = new ManualCaseService($db, $settings, $audit);
    $aadhaarParser = new AadhaarPrivacyParser();
    $ocrEngine = $overrideOcrEngine ?? new TesseractCliOcrAdapter($db, $settings, $aadhaarParser, $config['ocr']);
    $visitorDocs = new VisitorDocumentService($db, $vault, $ocrEngine, $aadhaarParser, $rateLimiter, $settings);

    $qrTokens = new QrTokenService($config['qr']);
    $qrEncoder = new QrMatrixEncoder();
    $pdfRenderer = new PassPdfRenderer($qrEncoder);
    $passService = new PassGenerationService($db, $settings, $qrTokens, $qrEncoder, $pdfRenderer, $audit);

    $passHandoff = new PassGenerationHandoff();
    $visitorCatalog = new VisitorCatalogRepository($db);
    $visitorReg = new VisitorRegistrationService(
        $db,
        $visitorCatalog,
        $manualCase,
        $visitorDocs,
        $aadhaarParser,
        $passHandoff,
        $settings,
        $audit,
        $passService,
        $notifications
    );
    $appTracking = new ApplicationTrackingService($db, $rateLimiter, $passService);
    $visitorApprovals = new VisitorApprovalService(
        $db,
        $settings,
        $passService,
        $manualCase,
        $notifications,
        $audit
    );

    // Phase 7: Police QR Scanning (M-9), Entry/Exit (M-10/M-11), Scan History (M-12), Occupancy (M-15/M-16)
    $gateScan = new GateScanService($db, $qrTokens, $passService, $settings, $audit);
    $scanHistory = new ScanHistoryService($db, $settings, $audit);

    // Phase 8: Complete Admin Modules (M-13 Dashboard/Analytics, M-17 Docs, M-20 Reports, M-21 Audit, M-22 Settings)
    $adminAnalytics = new AdminAnalyticsService($db, $settings, $audit);
    $docGovernance = new DocumentGovernanceService($db, $vault, $settings, $audit);
    $auditQuery = new AuditLogQueryService($db, $audit);
    $systemSettings = new SystemSettingsService($db, $rbac, $audit);

    $container = [
        'config'           => $config,
        'db'               => $db,
        'settings'         => $settings,
        'hasher'           => $hasher,
        'rateLimiter'      => $rateLimiter,
        'audit'            => $audit,
        'sessions'         => $sessions,
        'rbac'             => $rbac,
        'auth'             => $auth,
        'middleware'       => $middleware,
        'passwordReset'    => $pwReset,
        'vault'            => $vault,
        'policeReg'        => $policeReg,
        'empReg'           => $empReg,
        'staffApprovals'   => $staffApprovals,
        'superAdmin'       => $superAdmin,
        'manualCase'       => $manualCase,
        'aadhaarParser'    => $aadhaarParser,
        'visitorDocs'      => $visitorDocs,
        'qrTokens'         => $qrTokens,
        'qrEncoder'        => $qrEncoder,
        'pdfRenderer'      => $pdfRenderer,
        'notifications'    => $notifications,
        'passService'      => $passService,
        'passHandoff'      => $passHandoff,
        'visitorCatalog'   => $visitorCatalog,
        'visitorReg'       => $visitorReg,
        'appTracking'      => $appTracking,
        'visitorApprovals' => $visitorApprovals,
        'gateScan'         => $gateScan,
        'scanHistory'      => $scanHistory,
        'adminAnalytics'   => $adminAnalytics,
        'docGovernance'    => $docGovernance,
        'auditQuery'       => $auditQuery,
        'systemSettings'   => $systemSettings,
    ];

    if (!$hasOverrides) {
        $cached = $container;
    }
    return $container;
}
