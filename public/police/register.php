<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';

use Cvms\Auth\AuthException;
use Cvms\Core\Csrf;
use Cvms\Core\Layout;
use Cvms\Core\Security;
use Cvms\Core\View;

try {
    $c = cvms_container();
    $base = Security::baseUrl($c['config']);
    $c['sessions']->startPhpSession();

    $error = null;
    $created = null;
    $form = [
        'full_name'            => trim((string) ($_POST['full_name'] ?? '')),
        'service_badge_number' => trim((string) ($_POST['service_badge_number'] ?? '')),
        'rank_title'           => trim((string) ($_POST['rank_title'] ?? '')),
        'station_or_unit'      => trim((string) ($_POST['station_or_unit'] ?? '')),
        'email'                => trim((string) ($_POST['email'] ?? '')),
        'mobile_number'        => trim((string) ($_POST['mobile_number'] ?? '')),
    ];

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        try {
            $c['middleware']->requireCsrf($_POST['csrf_token'] ?? null);
            $serviceDoc = $_FILES['service_doc'] ?? null;
            $created = $c['policeReg']->register($_POST, $serviceDoc, true);
        } catch (AuthException $ae) {
            http_response_code($ae->httpCode() >= 400 ? $ae->httpCode() : 403);
            $error = $ae->getMessage();
        } catch (InvalidArgumentException $ie) {
            http_response_code(422);
            $error = $ie->getMessage();
        }
    }

    Layout::renderHead('Police Registration', $base . '/assets');
    Layout::renderPublicHeader($base . '/index.php', 'Police Officer Registration (M-8)', [
        ['href' => $base . '/police/login.php', 'label' => 'Police Login', 'class' => 'cvms-btn cvms-btn--secondary cvms-btn--sm'],
    ]);
?>
<main id="main-content" class="police-main" style="max-width:720px;">
  <div class="cvms-card">
    <div class="cvms-card__header">
      <div>
        <h1 class="cvms-card__title" style="font-size: var(--text-h2);">Police Officer Account Request</h1>
        <p class="cvms-card__subtitle">Registration stays inactive (PENDING_VERIFICATION) until manually approved by an Admin (M-19).</p>
      </div>
      <span class="cvms-badge cvms-badge--warn">Admin Verification Required</span>
    </div>

    <?php if ($error !== null): ?>
      <div class="cvms-alert cvms-alert--danger" role="alert" style="margin-bottom: var(--space-4);">
        <div>
          <span class="cvms-alert__title">Registration Validation Error</span>
          <?= Security::escape($error) ?>
        </div>
      </div>
    <?php endif; ?>

    <div id="police-reg-client-alert" class="cvms-alert cvms-alert--danger is-hidden" role="alert" style="margin-bottom: var(--space-4);">
      <div>
        <span class="cvms-alert__title">Please Fix Registration Details</span>
        <span id="police-reg-client-alert-msg"></span>
      </div>
    </div>

    <?php if ($created !== null): ?>
      <div class="cvms-alert cvms-alert--success" style="margin-bottom: var(--space-4);">
        <div>
          <span class="cvms-alert__title">Police Registration Request Submitted</span>
          Your account status is <strong><?= Security::escape($created['status']) ?></strong>. Login remains disabled until an Administrator verifies and activates your account.
        </div>
      </div>
      <a class="cvms-btn cvms-btn--primary" href="<?= Security::escape($base . '/police/login.php') ?>">Go to Police Login</a>
    <?php else: ?>
      <form id="police-register-form" method="post" action="" enctype="multipart/form-data">
        <?= Csrf::inputField() ?>
        <div class="grid-2" style="margin-bottom: var(--space-4);">
          <div class="cvms-field">
            <label class="cvms-label" for="pol_full_name">Full Name <span class="cvms-required">*</span></label>
            <input class="cvms-input" id="pol_full_name" name="full_name" type="text" value="<?= Security::escape($form['full_name']) ?>" required>
          </div>
          <div class="cvms-field">
            <label class="cvms-label" for="pol_badge_number">Service / Badge Number <span class="cvms-required">*</span></label>
            <input class="cvms-input mono" id="pol_badge_number" name="service_badge_number" type="text" value="<?= Security::escape($form['service_badge_number']) ?>" required>
          </div>
          <div class="cvms-field">
            <label class="cvms-label" for="pol_rank_title">Rank <span class="cvms-required">*</span></label>
            <input class="cvms-input" id="pol_rank_title" name="rank_title" type="text" value="<?= Security::escape($form['rank_title']) ?>" required>
          </div>
          <div class="cvms-field">
            <label class="cvms-label" for="pol_station_unit">Police Station / Security Unit <span class="cvms-required">*</span></label>
            <input class="cvms-input" id="pol_station_unit" name="station_or_unit" type="text" value="<?= Security::escape($form['station_or_unit']) ?>" required>
          </div>
          <div class="cvms-field">
            <label class="cvms-label" for="pol_email">Official Email <span class="cvms-required">*</span></label>
            <input class="cvms-input" id="pol_email" name="email" type="email" value="<?= Security::escape($form['email']) ?>" required>
          </div>
          <div class="cvms-field">
            <label class="cvms-label" for="pol_mobile_number">Mobile Number <span class="cvms-required">*</span></label>
            <input class="cvms-input mono" id="pol_mobile_number" name="mobile_number" type="tel" value="<?= Security::escape($form['mobile_number']) ?>" required>
          </div>
          <div class="cvms-field">
            <label class="cvms-label" for="pol_reg_password">Password <span class="cvms-required">*</span></label>
            <div style="display:flex; gap:8px;">
              <input class="cvms-input" id="pol_reg_password" name="password" type="password" autocomplete="new-password" required>
              <button type="button" class="cvms-btn cvms-btn--secondary cvms-btn--sm" data-toggle-password="pol_reg_password">Show</button>
            </div>
            <span class="cvms-hint">Min 8 characters with uppercase (A-Z), lowercase (a-z), number (0-9), and special character.</span>
            <div id="pol-reg-password-error" class="cvms-error-msg is-hidden" role="alert"></div>
          </div>
          <div class="cvms-field">
            <label class="cvms-label" for="pol_reg_confirm_password">Confirm Password <span class="cvms-required">*</span></label>
            <div style="display:flex; gap:8px;">
              <input class="cvms-input" id="pol_reg_confirm_password" name="confirm_password" type="password" autocomplete="new-password" required>
              <button type="button" class="cvms-btn cvms-btn--secondary cvms-btn--sm" data-toggle-password="pol_reg_confirm_password">Show</button>
            </div>
            <div id="pol-reg-confirm-error" class="cvms-error-msg is-hidden" role="alert"></div>
          </div>
        </div>
        <div class="cvms-field" style="margin-bottom: var(--space-5);">
          <label class="cvms-label" for="pol_service_doc">Optional Service ID Document (JPG / PNG / PDF, max 5MB)</label>
          <input class="cvms-input" id="pol_service_doc" name="service_doc" type="file" accept=".jpg,.jpeg,.png,.pdf">
        </div>
        <button type="submit" id="btn-police-register" class="cvms-btn cvms-btn--primary">Submit Registration for Admin Verification</button>
      </form>
    <?php endif; ?>
  </div>
</main>
<?php
    Layout::renderFooter($base . '/assets');
} catch (Throwable $e) {
    $debug = isset($c['config']['app']['debug']) ? (bool) $c['config']['app']['debug'] : false;
    View::renderFatalError($e, $debug, '../index.php');
}
