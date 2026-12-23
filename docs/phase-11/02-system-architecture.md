# Phase 11 Handover: 2. System Architecture Document

## 1. High-Level Multi-Portal Architecture

CVMS enforces strict separation between public-facing PHP entrypoints (`public/`) and non-webroot core logic, environment credentials, SQL schemas, and uploaded documents (`src/`, `config/`, `database/`, `storage/`).

```mermaid
flowchart TB
    subgraph Client ["Client Browsers / Gate Devices (HTTPS :443)"]
        VIS["Visitor Browser"]
        POL["Police Gate Device (Camera / QR)"]
        ADM["Admin Console Browser"]
    end

    subgraph WebRoot ["Apache DocumentRoot Subpath: /E-visitor pass/public/"]
        VP["Visitor Entrypoints (M-1..M-7)"]
        PP["Police Entrypoints (M-8..M-12)"]
        AP["Admin & Auth Entrypoints (M-13..M-23)"]
        STAT["Static Assets CSS/JS (Strict CSP)"]
    end

    subgraph Core ["Protected Non-Webroot Application Layer (403 Denied via .htaccess)"]
        CONT["src/bootstrap.php Service Container (35 Services)"]
        AUTH["Auth / RBAC / SessionManager / Csrf (M-23)"]
        VSVC["VisitorReg + ManualCaseService + VisitorDocs (M-2..M-5, M-24, M-25)"]
        PSVC["PassGen + QrToken + Pdf/QrEncoder (M-6, M-26)"]
        GSVC["GateScan + ScanHistory (M-9..M-12, M-15, M-16)"]
        ASVC["AdminAnalytics + DocGov + Settings + Audit (M-13..M-22)"]
        VAULT["storage/vault/ & storage/staging/ & storage/logs/ & storage/backups/"]
    end

    PG[("PostgreSQL 19 (evisitor_db · 127.0.0.1:5432 · 38 Tables)")]

    VIS -->|HTTPS| VP
    POL -->|HTTPS| PP
    ADM -->|HTTPS| AP
    VP --> CONT
    PP --> CONT
    AP --> CONT
    CONT --> AUTH
    CONT --> VSVC
    CONT --> PSVC
    CONT --> GSVC
    CONT --> ASVC
    VSVC --> VAULT
    ASVC -->|Restricted Stream| VAULT
    AUTH --> PG
    VSVC --> PG
    PSVC --> PG
    GSVC --> PG
    ASVC --> PG
```

---

## 2. Security & Runtime Architecture Controls

| Control Layer | Implementation |
|---|---|
| **Apache Directory Lockdown** | Root [`.htaccess`](../../.htaccess), [`public/.htaccess`](../../public/.htaccess) (`Options -Indexes`, HTTP→HTTPS `307` upgrade), plus `Require all denied` in [`config/.htaccess`](../../config/.htaccess), [`src/.htaccess`](../../src/.htaccess), [`database/.htaccess`](../../database/.htaccess), [`scripts/.htaccess`](../../scripts/.htaccess), [`tests/.htaccess`](../../tests/.htaccess), [`docs/.htaccess`](../../docs/.htaccess), and [`storage/.htaccess`](../../storage/.htaccess). |
| **HTTP Security Headers & Strict CSP** | Emitted automatically via [`Security::sendSecurityHeaders()`](../../src/Core/Security.php): `default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data: blob:; form-action 'self'; frame-ancestors 'none'; base-uri 'self'`, `X-Frame-Options: DENY`, `X-Content-Type-Options: nosniff`, `Permissions-Policy: camera=(self)`. Zero inline JS across templates. |
| **Session & Cookie Hardening** | [`SessionManager`](../../src/Auth/SessionManager.php) stores SHA-256 session token hashes in PostgreSQL `user_sessions`, binds `HttpOnly`, `SameSite=Lax`, and `Secure=true` cookies (`SESSION_SECURE_COOKIE=true`), enforces idle/absolute timeouts, and invalidates stale sessions immediately via `session_version` increments upon deactivation or password reset. |
| **Cryptographic Pass QR Tokens (`M-26`)** | [`QrTokenService`](../../src/Pass/QrTokenService.php) mints `CVMS1.<uuidv4>.<hmac_sha256>` strings backed by a 64-hex `QR_HMAC_SECRET` in [`config/.env`](../../config/.env), encoding zero visitor PII inside the QR matrix. |
| **Non-Webroot Document Vault (`M-28`)** | [`DocumentVault`](../../src/Core/DocumentVault.php) inspects magic bytes (`finfo`), verifies images via `getimagesizefromstring()`, stores uploads outside webroot with UUID filenames, logs SHA-256 checksums, and delivers previews strictly through CSRF/RBAC-guarded streaming ([`document-stream.php`](../../public/admin/document-stream.php), [`staged-preview.php`](../../public/visitor/staged-preview.php)). |
| **Error Suppression & Non-Webroot Logs** | [`src/bootstrap.php`](../../src/bootstrap.php) disables `display_errors` in `production` (`APP_DEBUG=false`), logs PHP errors to `storage/logs/php_errors.log`, and renders generic `500`/`503` UIs through [`View::renderFatalError()`](../../src/Core/View.php). |
