<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';

use Cvms\Admin\AuditLogQueryService;
use Cvms\Auth\AuthException;
use Cvms\Auth\RbacService;
use Cvms\Core\Csrf;
use Cvms\Core\Layout;
use Cvms\Core\Security;
use Cvms\Core\View;

try {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
        http_response_code(405);
        exit('Audit logs are strictly read-only.');
    }

    $c = cvms_container();
    $base = Security::baseUrl($c['config']);

    $user = $c['middleware']->requireAccess(
        [RbacService::ROLE_SUPER_ADMIN, RbacService::ROLE_ADMIN],
        'admin.audit.view'
    );

    $filters = [
        'event_category'     => strtoupper(trim((string) ($_GET['event_category'] ?? ''))),
        'actor_role_code'    => strtoupper(trim((string) ($_GET['actor_role_code'] ?? ''))),
        'outcome'            => strtoupper(trim((string) ($_GET['outcome'] ?? ''))),
        'target_entity_type' => trim((string) ($_GET['target_entity_type'] ?? '')),
        'date_from'          => trim((string) ($_GET['date_from'] ?? '')),
        'date_to'            => trim((string) ($_GET['date_to'] ?? '')),
        'q'                  => trim((string) ($_GET['q'] ?? '')),
    ];

    $errorMsg = null;
    $logs = [];
    try {
        $logs = $c['auditQuery']->queryAuditLogs($filters);
    } catch (InvalidArgumentException $ie) {
        $errorMsg = $ie->getMessage();
    }

    $entityTypes = $c['auditQuery']->listTargetEntityTypes();
    $canExport = $c['rbac']->hasPermission($user, 'admin.reports.export');
    $exportQuery = http_build_query(array_merge(['scope' => 'audit'], $filters));

    Layout::renderHead('Immutable Audit Logs (M-21)', $base . '/assets');
    Layout::renderAdminShellStart($user, $base, 'audit-logs', Csrf::inputField());
?>
<div style="display:flex; justify-content:space-between; align-items:flex-end; flex-wrap:wrap; gap:var(--space-4); margin-bottom: var(--space-5);">
  <div>
    <h1 style="margin:0; font-size: var(--text-h1);">Immutable System Audit Logs (M-21)</h1>
    <p style="margin:4px 0 0; color:var(--color-slate-600); font-size:var(--text-sm);">
      Chronological append-only ledger of approvals, rejections, gate movements, occupancy corrections, document views, and setting updates.
    </p>
  </div>
  <?php if ($canExport): ?>
    <a href="<?= Security::escape($base . '/admin/report-export.php?' . $exportQuery) ?>" class="cvms-btn cvms-btn--secondary cvms-btn--sm">Export Audit CSV</a>
  <?php endif; ?>
</div>

<div class="cvms-alert cvms-alert--info" style="margin-bottom: var(--space-5);">
  <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
  <div>
    <span class="cvms-alert__title">Append-Only Tamper Protection</span>
    Audit logs are immutable and cannot be modified or deleted via the UI or database triggers.
  </div>
</div>

<?php if ($errorMsg !== null): ?>
  <div class="cvms-alert cvms-alert--danger" style="margin-bottom: var(--space-4);"><?= Security::escape($errorMsg) ?></div>
<?php endif; ?>

<section class="cvms-card" style="margin-bottom: var(--space-5);">
  <form method="get" action="" class="grid-4" style="align-items:flex-end;">
    <div class="cvms-field">
      <label class="cvms-label" for="event_category">Event Category</label>
      <select class="cvms-select" id="event_category" name="event_category">
        <option value="">All Categories</option>
        <?php foreach (AuditLogQueryService::EVENT_CATEGORIES as $cat): ?>
          <option value="<?= Security::escape($cat) ?>" <?= $filters['event_category'] === $cat ? 'selected' : '' ?>><?= Security::escape($cat) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="cvms-field">
      <label class="cvms-label" for="actor_role_code">Actor Role</label>
      <select class="cvms-select" id="actor_role_code" name="actor_role_code">
        <option value="">All Roles</option>
        <?php foreach (['SUPER_ADMIN', 'ADMIN', 'POLICE', 'EMPLOYEE', 'PUBLIC_VISITOR', 'SYSTEM', 'ANONYMOUS'] as $rc): ?>
          <option value="<?= $rc ?>" <?= $filters['actor_role_code'] === $rc ? 'selected' : '' ?>><?= $rc ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="cvms-field">
      <label class="cvms-label" for="outcome">Outcome</label>
      <select class="cvms-select" id="outcome" name="outcome">
        <option value="">All Outcomes</option>
        <?php foreach (['SUCCESS', 'FAILURE', 'DENIED'] as $oc): ?>
          <option value="<?= $oc ?>" <?= $filters['outcome'] === $oc ? 'selected' : '' ?>><?= $oc ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="cvms-field">
      <label class="cvms-label" for="target_entity_type">Target Entity</label>
      <select class="cvms-select" id="target_entity_type" name="target_entity_type">
        <option value="">All Entities</option>
        <?php foreach ($entityTypes as $et): ?>
          <option value="<?= Security::escape((string) $et) ?>" <?= $filters['target_entity_type'] === $et ? 'selected' : '' ?>><?= Security::escape((string) $et) ?></option>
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
      <label class="cvms-label" for="q">Search Action, Actor, Target ID, or Reason</label>
      <input class="cvms-input" type="search" id="q" name="q" value="<?= Security::escape($filters['q']) ?>">
    </div>
    <div style="display:flex; gap:8px;">
      <button type="submit" class="cvms-btn cvms-btn--primary">Filter Logs</button>
      <a href="<?= Security::escape($base . '/admin/audit-logs.php') ?>" class="cvms-btn cvms-btn--secondary">Reset</a>
    </div>
  </form>
</section>

<section class="cvms-card">
  <div class="cvms-card__header">
    <h2 class="cvms-card__title">Chronological Audit Events</h2>
    <span class="cvms-badge cvms-badge--neutral"><?= count($logs) ?> Events</span>
  </div>
  <?php if ($logs === []): ?>
    <div class="cvms-empty">
      <h4>No Audit Events Match Filters</h4>
      <p style="margin:0;">Try broadening your category or date range filters.</p>
    </div>
  <?php else: ?>
    <div class="cvms-table-wrap">
      <table class="cvms-table">
        <thead>
          <tr>
            <th>Occurred At (UTC)</th>
            <th>Actor</th>
            <th>Category &amp; Action</th>
            <th>Target</th>
            <th>Outcome &amp; Reason</th>
            <th>State Diff</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($logs as $al): ?>
            <?php
              $oCls = match ((string) $al['outcome']) {
                  'SUCCESS' => 'cvms-badge--success',
                  'DENIED'  => 'cvms-badge--danger',
                  default   => 'cvms-badge--warn',
              };
              $meta = '#' . $al['audit_id'] . ' · ' . $al['action_type'] . ' · ' . $al['occurred_at'] . ' · IP: ' . ($al['ip_address'] ?? 'N/A');
            ?>
            <tr>
              <td class="mono"><?= Security::escape((string) $al['occurred_at']) ?></td>
              <td>
                <strong><?= Security::escape((string) ($al['actor_full_name'] ?? $al['actor_identifier_snapshot'] ?? 'System')) ?></strong><br>
                <span class="cvms-badge cvms-badge--neutral"><?= Security::escape((string) $al['actor_role_code']) ?></span>
                <?php if (!empty($al['ip_address'])): ?>
                  <div class="cvms-hint mono"><?= Security::escape((string) $al['ip_address']) ?></div>
                <?php endif; ?>
              </td>
              <td>
                <div class="cvms-hint mono"><?= Security::escape((string) $al['event_category']) ?></div>
                <strong class="mono"><?= Security::escape((string) $al['action_type']) ?></strong>
              </td>
              <td>
                <div class="mono"><?= Security::escape((string) $al['target_entity_type']) ?></div>
                <div class="cvms-hint mono" title="<?= Security::escape((string) $al['target_entity_id']) ?>">
                  <?= Security::escape(mb_substr((string) $al['target_entity_id'], 0, 24)) ?>
                </div>
              </td>
              <td>
                <span class="cvms-badge <?= $oCls ?>"><?= Security::escape((string) $al['outcome']) ?></span>
                <?php if (!empty($al['reason'])): ?>
                  <div class="cvms-hint" style="margin-top:4px;"><?= Security::escape((string) $al['reason']) ?></div>
                <?php endif; ?>
              </td>
              <td>
                <button type="button"
                        class="cvms-btn cvms-btn--secondary cvms-btn--sm"
                        data-audit-diff="1"
                        data-audit-meta="<?= Security::escape($meta) ?>"
                        data-audit-reason="<?= Security::escape((string) ($al['reason'] ?? '—')) ?>"
                        data-audit-old="<?= Security::escape((string) ($al['old_state_jsonb'] ?? '')) ?>"
                        data-audit-new="<?= Security::escape((string) ($al['new_state_jsonb'] ?? '')) ?>">
                  Inspect Diff
                </button>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</section>

<!-- M-21 Before / After JSON Diff Slide-Over Drawer -->
<div id="auditDiffDrawer" class="cvms-drawer-wrap" role="dialog" aria-modal="true" aria-label="Audit Before After Diff">
  <div class="cvms-drawer">
    <div class="cvms-card__header">
      <h2 class="cvms-card__title">Audit Event State Diff (M-21)</h2>
      <button type="button" class="cvms-btn cvms-btn--secondary cvms-btn--sm" data-close-audit-drawer="1">Close</button>
    </div>
    <p id="audit-drawer-meta" class="mono cvms-hint" style="margin-top:0;"></p>
    <div class="cvms-field" style="margin-bottom: var(--space-4);">
      <div class="meta-label">Recorded Reason / Summary</div>
      <div id="audit-drawer-reason" style="font-size: var(--text-sm); font-weight:600;"></div>
    </div>
    <div class="audit-diff-grid">
      <div>
        <div class="meta-label" style="margin-bottom:6px;">Before State (Old JSON)</div>
        <pre id="audit-drawer-old" class="audit-json-pre audit-json-pre--old"></pre>
      </div>
      <div>
        <div class="meta-label" style="margin-bottom:6px;">After State (New JSON)</div>
        <pre id="audit-drawer-new" class="audit-json-pre audit-json-pre--new"></pre>
      </div>
    </div>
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
