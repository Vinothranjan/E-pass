<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';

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
        'admin.dashboard.view'
    );

    $ov = $c['adminAnalytics']->getDashboardOverview();
    $charts = $c['adminAnalytics']->getDashboardCharts();
    $chartsJson = json_encode($charts, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    $metricsUrl = $base . '/admin/api-dashboard-metrics.php';

    Layout::renderHead('Admin Dashboard (M-13)', $base . '/assets');
    Layout::renderAdminShellStart($user, $base, 'dashboard', Csrf::inputField());
?>
<div id="admin-dashboard-app"
     data-metrics-url="<?= Security::escape($metricsUrl) ?>"
     data-charts="<?= Security::escape($chartsJson) ?>">

  <div style="display:flex; justify-content:space-between; align-items:flex-end; flex-wrap:wrap; gap:var(--space-4); margin-bottom: var(--space-5);">
    <div>
      <h1 style="margin:0; font-size: var(--text-h1);">Admin Operational Dashboard (M-13)</h1>
      <p style="margin:4px 0 0; color:var(--color-slate-600); font-size:var(--text-sm);">
        Live database-driven campus occupancy, visitor traffic analytics, pending verification queues, and integration alerts.
      </p>
    </div>
    <div style="display:flex; align-items:center; gap:var(--space-2); flex-wrap:wrap;">
      <span id="dash-refresh-badge" class="cvms-badge cvms-badge--success">Updated: <span class="mono" id="dash-updated-at"><?= Security::escape($ov['generated_at_local']) ?></span></span>
      <button type="button" id="btn-dash-refresh" class="cvms-btn cvms-btn--secondary cvms-btn--sm">Refresh Live Metrics</button>
    </div>
  </div>

  <!-- Primary 10 Database-Driven KPIs -->
  <div class="grid-5" style="margin-bottom: var(--space-6);">
    <div class="kpi-card">
      <div class="meta-label">Total Registered Visitors</div>
      <div class="kpi-card__value" data-kpi="total_registered_visitors"><?= $ov['total_registered_visitors'] ?></div>
      <a href="<?= Security::escape($base . '/admin/visitors.php?filter=ALL') ?>" class="cvms-badge cvms-badge--neutral" style="text-decoration:none;">All Applications</a>
    </div>
    <div class="kpi-card">
      <div class="meta-label">Total Visitors Today</div>
      <div class="kpi-card__value" data-kpi="total_visitors_today"><?= $ov['total_visitors_today'] ?></div>
      <span class="cvms-badge cvms-badge--info"><?= Security::escape(date('Y-m-d')) ?></span>
    </div>
    <div class="kpi-card">
      <div class="meta-label">Currently Inside Campus</div>
      <div class="kpi-card__value" style="color:var(--color-navy-900);" data-kpi="currently_inside_campus"><?= $ov['currently_inside_campus'] ?></div>
      <a href="<?= Security::escape($base . '/admin/occupancy.php') ?>" class="cvms-badge cvms-badge--info" style="text-decoration:none;">IN without OUT (M-15)</a>
    </div>
    <div class="kpi-card">
      <div class="meta-label">Total Entries (IN)</div>
      <div class="kpi-card__value" style="color:var(--status-success-fg);" data-kpi="total_entries"><?= $ov['total_entries'] ?></div>
      <a href="<?= Security::escape($base . '/admin/scan-history.php?tab=movements') ?>" class="cvms-badge cvms-badge--success" style="text-decoration:none;">M-10 Gate Verified</a>
    </div>
    <div class="kpi-card">
      <div class="meta-label">Total Exits (OUT)</div>
      <div class="kpi-card__value" style="color:var(--status-info-fg);" data-kpi="total_exits"><?= $ov['total_exits'] ?></div>
      <span class="cvms-badge cvms-badge--neutral">Manual Closures: <span data-kpi="manual_occupancy_closures"><?= $ov['manual_occupancy_closures'] ?></span></span>
    </div>
    <div class="kpi-card">
      <div class="meta-label">Pending Admin Approvals</div>
      <div class="kpi-card__value" style="color:var(--status-warn-fg);" data-kpi="pending_applications"><?= $ov['pending_applications'] ?></div>
      <a href="<?= Security::escape($base . '/admin/visitors.php?filter=PENDING_APPROVALS') ?>" class="cvms-badge cvms-badge--warn" style="text-decoration:none;">Review Queue (M-14)</a>
    </div>
    <div class="kpi-card">
      <div class="meta-label">Approved Applications</div>
      <div class="kpi-card__value" style="color:var(--status-success-fg);" data-kpi="approved_applications"><?= $ov['approved_applications'] ?></div>
      <span class="cvms-badge cvms-badge--success">Active Passes: <span data-kpi="active_passes"><?= $ov['active_passes'] ?></span></span>
    </div>
    <div class="kpi-card">
      <div class="meta-label">Rejected Applications</div>
      <div class="kpi-card__value" style="color:var(--status-danger-fg);" data-kpi="rejected_applications"><?= $ov['rejected_applications'] ?></div>
      <a href="<?= Security::escape($base . '/admin/visitors.php?filter=ALL&workflow_status=REJECTED') ?>" class="cvms-badge cvms-badge--danger" style="text-decoration:none;">Inspect Rejections</a>
    </div>
    <div class="kpi-card">
      <div class="meta-label">Active Police Accounts</div>
      <div class="kpi-card__value" data-kpi="active_police_accounts"><?= $ov['active_police_accounts'] ?></div>
      <a href="<?= Security::escape($base . '/admin/police.php') ?>" class="cvms-badge cvms-badge--info" style="text-decoration:none;">Pending: <span data-kpi="pending_police_accounts"><?= $ov['pending_police_accounts'] ?></span></a>
    </div>
    <div class="kpi-card">
      <div class="meta-label">Active Employee Accounts</div>
      <div class="kpi-card__value" data-kpi="active_employee_accounts"><?= $ov['active_employee_accounts'] ?></div>
      <a href="<?= Security::escape($base . '/admin/employees.php') ?>" class="cvms-badge cvms-badge--info" style="text-decoration:none;">Pending: <span data-kpi="pending_employee_accounts"><?= $ov['pending_employee_accounts'] ?></span></a>
    </div>
  </div>

  <!-- Visual Analytics Suite (Pure Canvas/SVG rendered via external JS) -->
  <section class="cvms-card" style="margin-bottom: var(--space-6);">
    <div class="cvms-card__header">
      <div>
        <h2 class="cvms-card__title">Visitor Traffic &amp; Gate Analytics</h2>
        <p class="cvms-card__subtitle">Calculated directly from PostgreSQL visitor applications, category records, and campus movements.</p>
      </div>
      <div style="display:flex; gap:6px; flex-wrap:wrap;" role="tablist" aria-label="Visitor Trend Granularity">
        <button type="button" class="cvms-btn cvms-btn--primary cvms-btn--sm" data-chart-period="daily">Daily (14d)</button>
        <button type="button" class="cvms-btn cvms-btn--secondary cvms-btn--sm" data-chart-period="weekly">Weekly (8w)</button>
        <button type="button" class="cvms-btn cvms-btn--secondary cvms-btn--sm" data-chart-period="monthly">Monthly (6m)</button>
      </div>
    </div>

    <div class="grid-2" style="gap: var(--space-6);">
      <div>
        <h3 class="meta-label" id="visitor-period-heading" style="margin-bottom: var(--space-3);">Daily Visitor Applications (Last 14 Days)</h3>
        <div class="admin-chart-box">
          <canvas id="chart-visitor-period" width="560" height="240" aria-label="Visitor volume chart"></canvas>
        </div>
      </div>
      <div>
        <h3 class="meta-label" style="margin-bottom: var(--space-3);">Entry (IN) / Exit (OUT) / Failed Scan Trends (Last 14 Days)</h3>
        <div class="admin-chart-box">
          <canvas id="chart-entry-exit" width="560" height="240" aria-label="Entry and exit trends chart"></canvas>
        </div>
      </div>
    </div>

    <div style="margin-top: var(--space-6); padding-top: var(--space-5); border-top: 1px solid var(--border-subtle);">
      <h3 class="meta-label" style="margin-bottom: var(--space-3);">Category-Wise Visitor Distribution</h3>
      <div id="category-bars-container" class="admin-cat-bars"></div>
    </div>
  </section>

  <!-- Actionable Queues & Operational Alerts -->
  <div class="grid-2" style="gap: var(--space-6); margin-bottom: var(--space-6);">
    <section class="cvms-card">
      <div class="cvms-card__header"><h2 class="cvms-card__title">Pending Action Queues</h2></div>
      <div style="display:flex; flex-direction:column; gap:12px;">
        <div style="display:flex; justify-content:space-between; align-items:center; padding-bottom:10px; border-bottom:1px solid var(--border-subtle);">
          <div><strong>Approval-Gated Visitors (M-14)</strong><div class="cvms-hint">Court Proceedings Observers &amp; Admin-flagged visitor reviews</div></div>
          <a href="<?= Security::escape($base . '/admin/visitors.php?filter=PENDING_APPROVALS') ?>" class="cvms-btn cvms-btn--primary cvms-btn--sm">Review (<span data-kpi="pending_applications"><?= $ov['pending_applications'] ?></span>)</a>
        </div>
        <div style="display:flex; justify-content:space-between; align-items:center; padding-bottom:10px; border-bottom:1px solid var(--border-subtle);">
          <div><strong>Employee Authorization Verification (M-18)</strong><div class="cvms-hint">Mandatory manual review of original org authorization docs</div></div>
          <a href="<?= Security::escape($base . '/admin/employees.php?status=PENDING_VERIFICATION') ?>" class="cvms-btn cvms-btn--primary cvms-btn--sm">Review (<span data-kpi="pending_employee_accounts"><?= $ov['pending_employee_accounts'] ?></span>)</a>
        </div>
        <div style="display:flex; justify-content:space-between; align-items:center; padding-bottom:10px; border-bottom:1px solid var(--border-subtle);">
          <div><strong>Police Account Activations (M-19)</strong><div class="cvms-hint">Verify badge/unit credentials before enabling gate terminal</div></div>
          <a href="<?= Security::escape($base . '/admin/police.php?status=PENDING_VERIFICATION') ?>" class="cvms-btn cvms-btn--primary cvms-btn--sm">Review (<span data-kpi="pending_police_accounts"><?= $ov['pending_police_accounts'] ?></span>)</a>
        </div>
        <div style="display:flex; justify-content:space-between; align-items:center;">
          <div><strong>Documents Pending Visual Review (M-17)</strong><div class="cvms-hint">Vaulted ID &amp; staff docs awaiting Admin verification status</div></div>
          <a href="<?= Security::escape($base . '/admin/documents.php?verification_status=PENDING') ?>" class="cvms-btn cvms-btn--secondary cvms-btn--sm">Inspect (<span data-kpi="pending_documents"><?= $ov['pending_documents'] ?></span>)</a>
        </div>
      </div>
    </section>

    <section class="cvms-card <?= $ov['overstay_count'] > 0 ? 'cvms-card--status-danger' : 'cvms-card--status-info' ?>">
      <div class="cvms-card__header">
        <h2 class="cvms-card__title">Operational &amp; Integration Alerts</h2>
        <a href="<?= Security::escape($base . '/admin/occupancy.php') ?>" class="cvms-btn cvms-btn--secondary cvms-btn--sm">Live Monitor (M-15)</a>
      </div>
      <div style="display:grid; gap:10px; font-size: var(--text-sm);">
        <div class="cvms-alert <?= $ov['overstay_count'] > 0 ? 'cvms-alert--danger' : 'cvms-alert--success' ?>">
          <div>
            <span class="cvms-alert__title">Overstay / Missing-OUT Integrity</span>
            <strong data-kpi="overstay_count"><?= $ov['overstay_count'] ?></strong> visitor(s) currently flagged past pass validity window. Missing OUT records are never auto-closed.
          </div>
        </div>
        <div class="cvms-alert <?= $ov['failed_scans_today'] > 0 ? 'cvms-alert--warn' : 'cvms-alert--info' ?>">
          <div>
            <span class="cvms-alert__title">Gate Security Scans</span>
            <strong data-kpi="failed_scans_today"><?= $ov['failed_scans_today'] ?></strong> failed/rejected scans today (<strong data-kpi="failed_scans_total"><?= $ov['failed_scans_total'] ?></strong> total).
            <a href="<?= Security::escape($base . '/admin/scan-history.php?tab=scans&outcome=FAILED') ?>">Inspect Failed Scans</a>
          </div>
        </div>
        <div style="display:flex; gap:8px; flex-wrap:wrap;">
          <span class="cvms-badge cvms-badge--neutral">Failed Notifications: <span data-kpi="failed_notifications"><?= $ov['failed_notifications'] ?></span></span>
          <a href="<?= Security::escape($base . '/admin/reports.php') ?>" class="cvms-badge cvms-badge--brass" style="text-decoration:none;">Open Reports (M-20)</a>
          <a href="<?= Security::escape($base . '/admin/audit-logs.php') ?>" class="cvms-badge cvms-badge--neutral" style="text-decoration:none;">Audit Logs (M-21)</a>
          <a href="<?= Security::escape($base . '/admin/settings.php') ?>" class="cvms-badge cvms-badge--neutral" style="text-decoration:none;">Settings (M-22)</a>
        </div>
      </div>
    </section>
  </div>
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
