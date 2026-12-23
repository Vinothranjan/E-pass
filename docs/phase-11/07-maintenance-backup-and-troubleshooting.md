# Phase 11 Handover: 7. Maintenance, Backup & Recovery, and Troubleshooting Guide

---

## 1. Routine Maintenance Operations

- **Log Monitoring:** Periodically review Apache error logs (`C:\xampp\apache\logs\error_log`) and application PHP error logs (`storage/logs/php_errors.log`). Both live outside the public webroot.
- **Maintenance Mode Toggle (`M-22`):** Before performing schema updates or server reboots, enable `campus.maintenance_mode = true` in Admin Settings ([`public/admin/settings.php`](../../public/admin/settings.php)) so new registrations display HTTP `503` maintenance notice cleanly while Police gate scanning and existing pass tracking keep running.
- **Visitor Document Retention Purge (`M-17`):** Use the Admin Document Governance console to purge expired visitor ID binaries older than `doc.visitor_retention_days` (`90` days default) — database metadata and checksums remain intact while employees' organizational authorization documents stay protected from retention purging.

---

## 2. Backup & Recovery Guide

### Automated Database Backup (`scripts/backup_db.ps1`)
Creates compressed PostgreSQL custom archive (`.dump`), plain SQL backup (`.sql`), and SHA-256 checksum inside [`storage/backups/`](../../storage/backups) (web-denied via [`storage/.htaccess`](../../storage/.htaccess)), pruning archives older than `-RetainDays` (default `14`):

```powershell
powershell -ExecutionPolicy Bypass -File "c:\xampp\htdocs\E-visitor pass\scripts\backup_db.ps1" -RetainDays 14
```

*(Schedule nightly via Windows Task Scheduler running under a service account with read access to `config/.env` and write access to `storage/backups/`, and copy `storage/vault/` alongside DB dumps so vaulted documents stay synchronized with `documents.storage_relative_path` rows.)*

### Backup Verification & Recovery (`scripts/verify_backup_restore.ps1`)
Verify archive checksum and `pg_restore` table-of-contents anytime:
```powershell
powershell -ExecutionPolicy Bypass -File "c:\xampp\htdocs\E-visitor pass\scripts\verify_backup_restore.ps1"
```

Perform an isolated test restore validation into a temporary database (requires DBA user with `CREATEDB` such as `postgres`):
```powershell
powershell -ExecutionPolicy Bypass -File "c:\xampp\htdocs\E-visitor pass\scripts\verify_backup_restore.ps1" -TestLiveRestore -AdminDbUser postgres
```

Full Disaster Recovery (as `postgres`):
```powershell
& "C:\Program Files\PostgreSQL\19\bin\pg_restore.exe" -h 127.0.0.1 -p 5432 -U postgres -d evisitor_db --clean --if-exists "storage\backups\evisitor_db_<STAMP>.dump"
```

---

## 3. Troubleshooting Guide

| Symptom | Root Cause | Resolution |
|---|---|---|
| **`500 — System Error` on `/admin/visitors.php` or Visitor submit** | Pending [`005_manual_case_entry.sql`](../../database/migrations/005_manual_case_entry.sql) owner migration on `case_records` (`column cr.verification_status does not exist`). | Execute `005_manual_case_entry.sql` once in `psql` / pgAdmin connected as schema owner `postgres`. |
| **`503 — Service Unavailable`** | PostgreSQL `19` stopped or unreachable on `127.0.0.1:5432`, or `pdo_pgsql` disabled in `php.ini`. | Start PostgreSQL Windows service and verify `extension=pdo_pgsql` in `C:\xampp\php\php.ini`; restart Apache. |
| **`Security token expired or invalid` (`403`) on form POST** | Accessing over plain HTTP instead of HTTPS when `SESSION_SECURE_COOKIE=true`, or expired tab session. | Access via `https://localhost/E-visitor%20pass/public/` ([`public/.htaccess`](../../public/.htaccess) auto-redirects `http://` -> `https://`); reload form. |
| **Camera fails in Police QR Scanner (`M-9`)** | Browser permission denied, device lacks camera, or accessed over non-localhost HTTP. | Ensure HTTPS (`:443`) on LAN IPs, allow camera permission, or switch to the **Manual QR / Pass No** input card cleanly. |
| **OCR extracts blank fields (`M-25`)** | Local `tesseract.exe` binary not installed or `TESSERACT_PATH` unset in [`config/.env`](../../config/.env). | Expected graceful degradation: review & enter name/masked ID manually on the right-hand review panel and check confirmation. |
| **403 Forbidden on config/docs/storage URLs** | Intentional security defense (`.htaccess` lockdown). | Public access belongs strictly under `/E-visitor%20pass/public/`. |
