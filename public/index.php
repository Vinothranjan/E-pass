<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/bootstrap.php';

use Cvms\Core\Layout;
use Cvms\Core\Security;
use Cvms\Core\View;

try {
    $c = cvms_container();
    $config = $c['config'];
    $base = Security::baseUrl($config);
    $publicSettings = $c['settings']->getPublicSettings();
    $courtName = (string) ($publicSettings['campus.court_name'] ?? 'District & Sessions Court Campus');
    $openTime = (string) ($publicSettings['campus.open_time'] ?? '09:30');
    $closeTime = (string) ($publicSettings['campus.close_time'] ?? '17:30');
    $maintenanceMode = $c['settings']->getBool('campus.maintenance_mode', false);

    Layout::renderHead('Court Visitor Management System', $base . '/assets');
    Layout::renderPublicHeader($base . '/index.php', $courtName, [
        ['href' => $base . '/visitor/select-category.php', 'label' => 'Apply for Pass', 'class' => 'cvms-btn cvms-btn--primary cvms-btn--sm'],
        ['href' => $base . '/visitor/track.php', 'label' => 'Track Application', 'class' => 'cvms-btn cvms-btn--secondary cvms-btn--sm'],
        ['href' => $base . '/visitor/index.php', 'label' => 'Visitor Portal', 'class' => 'cvms-btn cvms-btn--secondary cvms-btn--sm'],
        ['href' => $base . '/visitor-guidelines.php', 'label' => 'Visitor Guidelines', 'class' => 'cvms-btn cvms-btn--secondary cvms-btn--sm'],
    ]);
?>
<main id="main-content" class="visitor-main visitor-main--wide">
  <?php if ($maintenanceMode): ?>
    <div class="cvms-alert cvms-alert--warn" role="status" style="margin-bottom: var(--space-4);">
      <div>
        <span class="cvms-alert__title">System maintenance in progress</span>
        New visitor pass registrations are temporarily paused by Court Administration. Existing application tracking and issued-pass validation remain subject to their current availability.
      </div>
    </div>
  <?php endif; ?>

  <div class="cvms-alert cvms-alert--info" role="note" style="margin-bottom: var(--space-4);">
    <div>
      <span class="cvms-alert__title">Campus hours: <?= Security::escape($openTime) ?> – <?= Security::escape($closeTime) ?></span>
      Entry and exit records relate to designated campus gates. They do not represent tracking inside individual courtrooms.
    </div>
  </div>

  <div class="public-intro">
    <section class="public-hero" aria-labelledby="publicHeroTitle">
      <span class="public-eyebrow">Digital Court Visitor Services</span>
      <h1 id="publicHeroTitle"><?= Security::escape($courtName) ?></h1>
      <p>Use the Court Visitor Management System to submit visitor details, provide the required identity documents, and follow the status of your visitor pass application.</p>
      <div class="public-hero-actions">
        <a href="<?= Security::escape($base . '/visitor/select-category.php') ?>" class="cvms-btn cvms-btn--primary">Apply for Visitor Pass <span aria-hidden="true">→</span></a>
        <a href="<?= Security::escape($base . '/visitor/track.php') ?>" class="cvms-btn cvms-btn--secondary">Track an Application</a>
      </div>
    </section>

    <aside class="public-staff-panel" aria-labelledby="staffPortalTitle">
      <p class="public-section-kicker">Authorized access</p>
      <h2 class="public-section-title" id="staffPortalTitle">Staff &amp; Officer Portals</h2>
      <p style="margin:8px 0 0;color:var(--color-slate-600);font-size:12px;line-height:1.55;">Secure sign-in for approved personnel. Access is controlled by assigned roles and permissions.</p>
      <div class="public-staff-links">
        <a href="<?= Security::escape($base . '/police/login.php') ?>"><span>Police Gate Terminal</span><span aria-hidden="true">→</span></a>
        <a href="<?= Security::escape($base . '/employee/login.php') ?>"><span>Court Employee Portal</span><span aria-hidden="true">→</span></a>
        <a href="<?= Security::escape($base . '/admin/login.php') ?>"><span>Administration Portal</span><span aria-hidden="true">→</span></a>
      </div>
    </aside>
  </div>

  <section class="public-info-strip" aria-label="Visitor service information">
    <div class="public-info-item"><span class="public-info-icon" aria-hidden="true">01</span><div><strong>Apply online</strong><span>Select the visitor category and enter the required details.</span></div></div>
    <div class="public-info-item"><span class="public-info-icon" aria-hidden="true">02</span><div><strong>Submit identification</strong><span>Upload the identity document requested by the application.</span></div></div>
    <div class="public-info-item"><span class="public-info-icon" aria-hidden="true">03</span><div><strong>Track your application</strong><span>Use your application reference to check the available status.</span></div></div>
  </section>

  <section aria-labelledby="visitorServicesTitle">
    <p class="public-section-kicker">Online services</p>
    <h2 class="public-section-title" id="visitorServicesTitle">Visitor Services</h2>
    <div class="public-service-grid">
      <a class="public-service-card" href="<?= Security::escape($base . '/visitor/select-category.php') ?>"><span class="service-number">SERVICE 01</span><strong>New Visitor Application</strong><span>Choose the applicable visitor category and begin registration.</span></a>
      <a class="public-service-card" href="<?= Security::escape($base . '/visitor/track.php') ?>"><span class="service-number">SERVICE 02</span><strong>Application Tracking</strong><span>Check the current status using your application reference.</span></a>
      <a class="public-service-card" href="<?= Security::escape($base . '/visitor-guidelines.php') ?>"><span class="service-number">SERVICE 03</span><strong>Visitor Guidelines</strong><span>Review the application process, document preparation and gate verification guidance.</span></a>
    </div>
  </section>

  <section class="public-process" aria-labelledby="processTitle">
    <p class="public-section-kicker">Application process</p>
    <h2 class="public-section-title" id="processTitle">How the online application works</h2>
    <div class="public-process-steps">
      <div class="public-process-step"><b>1</b><strong>Select category</strong><span>Choose the visitor category that matches your purpose.</span></div>
      <div class="public-process-step"><b>2</b><strong>Enter details</strong><span>Complete the registration form with accurate information.</span></div>
      <div class="public-process-step"><b>3</b><strong>Upload documents</strong><span>Provide the required identity document for verification.</span></div>
      <div class="public-process-step"><b>4</b><strong>Track the result</strong><span>Check the application status and access the pass when issued.</span></div>
    </div>
  </section>
</main>
<?php
    Layout::renderFooter($base . '/assets');
} catch (Throwable $e) {
    $config = $config ?? ['app' => ['debug' => false]];
    View::renderFatalError($e, (bool) ($config['app']['debug'] ?? false), 'index.php');
}
