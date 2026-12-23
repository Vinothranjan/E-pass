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
        'admin.employee.manage'
    );

    $flash = null;
    $error = null;

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        $c['middleware']->requireCsrf($_POST['csrf_token'] ?? null);
        try {
            $action = (string) ($_POST['action'] ?? '');
            $targetUserId = (string) ($_POST['target_user_id'] ?? '');
            if ($action === 'unlock') {
                $c['staffApprovals']->unlockStaffAccount($user, $targetUserId, 'employee');
                $flash = 'Employee login lockout cleared cleanly.';
            } else {
                $decision = (string) ($_POST['decision'] ?? '');
                $origDocVerified = !empty($_POST['original_doc_verified']);
                $reason = (string) ($_POST['reason'] ?? '');
                $c['staffApprovals']->reviewEmployeeAccount($user, $targetUserId, $decision, $origDocVerified, $reason);
                $flash = 'Employee account decision recorded: ' . $decision;
            }
        } catch (Throwable $ex) {
            $error = $ex->getMessage();
        }
    }

    $statusFilter = strtoupper(trim((string) ($_GET['status'] ?? '')));
    $search = trim((string) ($_GET['q'] ?? ''));
    $employees = $c['staffApprovals']->listEmployeeRequests([
        'status' => $statusFilter,
        'q'      => $search,
    ]);
    $canInspectDoc = $c['rbac']->hasPermission($user, 'admin.document.manage');

    Layout::renderHead('Employee Management (M-18)', $base . '/assets');
    Layout::renderAdminShellStart($user, $base, 'employees', Csrf::inputField());
?>
<div style="display:flex; justify-content:space-between; align-items:flex-end; flex-wrap:wrap; gap:var(--space-4); margin-bottom: var(--space-5);">
  <div>
    <h1 style="margin:0; font-size: var(--text-h1);">Court Employee Management (M-18)</h1>
    <p style="margin:4px 0 0; color:var(--color-slate-600); font-size:var(--text-sm);">
      Employee registration requires mandatory manual verification of the original organizational authorization document before approval.
    </p>
  </div>
</div>

<?php if ($flash !== null): ?>
  <div class="cvms-alert cvms-alert--success" style="margin-bottom: var(--space-4);"><?= Security::escape($flash) ?></div>
<?php endif; ?>
<?php if ($error !== null): ?>
  <div class="cvms-alert cvms-alert--danger" style="margin-bottom: var(--space-4);"><?= Security::escape($error) ?></div>
<?php endif; ?>

<div class="cvms-tabs" role="tablist">
  <?php foreach (['' => 'All Employees', 'PENDING_VERIFICATION' => 'Pending Verification', 'ACTIVE' => 'Active', 'SUSPENDED' => 'Suspended', 'DEACTIVATED' => 'Deactivated', 'REJECTED' => 'Rejected'] as $stVal => $stLbl): ?>
    <a href="?status=<?= rawurlencode($stVal) ?><?= $search !== '' ? '&q=' . rawurlencode($search) : '' ?>"
       class="cvms-tab <?= $statusFilter === $stVal ? 'is-active' : '' ?>" style="text-decoration:none;"><?= Security::escape($stLbl) ?></a>
  <?php endforeach; ?>
</div>

<section class="cvms-card" style="margin-bottom: var(--space-5);">
  <form method="get" action="" style="display:flex; gap:var(--space-3); flex-wrap:wrap; align-items:center;">
    <input type="hidden" name="status" value="<?= Security::escape($statusFilter) ?>">
    <input class="cvms-input" type="search" name="q" placeholder="Search Employee Code, Name, Department, Email, or Auth Doc Ref" style="flex:1 1 280px;" value="<?= Security::escape($search) ?>">
    <button type="submit" class="cvms-btn cvms-btn--primary">Search</button>
    <?php if ($search !== '' || $statusFilter !== ''): ?>
      <a href="<?= Security::escape($base . '/admin/employees.php') ?>" class="cvms-btn cvms-btn--secondary">Reset</a>
    <?php endif; ?>
  </form>
</section>

<section class="cvms-card">
  <div class="cvms-card__header">
    <h2 class="cvms-card__title">Employee Directory &amp; Manual Verification</h2>
    <span class="cvms-badge cvms-badge--neutral"><?= count($employees) ?> Accounts</span>
  </div>
  <?php if ($employees === []): ?>
    <div class="cvms-empty">
      <h4>No Employee Records Found</h4>
      <p style="margin:0;">No employee profiles match the selected status or search filter.</p>
    </div>
  <?php else: ?>
    <div class="cvms-table-wrap">
      <table class="cvms-table">
        <thead>
          <tr>
            <th>Emp Code</th>
            <th>Employee &amp; Department</th>
            <th>Original Authorization Doc</th>
            <th>Status &amp; Decision Audit</th>
            <th>Verification &amp; Lifecycle Controls</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($employees as $e): ?>
            <?php
              $st = (string) $e['account_status'];
              $badgeCls = match ($st) {
                  'ACTIVE'               => 'cvms-badge--success',
                  'PENDING_VERIFICATION' => 'cvms-badge--warn',
                  'REJECTED', 'SUSPENDED', 'DEACTIVATED' => 'cvms-badge--danger',
                  default                => 'cvms-badge--neutral',
              };
              $isLocked = !empty($e['locked_until']) && strtotime((string) $e['locked_until']) > time();
            ?>
            <tr>
              <td class="mono"><strong><?= Security::escape((string) $e['employee_code']) ?></strong></td>
              <td>
                <strong><?= Security::escape((string) $e['full_name']) ?></strong> (<?= Security::escape((string) $e['designation']) ?>)<br>
                <span class="cvms-hint"><?= Security::escape((string) $e['department_unit']) ?> · <?= Security::escape((string) $e['email']) ?></span><br>
                <span class="cvms-hint mono">Mob: <?= Security::escape((string) ($e['mobile_number'] ?? '—')) ?></span>
              </td>
              <td>
                <div class="mono" style="font-size:12px;">Ref: <?= Security::escape((string) $e['auth_doc_ref_number']) ?></div>
                <div class="cvms-hint"><?= Security::escape((string) $e['original_filename_sanitized']) ?> · <?= Security::escape((string) $e['doc_verification_status']) ?></div>
                <?php if ($canInspectDoc): ?>
                  <a class="cvms-btn cvms-btn--secondary cvms-btn--sm" style="margin-top:6px;" target="_blank" rel="noopener noreferrer" href="<?= Security::escape($base . '/admin/document-stream.php?doc_id=' . rawurlencode((string) $e['auth_document_id'])) ?>">Inspect Org Doc</a>
                <?php endif; ?>
              </td>
              <td>
                <span class="cvms-badge <?= $badgeCls ?>"><?= Security::escape($st) ?></span>
                <?php if ($isLocked): ?>
                  <span class="cvms-badge cvms-badge--danger" style="margin-top:4px;">LOCKED</span>
                <?php endif; ?>
                <?php if (!empty($e['verified_at'])): ?>
                  <div class="cvms-hint" style="margin-top:4px;">
                    Decided: <span class="mono"><?= Security::escape((string) $e['verified_at']) ?></span><br>
                    By: <?= Security::escape((string) ($e['verified_by_name'] ?? 'Admin')) ?>
                  </div>
                <?php endif; ?>
              </td>
              <td>
                <form method="post" action="" style="display:flex; gap:6px; flex-wrap:wrap; align-items:center;">
                  <?= Csrf::inputField() ?>
                  <input type="hidden" name="target_user_id" value="<?= Security::escape((string) $e['user_id']) ?>">
                  <?php if ($st === 'PENDING_VERIFICATION'): ?>
                    <label style="font-size:12px; display:flex; align-items:center; gap:4px; width:100%;">
                      <input type="checkbox" name="original_doc_verified" value="1">
                      <strong>Original organizational authorization doc manually verified</strong>
                    </label>
                    <input class="cvms-input" style="min-height:36px; width:180px;" name="reason" type="text" placeholder="Remarks / rejection reason">
                    <button type="submit" name="decision" value="APPROVE" class="cvms-btn cvms-btn--success cvms-btn--sm">Approve</button>
                    <button type="submit" name="decision" value="REJECT" class="cvms-btn cvms-btn--danger cvms-btn--sm">Reject</button>
                  <?php elseif ($st === 'ACTIVE'): ?>
                    <input type="hidden" name="original_doc_verified" value="1">
                    <input class="cvms-input" style="min-height:36px; width:160px;" name="reason" type="text" placeholder="Mandatory reason">
                    <button type="submit" name="decision" value="SUSPEND" class="cvms-btn cvms-btn--danger-outline cvms-btn--sm">Suspend</button>
                    <button type="submit" name="decision" value="DEACTIVATE" class="cvms-btn cvms-btn--danger cvms-btn--sm">Deactivate</button>
                  <?php elseif (in_array($st, ['SUSPENDED', 'DEACTIVATED'], true)): ?>
                    <input type="hidden" name="original_doc_verified" value="1">
                    <input class="cvms-input" style="min-height:36px; width:160px;" name="reason" type="text" placeholder="Reactivation note">
                    <button type="submit" name="decision" value="REACTIVATE" class="cvms-btn cvms-btn--info cvms-btn--sm">Reactivate</button>
                  <?php else: ?>
                    <span class="cvms-hint">Rejected (Final)</span>
                  <?php endif; ?>
                </form>
                <?php if ($isLocked): ?>
                  <form method="post" action="" style="margin-top:6px;">
                    <?= Csrf::inputField() ?>
                    <input type="hidden" name="action" value="unlock">
                    <input type="hidden" name="target_user_id" value="<?= Security::escape((string) $e['user_id']) ?>">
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
