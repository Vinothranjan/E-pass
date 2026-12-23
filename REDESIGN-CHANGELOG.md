# E-Visitor Pass — Institutional UI Refresh

## Scope
This is a presentation-layer refresh of the existing PHP/PostgreSQL Court Visitor Management System. Existing service classes, database schema, route structure, authentication and QR/OCR workflows have been retained.

## Changes in this delivery
- Reworked the public homepage into an institutional visitor-services landing page.
- Reorganized homepage content around visitor application, application tracking, staff access and a clear application-process explanation.
- Updated shared public footer so public-facing pages have consistent navigation and institutional styling.
- Extended the existing Civic Slate & Judicial Brass CSS system with responsive public-portal components.
- Added consistent form focus, table-header, row-hover and small-screen refinements.
- Kept all existing PHP routes and service modules in place.

## Important deployment notes
- This archive intentionally excludes `.git`, `config/.env`, runtime uploaded documents, database backups, the local QR secret key and runtime logs. These may contain credentials, personal information or deployment-specific secrets.
- Create `config/.env` from `config/.env.example` and supply deployment-specific values securely.
- Restore or provision the database using the documented migrations and schema. Do not use a development backup from the source archive as a production database.
- The source project's readiness report records a pending DBA migration (`005_manual_case_entry.sql`) and outstanding live integration checks. Resolve these before production deployment.
- PHP syntax checks passed for all 96 PHP files in this delivery. This is not a substitute for PostgreSQL integration, browser, camera, OCR, mail/SMS or end-to-end testing.

## Files primarily changed
- `public/index.php`
- `src/Core/Layout.php`
- `public/assets/css/portals.css`

## Design direction
Institutional navy, white, slate and restrained brass accents. The visual direction is inspired by public-sector judicial website information architecture; it does not reproduce or claim official court branding.

## Release 2 — Portal-wide refinement
- Refined shared public, visitor, police and admin portal presentation using the existing design tokens.
- Added skip-to-content navigation, theme metadata and main-content landmarks for keyboard accessibility.
- Refined visitor form cards, stepper, input focus states, badges, tables and mobile layouts.
- Refined admin sidebar, active navigation, workspace and responsive content spacing.
- Refined police gate navigation and workstation layout while retaining scanner-oriented hierarchy.
- Added reduced-motion support and consistent focus visibility.
- No database schema, authentication service, QR validation, OCR service, route or business-rule changes were made in this release.

## Release 2 verification
- PHP syntax lint: 96 PHP files, no syntax errors.
- Browser-based visual testing, live PostgreSQL integration, camera scanner, OCR and notification delivery remain unverified in this environment.

## Release 3 — Screen-level visitor, gate and pass refinement
- Refined visitor category selection, registration controls, document upload affordances and inline guidance.
- Reworked the browser pass preview hierarchy with a stronger institutional banner, clearer metadata grouping and improved print layout.
- Redesigned the PDF pass composition with a formal navy/brass header, structured visitor metadata, dedicated QR panel and clearer gate instructions.
- QR payload generation and validation are unchanged; the existing signed token remains the only QR content.
- Refined the police scanner workspace with a more legible camera viewfinder, stronger operational grouping and clearer confirmation controls.
- Refined admin record tables, table headers, row interaction and filter controls.
- Added small-screen and print-specific styling for the pass preview.
- No database schema, service, route, authentication or business-rule changes were made.

## Release 3 verification
- PHP syntax lint is required across the full project after packaging.
- PDF output generation and QR scanning should be exercised against a configured application/database before deployment.
- Browser-based visual testing and live PostgreSQL, camera, OCR and notification integration remain deployment-environment checks.

## Release 4 — Public guidance and final non-database polish
- Added a public Visitor Guidelines page with application preparation, document upload, reference-number, pass presentation and campus-instruction guidance.
- Added links to Visitor Guidelines from the public homepage and shared public footer.
- Replaced the third homepage service tile with the new visitor-guidance destination.
- Added responsive layouts for the guidance cards and call-to-action area.
- Improved focus-visible styling and small-screen navigation/table overflow handling across portals.
- PostgreSQL schema, migrations, database credentials and database-dependent behaviour were intentionally left unchanged at the user's request.

## Release 4 verification
- PHP syntax lint: 97 PHP files, no syntax errors.
- ZIP archive integrity: verified after packaging.
- PostgreSQL integration, browser visual tests, camera QR scanning, OCR execution and notification delivery are not claimed as verified and remain for the user's later environment-specific testing.
