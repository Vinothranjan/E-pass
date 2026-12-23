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
        'admin.police.manage'
    );

    $flash = null;
    $error = null;

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        $c['middleware']->requireCsrf($_POST['csrf_token'] ?? null);
        try {
            $action = (string) ($_POST['action'] ?? '');
            $targetUserId = (string) ($_POST['target_user_id'] ?? '');
            if ($action === 'assign_gate') {
                $gateId = !empty($_POST['assigned_gate_id']) ? (int) $_POST['assigned_gate_id'] : null;
                $c['staffApprovals']->assignPoliceGate($user, $targetUserId, $gateId);
                $flash = 'Police officer gate assignment updated.';
            } elseif ($action === 'unlock') {
                $c['staffApprovals']->unlockStaffAccount($user, $targetUserId, 'police');
                $flash = 'Police officer login lockout cleared.';
            } else {
                $decision = (string) ($_POST['decision'] ?? '');
                $reason = (string) ($_POST['reason'] ?? '');
                $gateId = !empty($_POST['assigned_gate_id']) ? (int) $_POST['assigned_gate_id'] : null;
                $c['staffApprovals']->reviewPoliceAccount($user, $targetUserId, $decision, $reason, $gateId);
                $flash = 'Police account updated: ' . $decision;
            }
        } catch (Throwable $ex) {
            $errCode = (int) $ex->getCode();
            if ($errCode >= 400 && $errCode < 600) {
                http_response_code($errCode);
            } elseif (($action ?? '') === 'assign_gate') {
                http_response_code(403);
            }
            $error = $ex->getMessage();
        }
    }

    $statusFilter = strtoupper(trim((string) ($_GET['status'] ?? '')));
    $search = trim((string) ($_GET['q'] ?? ''));
    $officers = $c['staffApprovals']->listPoliceRequests([
        'status' => $statusFilter,
        'q'      => $search,
    ]);
    $gates = $c['scanHistory']->listActiveGates();
    $canViewScans = $c['rbac']->hasPermission($user, 'admin.records.view_all');
    $canInspectDoc = $c['rbac']->hasPermission($user, 'admin.document.manage');

    Layout::renderHead('Police Management (M-19)', $base . '/assets');
    Layout::renderAdminShellStart($user, $base, 'police', Csrf::inputField());
?>
<div style="display:flex; justify-content:space-between; align-items:flex-end; flex-wrap:wrap; gap:var(--space-4); margin-bottom: var(--space-5);">
  <div>
    <h1 style="margin:0; font-size: var(--text-h1);">Police Officer Management (M-19)</h1>
    <p style="margin:4px 0 0; color:var(--color-slate-600); font-size:var(--text-sm);">
      Verify Police registration requests, activate/deactivate/suspend gate accounts, assign checkpoints, and inspect officer scan histories.
    </p>
  </div>
  <?php if ($canViewScans): ?>
    <a href="<?= Security::escape($base . '/admin/scan-history.php?tab=scans') ?>" class="cvms-btn cvms-btn--secondary cvms-btn--sm">View All Officer Scan Histories (M-16)</a>
  <?php endif; ?>
</div>

<?php if ($flash !== null): ?>
  <div class="cvms-alert cvms-alert--success" style="margin-bottom: var(--space-4);"><?= Security::escape($flash) ?></div>
<?php endif; ?>
<?php if ($error !== null): ?>
  <div class="cvms-alert cvms-alert--danger" style="margin-bottom: var(--space-4);"><?= Security::escape($error) ?></div>
<?php endif; ?>

<div class="cvms-tabs" role="tablist">
  <?php foreach (['' => 'All Officers', 'PENDING_VERIFICATION' => 'Pending Verification', 'ACTIVE' => 'Active', 'SUSPENDED' => 'Suspended', 'DEACTIVATED' => 'Deactivated', 'REJECTED' => 'Rejected'] as $stVal => $stLbl): ?>
    <a href="?status=<?= rawurlencode($stVal) ?><?= $search !== '' ? '&q=' . rawurlencode($search) : '' ?>"
       class="cvms-tab <?= $statusFilter === $stVal ? 'is-active' : '' ?>" style="text-decoration:none;"><?= Security::escape($stLbl) ?></a>
  <?php endforeach; ?>
</div>

<section class="cvms-card" style="margin-bottom: var(--space-5);">
  <form method="get" action="" style="display:flex; gap:var(--space-3); flex-wrap:wrap; align-items:center;">
    <input type="hidden" name="status" value="<?= Security::escape($statusFilter) ?>">
    <input class="cvms-input" type="search" name="q" placeholder="Search Badge Number, Officer Name, Station/Unit, or Email" style="flex:1 1 280px;" value="<?= Security::escape($search) ?>">
    <button type="submit" class="cvms-btn cvms-btn--primary">Search</button>
    <?php if ($search !== '' || $statusFilter !== ''): ?>
      <a href="<?= Security::escape($base . '/admin/police.php') ?>" class="cvms-btn cvms-btn--secondary">Reset</a>
    <?php endif; ?>
  </form>
</section>

<section class="cvms-card">
  <div class="cvms-card__header">
    <h2 class="cvms-card__title">Police Officer Directory &amp; Gate Lifecycle</h2>
    <span class="cvms-badge cvms-badge--neutral"><?= count($officers) ?> Officers</span>
  </div>
  <?php if ($officers === []): ?>
    <div class="cvms-empty">
      <h4>No Police Officer Records Found</h4>
      <p style="margin:0;">No police officer profiles match your selected filter.</p>
    </div>
  <?php else: ?>
    <div class="cvms-table-wrap">
      <table class="cvms-table">
        <thead>
          <tr>
            <th>Badge ID</th>
            <th>Officer &amp; Unit</th>
            <th>Gate &amp; Activity</th>
            <th>Status &amp; Audit</th>
            <th>Controls</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($officers as $p): ?>
            <?php
              $st = (string) $p['account_status'];
              $badgeCls = match ($st) {
                  'ACTIVE'               => 'cvms-badge--success',
                  'PENDING_VERIFICATION' => 'cvms-badge--warn',
                  'REJECTED', 'SUSPENDED', 'DEACTIVATED' => 'cvms-badge--danger',
                  default                => 'cvms-badge--neutral',
              };
              $isLocked = !empty($p['locked_until']) && strtotime((string) $p['locked_until']) > time();
            ?>
            <tr>
              <td class="mono"><strong><?= Security::escape((string) $p['service_badge_number']) ?></strong></td>
              <td>
                <strong><?= Security::escape((string) $p['full_name']) ?></strong> (<?= Security::escape((string) $p['rank_title']) ?>)<br>
                <span class="cvms-hint"><?= Security::escape((string) $p['station_or_unit']) ?> · <?= Security::escape((string) $p['email']) ?></span><br>
                <span class="cvms-hint mono">Mob: <?= Security::escape((string) ($p['mobile_number'] ?? '—')) ?></span>
                <?php if (!empty($p['service_doc_id']) && $canInspectDoc): ?>
                  <div style="margin-top:4px;">
                    <a href="<?= Security::escape($base . '/admin/document-stream.php?doc_id=' . rawurlencode((string) $p['service_doc_id'])) ?>" target="_blank" rel="noopener noreferrer" class="cvms-btn cvms-btn--secondary cvms-btn--sm">Inspect Service ID</a>
                  </div>
                <?php endif; ?>
              </td>
              <td>
                <?php
                  $canAssignGate = ($st === 'ACTIVE' && (string) ($p['verification_status'] ?? '') === 'APPROVED');
                ?>
                <?php if ($canAssignGate): ?>
                  <form method="post" action="" style="display:flex; gap:6px; align-items:center; flex-wrap:wrap; margin-bottom:6px;">
                    <?= Csrf::inputField() ?>
                    <input type="hidden" name="action" value="assign_gate">
                    <input type="hidden" name="target_user_id" value="<?= Security::escape((string) $p['user_id']) ?>">
                    <select class="cvms-select" name="assigned_gate_id" style="min-height:34px; width:155px;" aria-label="Assign gate">
                      <option value="">Unassigned</option>
                      <?php foreach ($gates as $g): ?>
                        <option value="<?= (int) $g['gate_id'] ?>" <?= ((int) ($p['assigned_gate_id'] ?? 0) === (int) $g['gate_id']) ? 'selected' : '' ?>>
                          <?= Security::escape((string) $g['gate_name']) ?>
                        </option>
                      <?php endforeach; ?>
                    </select>
                    <button type="submit" class="cvms-btn cvms-btn--secondary cvms-btn--sm">Set Gate</button>
                  </form>
                <?php elseif ($st === 'REJECTED'): ?>
                  <div class="cvms-hint" style="color:var(--status-danger-fg); font-weight:600; margin-bottom:6px;">Gate assignment unavailable (account rejected)</div>
                <?php elseif ($st === 'PENDING_VERIFICATION'): ?>
                  <div class="cvms-hint" style="margin-bottom:6px;">Gate assignment unavailable until approved and activated</div>
                <?php else: ?>
                  <div class="cvms-hint" style="margin-bottom:6px;">Gate assignment unavailable (account <?= Security::escape(strtolower($st)) ?>)</div>
                <?php endif; ?>
                <div class="cvms-hint">Scans recorded: <strong class="mono"><?= (int) $p['total_scans'] ?></strong></div>
                <?php if ($canViewScans): ?>
                  <a href="<?= Security::escape($base . '/admin/scan-history.php?tab=scans&officer_user_id=' . rawurlencode((string) $p['user_id'])) ?>" class="cvms-hint">View Officer Scans &rarr;</a>
                <?php endif; ?>
              </td>
              <td>
                <span class="cvms-badge <?= $badgeCls ?>"><?= Security::escape($st) ?></span>
                <?php if ($isLocked): ?>
                  <span class="cvms-badge cvms-badge--danger" style="margin-top:4px;">LOCKED</span>
                <?php endif; ?>
                <?php if (!empty($p['verified_at'])): ?>
                  <div class="cvms-hint" style="margin-top:4px;">
                    Decided: <span class="mono"><?= Security::escape((string) $p['verified_at']) ?></span><br>
                    By: <?= Security::escape((string) ($p['verified_by_name'] ?? 'Admin')) ?>
                  </div>
                <?php endif; ?>
              </td>
              <td>
                <form method="post" action="" style="display:flex; gap:6px; flex-wrap:wrap; align-items:center;">
                  <?= Csrf::inputField() ?>
                  <input type="hidden" name="target_user_id" value="<?= Security::escape((string) $p['user_id']) ?>">
                  <input class="cvms-input" style="min-height:36px; width:170px;" name="reason" type="text" placeholder="Verification / status reason">
                  <?php if ($st === 'PENDING_VERIFICATION'): ?>
                    <button type="submit" name="decision" value="APPROVE" class="cvms-btn cvms-btn--success cvms-btn--sm">Approve &amp; Activate</button>
                    <button type="submit" name="decision" value="REJECT" class="cvms-btn cvms-btn--danger cvms-btn--sm">Reject</button>
                  <?php elseif ($st === 'ACTIVE'): ?>
                    <button type="submit" name="decision" value="SUSPEND" class="cvms-btn cvms-btn--danger-outline cvms-btn--sm">Suspend</button>
                    <button type="submit" name="decision" value="DEACTIVATE" class="cvms-btn cvms-btn--danger cvms-btn--sm">Deactivate</button>
                  <?php elseif (in_array($st, ['SUSPENDED', 'DEACTIVATED'], true)): ?>
                    <button type="submit" name="decision" value="REACTIVATE" class="cvms-btn cvms-btn--info cvms-btn--sm">Reactivate</button>
                  <?php endif; ?>
                </form>
                <?php if ($isLocked): ?>
                  <form method="post" action="" style="margin-top:6px;">
                    <?= Csrf::inputField() ?>
                    <input type="hidden" name="action" value="unlock">
                    <input type="hidden" name="target_user_id" value="<?= Security::escape((string) $p['user_id']) ?>">
                    <button type="submit" class="cvms-btn cvms-btn--secondary cvms-btn--sm">Unlock Lockout</button>
                  </form>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</section>
<?php
    Layout::renderAdminShellEnd($base . '/assets');
} catch (AuthException $ae) {
    $base = isset($c['config']) ? Security::baseUrl($c['config']) : '..';
    View::renderAccessDenied($ae, $base . '/admin/login.php', $base . '/index.php');
} catch (Throwable $e) {
    $debug = isset($c['config']['app']['debug']) ? (bool) $c['config']['app']['debug'] : false;
    View::renderFatalError($e, $debug, '../index.php');
}
