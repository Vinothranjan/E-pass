# Phase 11 Handover: 5. Installation & Configuration Guide

## 1. Prerequisites & Verified Runtime Stack

- **Operating System:** Windows 11 (x64)
- **Web Server & PHP:** XAMPP with Apache `2.4.71` (`mod_ssl`, `mod_rewrite`, `mod_authz_core`) and PHP `8.3.37`
- **Database:** PostgreSQL `19.0` listening on `127.0.0.1:5432`
- **Required PHP Extensions (`C:\xampp\php\php.ini`):** `pdo_pgsql`, `pgsql`, `fileinfo`, `openssl`, `mbstring` *(note: `gd` and `tesseract.exe` are optional; QR PNG/SVG/PDF renderers are pure-PHP)*

---

## 2. Step-by-Step Installation & Hardening Checklist

1. **Deploy Project Directory:**
   Place source tree at `c:\xampp\htdocs\E-visitor pass\`. Ensure Apache serves over TLS (`https://localhost/E-visitor%20pass/public/`).
2. **Verify Apache Directory Lockdown:**
   Confirm `AllowOverride All` is enabled in Apache for `c:\xampp\htdocs`, activating root [`.htaccess`](../../.htaccess), HTTPS upgrade in [`public/.htaccess`](../../public/.htaccess), and `Require all denied` protections across `config/`, `src/`, `database/`, `scripts/`, `tests/`, `docs/`, and `storage/`.
3. **Configure Environment (`config/.env`):**
   Copy [`config/.env.example`](../../config/.env.example) to [`config/.env`](../../config/.env) and set production values (never commit `config/.env` to VCS).
4. **Provision & Migrate PostgreSQL (`evisitor_db`):**
   Execute [`database/schema.sql`](../../database/schema.sql) and pending migrations (e.g., [`005_manual_case_entry.sql`](../../database/migrations/005_manual_case_entry.sql)) as PostgreSQL owner `postgres`.
5. **Bootstrap First Super Admin:**
   Execute `C:\xampp\php\php.exe scripts/seed_super_admin.php` from a local terminal.
6. **Configure Storage Permissions & Logs:**
   Ensure [`storage/vault/`](../../storage/vault), [`storage/staging/`](../../storage/staging), [`storage/logs/`](../../storage/logs), and [`storage/backups/`](../../storage/backups) are writable by the Apache/PHP service user and return HTTP `403 Forbidden` over the web.

---

## 3. Configuration Reference ([`config/.env`](../../config/.env) & [`config/app.php`](../../config/app.php))

| Key | Production Setting | Purpose & Notes |
|---|---|---|
| `APP_ENV` | `production` | Disables development conveniences such as password reset link tokens on UI (`forgot-password.php`). |
| `APP_DEBUG` | `false` | Suppresses PHP error details on screen and renders generic `500`/`503` UI pages cleanly. |
| `APP_TIMEZONE` | `Asia/Kolkata` | Application display timezone while PostgreSQL connections execute `SET TIME ZONE 'UTC'`. |
| `APP_BASE_URL` | `/E-visitor%20pass/public` | Base URL subpath under `https://localhost`. |
| `DB_DRIVER` / `HOST` / `PORT` / `NAME` / `USER` / `PASS` | `pgsql` / `127.0.0.1` / `5432` / `evisitor_db` / `cvms_app` / `<env secret>` | Least-privilege PostgreSQL connection parameters loaded exclusively by [`config/app.php`](../../config/app.php). |
| `SESSION_NAME` | `CVMS_SESSID` | Custom hardened PHP session cookie name. |
| `SESSION_SECURE_COOKIE` | `true` | Restricts session cookie transmission strictly to HTTPS (`HttpOnly=true`, `SameSite=Lax`). |
| `SESSION_IDLE_MINUTES` / `ABSOLUTE_MINUTES` | `30` / `480` | Enforced against `user_sessions` DB timestamps. |
| `VAULT_ROOT_PATH` / `STAGING_ROOT_PATH` | `../storage/vault` / `../storage/staging` | Non-webroot file vault storage paths. |
| `QR_KEY_VERSION` / `QR_HMAC_SECRET` | `CVMS1` / `<64-char random hex>` | Cryptographic key material for `M-26` QR tokens (never stored in code or DB). |
| `OCR_ENGINE` / `TESSERACT_PATH` | `tesseract` / *(optional path)* | Graceful fallback to manual visitor review when executable is absent. |
