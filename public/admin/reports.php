<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';

use Cvms\Admin\AdminAnalyticsService;
use Cvms\Auth\AuthException;
use Cvms\Auth\RbacService;
use Cvms\Core\Csrf;
use Cvms\Core\Layout;
use Cvms\Core\Security;
use Cvms\Core\View;

try {
    $c = cvms_container();
    $base = Security::baseUrl($c['config']);

    $user = $c['middleware']->requireAccess(
        [RbacService::ROLE_SUPER_ADMIN, RbacService::ROLE_ADMIN],
        'admin.reports.export'
    );

    $reportType = strtoupper(trim((string) ($_GET['report_type'] ?? 'DAILY_VISITORS')));
    if (!isset(AdminAnalyticsService::REPORT_TYPES[$reportType])) {
        $reportType = 'DAILY_VISITORS';
    }

    $filters = [
        'date_from'       => trim((string) ($_GET['date_from'] ?? date('Y-m-d', strtotime('-29 days')))),
        'date_to'         => trim((string) ($_GET['date_to'] ?? date('Y-m-d'))),
        'gate_id'         => (int) ($_GET['gate_id'] ?? 0),
        'category_code'   => trim((string) ($_GET['category_code'] ?? '')),
        'officer_user_id' => trim((string) ($_GET['officer_user_id'] ?? '')),
    ];

    $errorMsg = null;
    $report = null;
    try {
        $report = $c['adminAnalytics']->generateReport($reportType, $filters);
    } catch (InvalidArgumentException $ie) {
        $errorMsg = $ie->getMessage();
    }

    $categories = $c['visitorApprovals']->listCategoriesForFilter();
    $gates = $c['scanHistory']->listActiveGates();
    $officers = $c['scanHistory']->listPoliceOfficersForFilter();

    $exportQuery = http_build_query([
        'scope'           => 'report',
        'report_type'     => $reportType,
        'date_from'       => $filters['date_from'],
        'date_to'         => $filters['date_to'],
        'gate_id'         => $filters['gate_id'],
        'category_code'   => $filters['category_code'],
        'officer_user_id' => $filters['officer_user_id'],
    ]);

    $chartJson = json_encode($report['chart'] ?? [], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

    Layout::renderHead('Reports & Analytics (M-20)', $base . '/assets');
    Layout::renderAdminShellStart($user, $base, 'reports', Csrf::inputField());
?>
<div id="admin-reports-app" data-report-chart="<?= Security::escape($chartJson) ?>">
  <div style="display:flex; justify-content:space-between; align-items:flex-end; flex-wrap:wrap; gap:var(--space-4); margin-bottom: var(--space-5);">
    <div>
      <h1 style="margin:0; font-size: var(--text-h1);">Reports &amp; Analytics (M-20)</h1>
      <p style="margin:4px 0 0; color:var(--color-slate-600); font-size:var(--text-sm);">
        Operational analytics derived from actual PostgreSQL visitor, movement, occupancy, and scan records.
      </p>
    </div>
    <div class="no-print" style="display:flex; gap:8px; flex-wrap:wrap;">
      <button type="button" id="btn-print-report" class="cvms-btn cvms-btn--secondary cvms-btn--sm">Print / Save PDF</button>
      <a href="<?= Security::escape($base . '/admin/report-export.php?' . $exportQuery) ?>" class="cvms-btn cvms-btn--primary cvms-btn--sm">Export CSV (Audited)</a>
    </div>
  </div>

  <?php if ($errorMsg !== null): ?>
    <div class="cvms-alert cvms-alert--danger" style="margin-bottom: var(--space-4);"><?= Security::escape($errorMsg) ?></div>
  <?php endif; ?>

  <section class="cvms-card no-print" style="margin-bottom: var(--space-5);">
    <form method="get" action="" class="grid-3" style="align-items:flex-end;">
      <div class="cvms-field">
        <label class="cvms-label" for="report_type">Report Suite</label>
        <select class="cvms-select" id="report_type" name="report_type">
          <?php foreach (AdminAnalyticsService::REPORT_TYPES as $rk => $rlbl): ?>
            <option value="<?= Security::escape($rk) ?>" <?= $reportType === $rk ? 'selected' : '' ?>><?= Security::escape($rlbl) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="cvms-field">
        <label class="cvms-label" for="date_from">Date From</label>
        <input class="cvms-input" type="date" id="date_from" name="date_from" value="<?= Security::escape($filters['date_from']) ?>">
      </div>
      <div class="cvms-field">
        <label class="cvms-label" for="date_to">Date To</label>
        <input class="cvms-input" type="date" id="date_to" name="date_to" value="<?= Security::escape($filters['date_to']) ?>">
      </div>
      <div class="cvms-field">
        <label class="cvms-label" for="category_code">Visitor Category (Visitor Reports)</label>
        <select class="cvms-select" id="category_code" name="category_code">
          <option value="">All Categories</option>
          <?php foreach ($categories as $cat): ?>
            <option value="<?= Security::escape((string) $cat['category_code']) ?>" <?= $filters['category_code'] === $cat['category_code'] ? 'selected' : '' ?>>
              <?= Security::escape((string) $cat['display_name']) ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="cvms-field">
        <label class="cvms-label" for="gate_id">Campus Gate (Gate / Scan Reports)</label>
        <select class="cvms-select" id="gate_id" name="gate_id">
          <option value="0">All Gates</option>
          <?php foreach ($gates as $g): ?>
            <option value="<?= (int) $g['gate_id'] ?>" <?= $filters['gate_id'] === (int) $g['gate_id'] ? 'selected' : '' ?>>
              <?= Security::escape((string) $g['gate_name']) ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="cvms-field">
        <label class="cvms-label" for="officer_user_id">Police Officer (Activity / Failed Scans)</label>
        <select class="cvms-select" id="officer_user_id" name="officer_user_id">
          <option value="">All Officers</option>
          <?php foreach ($officers as $of): ?>
            <option value="<?= Security::escape((string) $of['user_id']) ?>" <?= $filters['officer_user_id'] === $of['user_id'] ? 'selected' : '' ?>>
              <?= Security::escape($of['full_name'] . ' (' . $of['service_badge_number'] . ')') ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>
      <div style="display:flex; gap:8px;">
        <button type="submit" class="cvms-btn cvms-btn--primary">Generate Report</button>
        <a href="<?= Security::escape($base . '/admin/reports.php') ?>" class="cvms-btn cvms-btn--secondary">Reset</a>
      </div>
    </form>
  </section>

  <?php if ($report !== null): ?>
    <div class="grid-4" style="margin-bottom: var(--space-5);">
      <?php foreach ($report['summary'] as $s): ?>
        <div class="kpi-card">
          <div class="meta-label"><?= Security::escape((string) $s['label']) ?></div>
          <div class="kpi-card__value"><?= Security::escape((string) $s['value']) ?></div>
        </div>
      <?php endforeach; ?>
    </div>

    <section class="cvms-card" style="margin-bottom: var(--space-5);">
      <div class="cvms-card__header">
        <div>
          <h2 class="cvms-card__title"><?= Security::escape((string) $report['title']) ?> — Visualization</h2>
          <p class="cvms-card__subtitle">Range: <span class="mono"><?= Security::escape($report['date_from']) ?></span> to <span class="mono"><?= Security::escape($report['date_to']) ?></span></p>
        </div>
        <span class="cvms-badge cvms-badge--neutral"><?= count($report['rows']) ?> Rows</span>
      </div>
      <div class="admin-chart-box">
        <canvas id="chart-report-bar" width="960" height="240" aria-label="Analytical report chart"></canvas>
      </div>
    </section>

    <section class="cvms-card">
      <div class="cvms-card__header">
        <h2 class="cvms-card__title">Detailed Report Table</h2>
        <span class="cvms-hint">Generated: <span class="mono"><?= Security::escape(date('Y-m-d H:i:s')) ?></span> by <?= Security::escape((string) $user['login_identifier']) ?></span>
      </div>
      <?php if ($report['rows'] === []): ?>
        <div class="cvms-empty">
          <h4>No Records Match Filters</h4>
          <p style="margin:0;">Adjust the date range or filter parameters above to inspect records.</p>
        </div>
      <?php else: ?>
        <div class="cvms-table-wrap">
          <table class="cvms-table">
            <thead>
              <tr>
                <?php foreach ($report['columns'] as $col): ?>
                  <th><?= Security::escape((string) $col) ?></th>
                <?php endforeach; ?>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($report['rows'] as $row): ?>
                <tr>
                  <?php foreach ($row as $idx => $cell): ?>
                    <td class="<?= $idx === 0 || is_int($cell) ? 'mono' : '' ?>"><?= Security::escape((string) $cell) ?></td>
                  <?php endforeach; ?>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      <?php endif; ?>
    </section>
  <?php endif; ?>
</div>
<?php
    Layout::renderAdminShellEnd($base . '/assets');
} catch (AuthException $ae) {
    $base = isset($c['config']) ? Security::baseUrl($c['config']) : '..';
    View::renderAccessDenied($ae, $base . '/admin/login.php', $base . '/index.php');
} catch (Throwable $e) {
    $debug = isset($c['config']['app']['debug']) ? (bool) $c['config']['app']['debug'] : false;
    View::renderFatalError($e, $debug, '../index.php');
}
