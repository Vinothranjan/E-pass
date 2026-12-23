# Phase 11 Handover: 4. Database ER Diagram & Setup Guide (`evisitor_db`)

## 1. Entity-Relationship Diagram (Core Domains across 38 PostgreSQL Tables)

```mermaid
erDiagram
    users ||--o{ user_roles : "assigned"
    roles ||--o{ user_roles : "granted"
    roles ||--o{ role_permissions : "binds"
    permissions ||--o{ role_permissions : "grants"
    users ||--o{ user_sessions : "authenticates"
    users ||--o| police_profiles : "extends"
    users ||--o| employee_profiles : "extends"
    campus_gates ||--o{ police_profiles : "assigned_gate"
    visitor_categories ||--o{ visitor_applications : "categorizes"
    visit_purposes ||--o{ visitor_applications : "scopes"
    visitor_persons ||--o{ visitor_applications : "applicant / actual_visitor / pass_holder"
    visitor_applications ||--o| litigant_application_details : "has_litigant_ext"
    visitor_applications ||--o| others_application_details : "has_others_ext"
    visitor_applications ||--o| case_records : "stores_manual_case"
    visitor_applications ||--o{ application_status_history : "tracks"
    visitor_applications ||--o{ documents : "attaches"
    documents ||--o{ ocr_jobs : "extracts"
    visitor_applications ||--o{ ocr_reviews : "confirms"
    visitor_applications ||--o{ visitor_passes : "issues"
    visitor_passes ||--o{ pass_status_history : "logs_state"
    visitor_passes ||--o{ pass_downloads : "tracks_exports"
    visitor_passes ||--o{ campus_movements : "monitors"
    campus_movements ||--o| occupancy_corrections : "admin_closes"
    users ||--o{ scan_logs : "records_officer_scans"
    campus_gates ||--o{ campus_movements : "entry_exit_gate"
```

*(Complete table-by-table column specification resides in [`docs/phase-3/03-table-specifications.md`](../phase-3/03-table-specifications.md), [`database/schema.sql`](../../database/schema.sql), and migrations [`database/migrations/`](../../database/migrations/).)*

---

## 2. Database Setup & Pending Owner Migration Procedure

### Initial Provisioning (`psql` / pgAdmin as `postgres` Superuser)
1. Ensure **PostgreSQL 19.0+** is running on `127.0.0.1:5432`.
2. Create the least-privilege application role `cvms_app` and database `evisitor_db` (with `pgcrypto` extension enabled if superuser).
3. Load [`database/schema.sql`](../../database/schema.sql) and incremental migrations (`002` through `005`) cleanly under schema owner `postgres`:
   ```powershell
   & "C:\Program Files\PostgreSQL\19\bin\psql.exe" -h 127.0.0.1 -p 5432 -U postgres -d evisitor_db -f "database\schema.sql"
   ```
4. Grant schema privileges strictly as configured in [`database/schema.sql`](../../database/schema.sql) (`cvms_app` holds DML access; `DELETE`/`UPDATE` on `audit_logs`, `scan_logs`, `occupancy_corrections`, and `document_access_logs` are blocked by database triggers and privilege rules).

### Existing Installation: Required One-Time `005_manual_case_entry.sql` Migration
On the current live `evisitor_db` instance (`38` tables already populated), `cvms_app` has `rolsuper=false` and cannot run `ALTER TABLE case_records` (`SQLSTATE[42501]: must be owner of table case_records`). Before accepting Visitor Portal Litigant submissions or inspecting `case_records` in Admin/Tracking on the live host, run once as database owner **`postgres`**:

```powershell
& "C:\Program Files\PostgreSQL\19\bin\psql.exe" -h 127.0.0.1 -p 5432 -U postgres -d evisitor_db -f "database\migrations\005_manual_case_entry.sql"
```

*(Alternatively, open [`database/migrations/005_manual_case_entry.sql`](../../database/migrations/005_manual_case_entry.sql) in pgAdmin 4 connected as `postgres` and execute F5. It runs inside `BEGIN; ... COMMIT;`, preserves existing rows non-destructively, and sets `verification_status` + new manual-case columns.)*

### Super Admin Bootstrap
Provision the initial `SUPER_ADMIN` cleanly via CLI using [`scripts/seed_super_admin.php`](../../scripts/seed_super_admin.php) (`C:\xampp\php\php.exe scripts/seed_super_admin.php`). Public registration for Admin accounts is intentionally disabled.
