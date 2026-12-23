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
        'admin.document.manage'
    );

    $flash = null;
    $error = null;

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        $c['middleware']->requireCsrf($_POST['csrf_token'] ?? null);
        try {
            $action = (string) ($_POST['action'] ?? '');
            $docId = trim((string) ($_POST['doc_id'] ?? ''));
            if ($action === 'verify_doc') {
                $decision = (string) ($_POST['decision'] ?? '');
                $notes = (string) ($_POST['verification_notes'] ?? '');
                $res = $c['docGovernance']->verifyDocument($user, $docId, $decision, $notes);
                $flash = 'Document marked ' . $res['verification_status'] . ' and recorded in audit logs.';
            } elseif ($action === 'purge_doc') {
                $reason = (string) ($_POST['purge_reason'] ?? '');
                $c['docGovernance']->purgeVisitorDocument($user, $docId, $reason);
                $flash = 'Visitor document binary purged from vault under retention policy (audit metadata preserved).';
            }
        } catch (Throwable $ex) {
            $error = $ex->getMessage();
        }
    }

    $filters = [
        'entity_scope'        => strtoupper(trim((string) ($_GET['entity_scope'] ?? ''))),
        'doc_type_code'       => strtoupper(trim((string) ($_GET['doc_type_code'] ?? ''))),
        'verification_status' => strtoupper(trim((string) ($_GET['verification_status'] ?? ''))),
        'ocr_status'          => strtoupper(trim((string) ($_GET['ocr_status'] ?? ''))),
        'q'                   => trim((string) ($_GET['q'] ?? '')),
    ];

    $docTypes = $c['docGovernance']->listDocumentTypes();
    $docs = $c['docGovernance']->listDocuments($filters);

    $inspectId = trim((string) ($_GET['doc_id'] ?? $_POST['doc_id'] ?? ''));
    $inspectDetail = null;
    if ($inspectId !== '') {
        try {
            $inspectDetail = $c['docGovernance']->getDocumentInspectionDetail($inspectId);
        } catch (Throwable $ex) {
            $error = $error ?? $ex->getMessage();
        }
    }

    Layout::renderHead('Document Management (M-17)', $base . '/assets');
    Layout::renderAdminShellStart($user, $base, 'documents', Csrf::inputField());
?>
<div style="display:flex; justify-content:space-between; align-items:flex-end; flex-wrap:wrap; gap:var(--space-4); margin-bottom: var(--space-5);">
  <div>
    <h1 style="margin:0; font-size: var(--text-h1);">Document Management &amp; Vault Inspection (M-17)</h1>
    <p style="margin:4px 0 0; color:var(--color-slate-600); font-size:var(--text-sm);">
      Restricted non-webroot vault access. Every document view, verification decision, and eligible retention purge is audit-logged.
    </p>
  </div>
  <span class="cvms-badge cvms-badge--warn">OCR Output Is Never Proof of Authenticity</span>
</div>

<?php if ($flash !== null): ?>
  <div class="cvms-alert cvms-alert--success" style="margin-bottom: var(--space-4);"><?= Security::escape($flash) ?></div>
<?php endif; ?>
<?php if ($error !== null): ?>
  <div class="cvms-alert cvms-alert--danger" style="margin-bottom: var(--space-4);"><?= Security::escape($error) ?></div>
<?php endif; ?>

<?php if ($inspectDetail !== null): ?>
  <?php
    $doc = $inspectDetail['document'];
    $confirmed = !empty($doc['final_confirmed_values_jsonb'])
        ? (json_decode((string) $doc['final_confirmed_values_jsonb'], true) ?: [])
        : [];
  ?>
  <section class="cvms-card cvms-card--status-info" style="margin-bottom: var(--space-6);">
    <div class="cvms-card__header">
      <div>
        <h2 class="cvms-card__title">Inspect Document — <?= Security::escape((string) $doc['doc_type_name']) ?></h2>
        <p class="cvms-card__subtitle">
          Scope: <strong><?= Security::escape((string) $doc['doc_scope']) ?></strong> · File: <span class="mono"><?= Security::escape((string) $doc['original_filename_sanitized']) ?></span> · SHA-256: <span class="mono"><?= Security::escape(substr((string) $doc['sha256_checksum'], 0, 16)) ?>...</span>
        </p>
      </div>
      <div style="display:flex; gap:8px; flex-wrap:wrap;">
        <?php if (empty($doc['is_purged'])): ?>
          <a href="<?= Security::escape($base . '/admin/document-stream.php?doc_id=' . rawurlencode((string) $doc['document_id'])) ?>" target="_blank" rel="noopener noreferrer" class="cvms-btn cvms-btn--primary cvms-btn--sm">Open Restricted Inline Stream</a>
        <?php endif; ?>
        <a href="<?= Security::escape($base . '/admin/documents.php') ?>" class="cvms-btn cvms-btn--secondary cvms-btn--sm">Close Inspection</a>
      </div>
    </div>

    <div class="grid-2" style="gap: var(--space-5); margin-bottom: var(--space-4);">
      <div>
        <div class="pass-meta-grid" style="margin-bottom: var(--space-4);">
          <div><div class="meta-label">Entity Owner</div><div class="meta-val"><?= Security::escape((string) ($doc['visitor_name'] ?? $doc['employee_name'] ?? $doc['police_name'] ?? 'Unknown')) ?></div></div>
          <div><div class="meta-label">Reference / ID</div><div class="meta-val mono"><?= Security::escape((string) ($doc['reference_number'] ?? $doc['employee_code'] ?? $doc['service_badge_number'] ?? '—')) ?></div></div>
          <div><div class="meta-label">Verification Status</div><div class="meta-val"><?= Security::escape((string) $doc['verification_status']) ?></div></div>
          <div><div class="meta-label">Upload Status</div><div class="meta-val"><?= !empty($doc['is_purged']) ? ('PURGED (' . Security::escape((string) $doc['purged_at']) . ')') : ('VAULTED (' . number_format(((int) $doc['file_size_bytes']) / 1024, 1) . ' KB)') ?></div></div>
        </div>

        <?php if (!empty($doc['ocr_job_id'])): ?>
          <div class="cvms-table-wrap">
            <table class="cvms-table">
              <thead><tr><th>Field</th><th>OCR Extracted (<?= Security::escape((string) $doc['ocr_status']) ?>)</th><th>User Confirmed</th></tr></thead>
              <tbody>
                <tr><td>Full Name</td><td><?= Security::escape((string) ($doc['extracted_name'] ?? '—')) ?></td><td><?= Security::escape((string) ($confirmed['full_name'] ?? '—')) ?></td></tr>
                <tr><td>Masked ID</td><td class="mono"><?= Security::escape((string) ($doc['extracted_masked_id'] ?? '—')) ?></td><td class="mono"><?= Security::escape((string) ($confirmed['masked_id'] ?? $doc['visitor_masked_id'] ?? '—')) ?></td></tr>
                <tr><td>DOB / YOB</td><td class="mono"><?= Security::escape((string) ($doc['extracted_dob_or_yob'] ?? '—')) ?></td><td class="mono"><?= Security::escape((string) ($confirmed['dob_or_yob'] ?? '—')) ?></td></tr>
                <tr><td>Gender</td><td><?= Security::escape((string) ($doc['extracted_gender'] ?? '—')) ?></td><td><?= Security::escape((string) ($confirmed['gender'] ?? '—')) ?></td></tr>
              </tbody>
            </table>
          </div>
          <?php if (!empty($doc['unmasked_aadhaar_detected'])): ?>
            <div class="cvms-alert cvms-alert--danger" style="margin-top: var(--space-3);">Unmasked Aadhaar pattern flagged during OCR scan.</div>
          <?php endif; ?>
        <?php endif; ?>
      </div>

      <div>
        <?php if (empty($doc['is_purged'])): ?>
          <form method="post" action="" style="display:grid; gap: var(--space-3); margin-bottom: var(--space-4);">
            <?= Csrf::inputField() ?>
            <input type="hidden" name="action" value="verify_doc">
            <input type="hidden" name="doc_id" value="<?= Security::escape((string) $doc['document_id']) ?>">
            <div class="cvms-field">
              <label class="cvms-label" for="verification_notes">Manual Inspection Notes (Mandatory if Rejected/Unclear)</label>
              <input class="cvms-input" type="text" id="verification_notes" name="verification_notes" value="<?= Security::escape((string) ($doc['verification_notes'] ?? '')) ?>" placeholder="Visual inspection remarks">
            </div>
            <div style="display:flex; gap:8px; flex-wrap:wrap;">
              <button type="submit" name="decision" value="VERIFIED" class="cvms-btn cvms-btn--success cvms-btn--sm">Mark Visually Verified</button>
              <button type="submit" name="decision" value="REJECTED_UNCLEAR" class="cvms-btn cvms-btn--danger cvms-btn--sm">Reject as Unclear</button>
            </div>
          </form>

          <?php if ($doc['doc_scope'] === 'VISITOR'): ?>
            <form method="post" action="" style="padding-top: var(--space-3); border-top:1px solid var(--border-subtle); display:flex; gap:8px; flex-wrap:wrap; align-items:flex-end;">
              <?= Csrf::inputField() ?>
              <input type="hidden" name="action" value="purge_doc">
              <input type="hidden" name="doc_id" value="<?= Security::escape((string) $doc['document_id']) ?>">
              <div class="cvms-field" style="flex:1 1 200px;">
                <label class="cvms-label" for="purge_reason">Retention Purge Reason (Visitor Docs Only)</label>
                <input class="cvms-input" type="text" id="purge_reason" name="purge_reason" placeholder="Retention expiry or rejected app cleanup">
              </div>
              <button type="submit" class="cvms-btn cvms-btn--danger-outline cvms-btn--sm">Purge Binary</button>
            </form>
          <?php endif; ?>
        <?php endif; ?>

        <h3 style="margin: var(--space-4) 0 var(--space-2); font-size: var(--text-label);">Document Access Audit Log</h3>
        <div class="cvms-table-wrap">
          <table class="cvms-table">
            <thead><tr><th>Action</th><th>Actor</th><th>UTC Time</th></tr></thead>
            <tbody>
              <?php if ($inspectDetail['access_logs'] === []): ?>
                <tr><td colspan="3" class="cvms-hint">No access events recorded yet.</td></tr>
              <?php endif; ?>
              <?php foreach ($inspectDetail['access_logs'] as $al): ?>
                <tr>
                  <td class="mono"><?= Security::escape((string) $al['access_action']) ?></td>
                  <td><?= Security::escape((string) $al['actor_name']) ?> (<?= Security::escape((string) $al['actor_identifier']) ?>)</td>
                  <td class="mono"><?= Security::escape((string) $al['accessed_at']) ?></td>
                </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>
      </div>
    </div>
  </section>
<?php endif; ?>

<section class="cvms-card" style="margin-bottom: var(--space-5);">
  <form method="get" action="" class="grid-4" style="align-items:flex-end;">
    <div class="cvms-field">
      <label class="cvms-label" for="entity_scope">Entity Scope</label>
      <select class="cvms-select" id="entity_scope" name="entity_scope">
        <option value="">All Scopes</option>
        <?php foreach (['VISITOR', 'EMPLOYEE', 'POLICE'] as $sc): ?>
          <option value="<?= $sc ?>" <?= $filters['entity_scope'] === $sc ? 'selected' : '' ?>><?= $sc ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="cvms-field">
      <label class="cvms-label" for="doc_type_code">Document Type</label>
      <select class="cvms-select" id="doc_type_code" name="doc_type_code">
        <option value="">All Document Types</option>
        <?php foreach ($docTypes as $dt): ?>
          <option value="<?= Security::escape((string) $dt['doc_type_code']) ?>" <?= $filters['doc_type_code'] === $dt['doc_type_code'] ? 'selected' : '' ?>>
            <?= Security::escape($dt['doc_scope'] . ' · ' . $dt['display_name']) ?>
          </option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="cvms-field">
      <label class="cvms-label" for="verification_status">Verification Status</label>
      <select class="cvms-select" id="verification_status" name="verification_status">
        <option value="">All Statuses</option>
        <?php foreach (['PENDING', 'VERIFIED', 'REJECTED_UNCLEAR'] as $vs): ?>
          <option value="<?= $vs ?>" <?= $filters['verification_status'] === $vs ? 'selected' : '' ?>><?= $vs ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="cvms-field">
      <label class="cvms-label" for="ocr_status">OCR Status</label>
      <select class="cvms-select" id="ocr_status" name="ocr_status">
        <option value="">All OCR States</option>
        <?php foreach (['SUCCESS', 'PARTIAL', 'FAILED', 'SKIPPED'] as $os): ?>
          <option value="<?= $os ?>" <?= $filters['ocr_status'] === $os ? 'selected' : '' ?>><?= $os ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="cvms-field">
      <label class="cvms-label" for="q">Search Owner, Ref No, or Filename</label>
      <input class="cvms-input" type="search" id="q" name="q" value="<?= Security::escape($filters['q']) ?>">
    </div>
    <div style="display:flex; gap:8px;">
      <button type="submit" class="cvms-btn cvms-btn--primary">Filter</button>
      <a href="<?= Security::escape($base . '/admin/documents.php') ?>" class="cvms-btn cvms-btn--secondary">Reset</a>
    </div>
  </form>
</section>

<section class="cvms-card">
  <div class="cvms-card__header">
    <h2 class="cvms-card__title">Stored Document Inventory</h2>
    <span class="cvms-badge cvms-badge--neutral"><?= count($docs) ?> Documents</span>
  </div>
  <?php if ($docs === []): ?>
    <div class="cvms-empty">
      <h4>No Documents Found</h4>
      <p style="margin:0;">No vaulted documents match your active filter criteria.</p>
    </div>
  <?php else: ?>
    <div class="cvms-table-wrap">
      <table class="cvms-table">
        <thead>
          <tr>
            <th>Scope &amp; Owner</th>
            <th>Document Type</th>
            <th>Upload / Vault Status</th>
            <th>OCR Assist</th>
            <th>Verification</th>
            <th>Actions</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($docs as $d): ?>
            <?php
              $vStat = (string) $d['verification_status'];
              $vBadge = match ($vStat) {
                  'VERIFIED'         => 'cvms-badge--success',
                  'REJECTED_UNCLEAR' => 'cvms-badge--danger',
                  default            => 'cvms-badge--warn',
              };
              $ownerName = $d['visitor_name'] ?? $d['employee_name'] ?? $d['police_name'] ?? '—';
              $ownerRef = $d['reference_number'] ?? $d['employee_code'] ?? $d['service_badge_number'] ?? '—';
            ?>
            <tr>
              <td>
                <span class="cvms-badge cvms-badge--neutral"><?= Security::escape((string) $d['doc_scope']) ?></span>
                <div style="margin-top:4px;"><strong><?= Security::escape((string) $ownerName) ?></strong></div>
                <div class="cvms-hint mono"><?= Security::escape((string) $ownerRef) ?></div>
              </td>
              <td>
                <strong><?= Security::escape((string) $d['doc_type_name']) ?></strong>
                <div class="cvms-hint mono"><?= Security::escape((string) $d['original_filename_sanitized']) ?></div>
              </td>
              <td>
                <?php if (!empty($d['is_purged'])): ?>
                  <span class="cvms-badge cvms-badge--neutral">PURGED</span>
                <?php else: ?>
                  <span class="cvms-badge cvms-badge--info">VAULTED</span>
                  <div class="cvms-hint mono"><?= Security::escape((string) $d['mime_type']) ?> · <?= number_format(((int) $d['file_size_bytes']) / 1024, 1) ?> KB</div>
                <?php endif; ?>
                <div class="cvms-hint mono"><?= Security::escape((string) $d['uploaded_at']) ?></div>
              </td>
              <td>
                <?php if (!empty($d['ocr_status'])): ?>
                  <span class="cvms-badge cvms-badge--neutral"><?= Security::escape((string) $d['ocr_status']) ?></span>
                  <?php if (!empty($d['was_manually_corrected'])): ?>
                    <div class="cvms-hint">User Corrected</div>
                  <?php endif; ?>
                <?php else: ?>
                  <span class="cvms-hint">N/A</span>
                <?php endif; ?>
              </td>
              <td><span class="cvms-badge <?= $vBadge ?>"><?= Security::escape($vStat) ?></span></td>
              <td>
                <div style="display:flex; gap:6px; flex-wrap:wrap;">
                  <a href="?doc_id=<?= rawurlencode((string) $d['document_id']) ?>" class="cvms-btn cvms-btn--primary cvms-btn--sm">Inspect &amp; Verify</a>
                  <?php if (empty($d['is_purged'])): ?>
                    <a href="<?= Security::escape($base . '/admin/document-stream.php?doc_id=' . rawurlencode((string) $d['document_id'])) ?>" target="_blank" rel="noopener noreferrer" class="cvms-btn cvms-btn--secondary cvms-btn--sm">Stream</a>
                  <?php endif; ?>
                </div>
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
