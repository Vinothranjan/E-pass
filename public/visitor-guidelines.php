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
    $settings = $c['settings']->getPublicSettings();
    $courtName = (string) ($settings['campus.court_name'] ?? 'Court Campus');

    Layout::renderHead('Visitor Guidelines', $base . '/assets');
    Layout::renderPublicHeader($base . '/index.php', $courtName, [
        ['href' => $base . '/index.php', 'label' => 'Home', 'class' => 'cvms-btn cvms-btn--secondary cvms-btn--sm'],
        ['href' => $base . '/visitor/select-category.php', 'label' => 'Apply for Pass', 'class' => 'cvms-btn cvms-btn--primary cvms-btn--sm'],
        ['href' => $base . '/visitor/track.php', 'label' => 'Track Application', 'class' => 'cvms-btn cvms-btn--secondary cvms-btn--sm'],
    ]);
?>
<main id="main-content" class="visitor-main visitor-main--wide guidelines-page">
  <header class="guidelines-hero">
    <span class="public-eyebrow">Public information</span>
    <h1>Visitor Guidelines</h1>
    <p>Information to help visitors prepare an application and understand the digital pass process at <?= Security::escape($courtName) ?>.</p>
    <div class="public-hero-actions">
      <a class="cvms-btn cvms-btn--primary" href="<?= Security::escape($base . '/visitor/select-category.php') ?>">Start an application</a>
      <a class="cvms-btn cvms-btn--secondary" href="<?= Security::escape($base . '/visitor/track.php') ?>">Track an application</a>
    </div>
  </header>

  <section class="guidelines-grid" aria-label="Visitor application guidance">
    <article class="cvms-card guidelines-card">
      <span class="guidelines-number">01</span>
      <h2>Choose the correct category</h2>
      <p>Select the category that best matches the purpose of your visit. If you are unsure, check the descriptions on the category selection page before continuing.</p>
    </article>
    <article class="cvms-card guidelines-card">
      <span class="guidelines-number">02</span>
      <h2>Enter accurate details</h2>
      <p>Provide your name, contact information and visit-related details carefully. Use the information requested by the form and review it before submission.</p>
    </article>
    <article class="cvms-card guidelines-card">
      <span class="guidelines-number">03</span>
      <h2>Prepare your identity document</h2>
      <p>Upload an accepted identity document in a file format and size shown by the application. Ensure the image is clear and all required information is readable.</p>
    </article>
    <article class="cvms-card guidelines-card">
      <span class="guidelines-number">04</span>
      <h2>Keep your reference number</h2>
      <p>After submission, retain the application reference number. The tracking page may also ask for the mobile number registered with the application.</p>
    </article>
    <article class="cvms-card guidelines-card">
      <span class="guidelines-number">05</span>
      <h2>Present your pass at the gate</h2>
      <p>If a pass is issued, keep it available for gate verification. Staff may also ask to inspect the original identity document used for the application.</p>
    </article>
    <article class="cvms-card guidelines-card">
      <span class="guidelines-number">06</span>
      <h2>Follow campus instructions</h2>
      <p>Follow the directions of authorized court and security personnel. A visitor pass does not override campus security procedures or other applicable court instructions.</p>
    </article>
  </section>

  <section class="cvms-card guidelines-notice" aria-labelledby="privacyNoticeTitle">
    <h2 id="privacyNoticeTitle">Important information</h2>
    <ul>
      <li>Submit only accurate information and documents belonging to you or that you are authorized to submit.</li>
      <li>Do not share your application reference, pass QR code or other personal information publicly.</li>
      <li>Application submission does not by itself guarantee entry. Entry remains subject to pass validity and on-site verification.</li>
      <li>For campus-specific rules, permitted items, timings or assistance, follow the latest instructions issued by the court administration and on-site personnel.</li>
    </ul>
    <p class="guidelines-disclaimer">This page provides general guidance for using the visitor management system. It does not create or replace official court rules, security directions or administrative notices.</p>
  </section>

  <section class="guidelines-cta">
    <div><h2>Ready to continue?</h2><p>Choose your visitor category to begin the application.</p></div>
    <a class="cvms-btn cvms-btn--primary" href="<?= Security::escape($base . '/visitor/select-category.php') ?>">Apply for Visitor Pass</a>
  </section>
</main>
<?php
    Layout::renderFooter($base . '/assets');
} catch (Throwable $e) {
    $config = $config ?? ['app' => ['debug' => false]];
    View::renderFatalError($e, (bool) ($config['app']['debug'] ?? false), 'visitor-guidelines.php');
}
