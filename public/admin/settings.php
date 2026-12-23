<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';

use Cvms\Admin\SystemSettingsService;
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
        'admin.settings.manage'
    );

    $flash = null;
    $error = null;

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        $c['middleware']->requireCsrf($_POST['csrf_token'] ?? null);
        try {
            $action = (string) ($_POST['action'] ?? '');
            if ($action === 'save_settings') {
                $submitted = is_array($_POST['settings'] ?? null) ? $_POST['settings'] : [];
                $reason = (string) ($_POST['change_reason'] ?? '');
                $res = $c['systemSettings']->updateSettings($user, $submitted, $reason);
                $flash = $res['updated_keys'] !== []
                    ? ('Updated ' . count($res['updated_keys']) . ' setting(s) and recorded in Audit Logs: ' . implode(', ', $res['updated_keys']))
                    : 'No setting values changed.';
            } elseif ($action === 'create_gate') {
                $res = $c['systemSettings']->createGate(
                    $user,
                    (string) ($_POST['gate_code'] ?? ''),
                    (string) ($_POST['gate_name'] ?? ''),
                    (string) ($_POST['location_description'] ?? '')
                );
                $flash = 'Campus gate added: ' . $res['gate_name'] . ' (' . $res['gate_code'] . ').';
            } elseif ($action === 'toggle_gate') {
                $c['systemSettings']->toggleGateActive(
                    $user,
                    (int) ($_POST['gate_id'] ?? 0),
                    ($_POST['target_active'] ?? '0') === '1'
                );
                $flash = 'Campus gate availability updated.';
            }
        } catch (Throwable $ex) {
            $error = $ex->getMessage();
        }
    }

    $allSettings = $c['systemSettings']->listAllSettings($user);
    $grouped = [];
    foreach ($allSettings as $s) {
        $grouped[(string) $s['setting_group']][] = $s;
    }
    $gates = $c['systemSettings']->listAllGates();
    $history = $c['systemSettings']->listSettingHistory(25);

    Layout::renderHead('System Settings (M-22)', $base . '/assets');
    Layout::renderAdminShellStart($user, $base, 'settings', Csrf::inputField());
?>
<div style="display:flex; justify-content:space-between; align-items:flex-end; flex-wrap:wrap; gap:var(--space-4); margin-bottom: var(--space-5);">
  <div>
    <h1 style="margin:0; font-size: var(--text-h1);">System Settings &amp; Policy Rules (M-22)</h1>
    <p style="margin:4px 0 0; color:var(--color-slate-600); font-size:var(--text-sm);">
      Configure approved campus rules and provisional M-6 pass toggles. Finalized compliance invariants and sensitive secrets are protected.
    </p>
  </div>
  <span class="cvms-badge cvms-badge--brass">All Changes Audit-Logged (M-21)</span>
</div>

<?php if ($flash !== null): ?>
  <div class="cvms-alert cvms-alert--success" style="margin-bottom: var(--space-4);"><?= Security::escape($flash) ?></div>
<?php endif; ?>
<?php if ($error !== null): ?>
  <div class="cvms-alert cvms-alert--danger" style="margin-bottom: var(--space-4);"><?= Security::escape($error) ?></div>
<?php endif; ?>

<form method="post" action="">
  <?= Csrf::inputField() ?>
  <input type="hidden" name="action" value="save_settings">

  <?php foreach (SystemSettingsService::GROUP_LABELS as $grpKey => $grpLabel): ?>
    <?php if (!empty($grouped[$grpKey])): ?>
      <section class="cvms-card" style="margin-bottom: var(--space-5);">
        <div class="cvms-card__header">
          <h2 class="cvms-card__title"><?= Security::escape($grpLabel) ?></h2>
          <span class="cvms-badge cvms-badge--neutral"><?= count($grouped[$grpKey]) ?> Settings</span>
        </div>
        <div class="grid-2" style="gap: var(--space-4);">
          <?php foreach ($grouped[$grpKey] as $st): ?>
            <?php
              $sKey = (string) $st['setting_key'];
              $sVal = (string) $st['display_value'];
              $sType = (string) $st['value_type'];
              $locked = !empty($st['is_locked_finalized']);
              $canEdit = !empty($st['can_edit']);
              $fieldId = 'set_' . str_replace('.', '_', $sKey);
            ?>
            <div class="cvms-field" style="padding: var(--space-3); border: 1px solid var(--border-subtle); border-radius: var(--radius-md); background: var(--bg-surface-subtle);">
              <div style="display:flex; justify-content:space-between; align-items:center; gap:8px;">
                <label class="cvms-label mono" for="<?= Security::escape($fieldId) ?>"><?= Security::escape($sKey) ?></label>
                <?php if ($locked): ?>
                  <span class="cvms-badge cvms-badge--danger">LOCKED POLICY</span>
                <?php elseif (!empty($st['is_sensitive'])): ?>
                  <span class="cvms-badge cvms-badge--warn">SENSITIVE</span>
                <?php elseif (!empty($st['is_public_safe'])): ?>
                  <span class="cvms-badge cvms-badge--info">PUBLIC SAFE</span>
                <?php endif; ?>
              </div>

              <?php if (!$canEdit): ?>
                <input class="cvms-input cvms-input--locked mono" id="<?= Security::escape($fieldId) ?>" type="text" value="<?= Security::escape($sVal) ?>" readonly>
              <?php elseif ($sType === 'BOOLEAN'): ?>
                <select class="cvms-select" id="<?= Security::escape($fieldId) ?>" name="settings[<?= Security::escape($sKey) ?>]">
                  <option value="true" <?= $sVal === 'true' ? 'selected' : '' ?>>Enabled (true)</option>
                  <option value="false" <?= $sVal !== 'true' ? 'selected' : '' ?>>Disabled (false)</option>
                </select>
              <?php elseif ($sKey === 'doc.unmasked_aadhaar_policy'): ?>
                <select class="cvms-select" id="<?= Security::escape($fieldId) ?>" name="settings[<?= Security::escape($sKey) ?>]">
                  <option value="REJECT_UNMASKED" <?= $sVal === 'REJECT_UNMASKED' ? 'selected' : '' ?>>REJECT_UNMASKED</option>
                  <option value="AUTO_MASK" <?= $sVal === 'AUTO_MASK' ? 'selected' : '' ?>>AUTO_MASK</option>
                </select>
              <?php elseif ($sType === 'TIME'): ?>
                <input class="cvms-input mono" id="<?= Security::escape($fieldId) ?>" name="settings[<?= Security::escape($sKey) ?>]" type="time" value="<?= Security::escape($sVal) ?>" required>
              <?php elseif ($sType === 'INTEGER'): ?>
                <input class="cvms-input mono" id="<?= Security::escape($fieldId) ?>" name="settings[<?= Security::escape($sKey) ?>]" type="number" value="<?= Security::escape($sVal) ?>" required>
              <?php else: ?>
                <input class="cvms-input mono" id="<?= Security::escape($fieldId) ?>" name="settings[<?= Security::escape($sKey) ?>]" type="text" value="<?= Security::escape($sVal) ?>" required>
              <?php endif; ?>

              <span class="cvms-hint"><?= Security::escape((string) $st['description']) ?></span>
            </div>
          <?php endforeach; ?>
        </div>
      </section>
    <?php endif; ?>
  <?php endforeach; ?>

  <section class="cvms-card" style="margin-bottom: var(--space-6);">
    <div style="display:flex; gap:var(--space-3); flex-wrap:wrap; align-items:flex-end;">
      <div class="cvms-field" style="flex:1 1 320px;">
        <label class="cvms-label" for="change_reason">Configuration Change Reason (Recorded in M-21 Audit Log)</label>
        <input class="cvms-input" type="text" id="change_reason" name="change_reason" placeholder="e.g., Adjusted campus hours or pass validity rules">
      </div>
      <button type="submit" class="cvms-btn cvms-btn--primary">Save Approved Settings</button>
    </div>
  </section>
</form>

<!-- Campus Gate Registry -->
<section class="cvms-card" style="margin-bottom: var(--space-6);">
  <div class="cvms-card__header">
    <div>
      <h2 class="cvms-card__title">Campus Gate Registry (M-8 to M-11)</h2>
      <p class="cvms-card__subtitle">Gates active here are selectable by Police officers at shift login/dashboard.</p>
    </div>
    <span class="cvms-badge cvms-badge--neutral"><?= count($gates) ?> Gates</span>
  </div>

  <form method="post" action="" class="grid-4" style="align-items:flex-end; margin-bottom: var(--space-5);">
    <?= Csrf::inputField() ?>
    <input type="hidden" name="action" value="create_gate">
    <div class="cvms-field">
      <label class="cvms-label" for="gate_code">Gate Code *</label>
      <input class="cvms-input mono" id="gate_code" name="gate_code" type="text" placeholder="GATE_EAST_2" required>
    </div>
    <div class="cvms-field">
      <label class="cvms-label" for="gate_name">Gate Name *</label>
      <input class="cvms-input" id="gate_name" name="gate_name" type="text" placeholder="East Gate 2" required>
    </div>
    <div class="cvms-field">
      <label class="cvms-label" for="location_description">Location Description</label>
      <input class="cvms-input" id="location_description" name="location_description" type="text" placeholder="East perimeter pedestrian gate">
    </div>
    <button type="submit" class="cvms-btn cvms-btn--brass">Add Campus Gate</button>
  </form>

  <div class="cvms-table-wrap">
    <table class="cvms-table">
      <thead><tr><th>Gate Code</th><th>Gate Name</th><th>Location</th><th>Status</th><th>Control</th></tr></thead>
      <tbody>
        <?php foreach ($gates as $g): ?>
          <?php $isAct = !empty($g['is_active']); ?>
          <tr>
            <td class="mono"><strong><?= Security::escape((string) $g['gate_code']) ?></strong></td>
            <td><?= Security::escape((string) $g['gate_name']) ?></td>
            <td><?= Security::escape((string) ($g['location_description'] ?? '—')) ?></td>
            <td><span class="cvms-badge <?= $isAct ? 'cvms-badge--success' : 'cvms-badge--danger' ?>"><?= $isAct ? 'ACTIVE' : 'DISABLED' ?></span></td>
            <td>
              <form method="post" action="">
                <?= Csrf::inputField() ?>
                <input type="hidden" name="action" value="toggle_gate">
                <input type="hidden" name="gate_id" value="<?= (int) $g['gate_id'] ?>">
                <input type="hidden" name="target_active" value="<?= $isAct ? '0' : '1' ?>">
                <button type="submit" class="cvms-btn <?= $isAct ? 'cvms-btn--danger-outline' : 'cvms-btn--success' ?> cvms-btn--sm">
                  <?= $isAct ? 'Disable Gate' : 'Enable Gate' ?>
                </button>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</section>

<!-- Protected Environment & Setting Change History -->
<div class="grid-2" style="gap: var(--space-5);">
  <section class="cvms-card">
    <div class="cvms-card__header"><h2 class="cvms-card__title">Environment Credentials (Read-Only)</h2></div>
    <p class="cvms-hint" style="margin-top:0;">Database passwords and QR HMAC secrets live strictly in non-webroot environment config and are never exposed or editable here.</p>
    <div class="pass-meta-grid">
      <div><div class="meta-label">Environment</div><div class="meta-val mono"><?= Security::escape((string) ($c['config']['app']['env'] ?? 'development')) ?></div></div>
      <div><div class="meta-label">Timezone</div><div class="meta-val mono"><?= Security::escape((string) ($c['config']['app']['timezone'] ?? 'UTC')) ?></div></div>
      <div><div class="meta-label">Case Management Mode (M-24)</div><div class="meta-val mono"><?= Security::escape((string) ($c['config']['case_management']['mode'] ?? 'MANUAL_ONLY')) ?></div></div>
      <div><div class="meta-label">Tesseract OCR</div><div class="meta-val mono"><?= !empty($c['config']['ocr']['tesseract_path']) ? 'CONFIGURED' : 'NOT SET (Manual Review)' ?></div></div>
      <div><div class="meta-label">QR Key Version</div><div class="meta-val mono"><?= Security::escape((string) ($c['config']['qr']['key_version'] ?? 'CVMS1')) ?></div></div>
      <div><div class="meta-label">Vault Storage</div><div class="meta-val mono">Protected Non-Webroot</div></div>
    </div>
  </section>

  <section class="cvms-card">
    <div class="cvms-card__header"><h2 class="cvms-card__title">Recent Settings History</h2></div>
    <?php if ($history === []): ?>
      <p class="cvms-hint" style="margin:0;">No settings modifications recorded yet.</p>
    <?php else: ?>
      <div class="cvms-table-wrap">
        <table class="cvms-table">
          <thead><tr><th>Setting Key</th><th>Old &rarr; New</th><th>Changed By</th><th>UTC Time</th></tr></thead>
          <tbody>
            <?php foreach ($history as $h): ?>
              <tr>
                <td class="mono"><?= Security::escape((string) $h['setting_key']) ?></td>
                <td class="mono"><?= Security::escape((string) $h['old_value'] . ' -> ' . (string) $h['new_value']) ?></td>
                <td><?= Security::escape((string) $h['changed_by_name']) ?> (<?= Security::escape((string) $h['changed_by_identifier']) ?>)</td>
                <td class="mono"><?= Security::escape((string) $h['changed_at']) ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    <?php endif; ?>
  </section>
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
