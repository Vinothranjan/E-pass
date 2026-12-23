<?php
declare(strict_types=1);

namespace Cvms\Admin;

use Cvms\Auth\AuthException;
use Cvms\Auth\RbacService;
use Cvms\Core\AuditLogger;
use Cvms\Core\Database;
use Cvms\Core\Security;
use InvalidArgumentException;
use PDO;
use RuntimeException;

/**
 * Validated, audit-logged System Settings & Campus Gate Registry service (M-22).
 * Protects locked compliance invariants, restricts sensitive settings by permission/role,
 * and records every mutation in system_setting_history and audit_logs.
 */
final class SystemSettingsService
{
    public const GROUP_LABELS = [
        'PASS_RULES'      => 'Provisional Pass Rules (M-6)',
        'CAMPUS_OPS'      => 'Campus Operations & Hours',
        'DOCUMENTS_OCR'   => 'Documents & OCR Policy',
        'CNR_INTEGRATION' => 'Manual Case Handling (M-24)',
        'SECURITY_AUTH'   => 'Security & Session Policy',
        'NOTIFICATIONS'   => 'Notifications (M-27)',
    ];

    public function __construct(
        private Database $db,
        private RbacService $rbac,
        private AuditLogger $audit
    ) {
    }

    public function listAllSettings(array $adminUser): array
    {
        $isSuper = $this->rbac->hasAnyRole($adminUser, [RbacService::ROLE_SUPER_ADMIN]);
        $rows = $this->db->pdo()
            ->query(
                'SELECT s.*, u.full_name AS updated_by_name, u.login_identifier AS updated_by_identifier
                 FROM system_settings s
                 LEFT JOIN users u ON u.user_id = s.updated_by_admin_id
                 ORDER BY s.setting_group ASC, s.setting_key ASC'
            )
            ->fetchAll(PDO::FETCH_ASSOC);

        foreach ($rows as &$r) {
            $isSens = !empty($r['is_sensitive']);
            $r['can_edit'] = empty($r['is_locked_finalized']) && (!$isSens || $isSuper);
            if ($isSens) {
                $r['display_value'] = $isSuper ? (string) $r['setting_value'] : '******** (Restricted)';
            } else {
                $r['display_value'] = (string) $r['setting_value'];
            }
        }

        return $rows;
    }

    public function listSettingHistory(int $limit = 30): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT h.*, u.full_name AS changed_by_name, u.login_identifier AS changed_by_identifier
             FROM system_setting_history h
             JOIN users u ON u.user_id = h.changed_by_admin_id
             ORDER BY h.changed_at DESC
             LIMIT :lim'
        );
        $stmt->bindValue(':lim', max(1, min(100, $limit)), PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function listAllGates(): array
    {
        return $this->db->pdo()
            ->query('SELECT * FROM campus_gates ORDER BY gate_id ASC')
            ->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Validates and saves submitted setting key/value pairs inside one atomic transaction.
     *
     * @param array<string, string> $submittedValues
     */
    public function updateSettings(array $adminUser, array $submittedValues, string $changeReason = ''): array
    {
        if (!$this->rbac->hasPermission($adminUser, 'admin.settings.manage')) {
            throw new AuthException('Access denied: admin.settings.manage permission required.', 403);
        }

        $isSuper = $this->rbac->hasAnyRole($adminUser, [RbacService::ROLE_SUPER_ADMIN]);
        $adminId = (string) ($adminUser['user_id'] ?? '');
        $adminRole = (string) ($adminUser['roles'][0] ?? RbacService::ROLE_ADMIN);
        $adminEmail = (string) ($adminUser['email'] ?? $adminId);
        $cleanReason = trim($changeReason) !== '' ? trim($changeReason) : 'Admin configuration update via M-22';

        return $this->db->transaction(function (Database $db) use (
            $submittedValues,
            $isSuper,
            $adminId,
            $adminRole,
            $adminEmail,
            $cleanReason
        ): array {
            $pdo = $db->pdo();
            $rows = $pdo->query('SELECT * FROM system_settings' . $db->forUpdate())->fetchAll(PDO::FETCH_ASSOC);
            $byKey = [];
            foreach ($rows as $row) {
                $byKey[(string) $row['setting_key']] = $row;
            }

            // Build candidate post-update state first to check cross-field invariants (open_time < close_time)
            $effective = [];
            foreach ($byKey as $k => $meta) {
                $effective[$k] = (string) $meta['setting_value'];
            }

            $changes = [];
            foreach ($submittedValues as $key => $rawVal) {
                if (!isset($byKey[$key])) {
                    continue;
                }
                $meta = $byKey[$key];
                if (!empty($meta['is_locked_finalized'])) {
                    if (trim((string) $rawVal) !== (string) $meta['setting_value']) {
                        throw new AuthException("Setting '{$key}' is locked by finalized system policy and cannot be altered.", 403);
                    }
                    continue;
                }
                if (!empty($meta['is_sensitive']) && !$isSuper) {
                    throw new AuthException("Sensitive setting '{$key}' can only be modified by a Super Administrator.", 403);
                }

                $normalized = $this->validateSettingValue($key, (string) $meta['value_type'], (string) $rawVal);
                $oldVal = (string) $meta['setting_value'];
                if ($normalized !== $oldVal) {
                    $changes[$key] = ['old' => $oldVal, 'new' => $normalized];
                    $effective[$key] = $normalized;
                }
            }

            // Cross-field invariant: campus.open_time < campus.close_time
            if (isset($effective['campus.open_time'], $effective['campus.close_time'])) {
                if ($effective['campus.open_time'] >= $effective['campus.close_time']) {
                    throw new InvalidArgumentException('Campus opening time must be earlier than closing time.');
                }
            }

            if ($changes === []) {
                return ['updated_keys' => []];
            }

            $now = Security::utcNow();
            $updSql = sprintf(
                'UPDATE system_settings SET setting_value = :val, updated_by_admin_id = %s, updated_at = :uat WHERE setting_key = :key',
                $db->castUuid(':aid')
            );
            $updStmt = $pdo->prepare($updSql);

            $histSql = sprintf(
                'INSERT INTO system_setting_history (setting_history_id, setting_key, old_value, new_value, change_reason, changed_by_admin_id, changed_at)
                 VALUES (%s, :key, :oldv, :newv, :rsn, %s, :at)',
                $db->castUuid(':hid'),
                $db->castUuid(':aid')
            );
            $histStmt = $pdo->prepare($histSql);

            $oldAudit = [];
            $newAudit = [];
            foreach ($changes as $key => $pair) {
                $isSens = !empty($byKey[$key]['is_sensitive']);
                $updStmt->execute([':val' => $pair['new'], ':aid' => $adminId, ':uat' => $now, ':key' => $key]);
                $histStmt->execute([
                    ':hid'  => Security::uuidV4(),
                    ':key'  => $key,
                    ':oldv' => $isSens ? '[MASKED]' : $pair['old'],
                    ':newv' => $isSens ? '[MASKED]' : $pair['new'],
                    ':rsn'  => $cleanReason,
                    ':aid'  => $adminId,
                    ':at'   => $now,
                ]);
                $oldAudit[$key] = $isSens ? '[MASKED]' : $pair['old'];
                $newAudit[$key] = $isSens ? '[MASKED]' : $pair['new'];
            }

            $this->audit->logTransactional(
                $adminId,
                $adminRole,
                $adminEmail,
                'SYSTEM_SETTINGS',
                'SETTINGS_UPDATED',
                'system_settings',
                implode(',', array_keys($changes)),
                'SUCCESS',
                $cleanReason,
                $oldAudit,
                $newAudit
            );

            return ['updated_keys' => array_keys($changes)];
        });
    }

    public function createGate(array $adminUser, string $gateCode, string $gateName, string $locationDesc = ''): array
    {
        if (!$this->rbac->hasPermission($adminUser, 'admin.settings.manage')) {
            throw new AuthException('Access denied.', 403);
        }

        $code = strtoupper(trim($gateCode));
        $name = trim($gateName);
        $loc = trim($locationDesc);
        if (!preg_match('/^[A-Z0-9_]{3,30}$/', $code)) {
            throw new InvalidArgumentException('Gate code must be 3–30 uppercase letters, digits, or underscores (e.g. GATE_WEST_3).');
        }
        if ($name === '' || mb_strlen($name) < 3) {
            throw new InvalidArgumentException('Gate name must be at least 3 characters.');
        }

        $adminId = (string) $adminUser['user_id'];
        $adminRole = (string) ($adminUser['roles'][0] ?? RbacService::ROLE_ADMIN);
        $adminEmail = (string) ($adminUser['email'] ?? $adminId);

        return $this->db->transaction(function (Database $db) use ($code, $name, $loc, $adminId, $adminRole, $adminEmail): array {
            $pdo = $db->pdo();
            $chk = $pdo->prepare('SELECT 1 FROM campus_gates WHERE upper(gate_code) = :c');
            $chk->execute([':c' => $code]);
            if ($chk->fetchColumn() !== false) {
                throw new InvalidArgumentException("Gate code '{$code}' already exists.");
            }

            $now = Security::utcNow();
            $ins = sprintf(
                'INSERT INTO campus_gates (gate_code, gate_name, location_description, is_active, created_by_admin_id, created_at, updated_at)
                 VALUES (:c, :n, :loc, TRUE, %s, :cat, :uat)',
                $db->castUuid(':aid')
            );
            $pdo->prepare($ins)->execute([
                ':c'   => $code,
                ':n'   => $name,
                ':loc' => $loc !== '' ? $loc : null,
                ':aid' => $adminId,
                ':cat' => $now,
                ':uat' => $now,
            ]);

            $this->audit->logTransactional(
                $adminId,
                $adminRole,
                $adminEmail,
                'SYSTEM_SETTINGS',
                'CAMPUS_GATE_CREATED',
                'campus_gates',
                $code,
                'SUCCESS',
                "Added campus gate {$name}",
                null,
                ['gate_code' => $code, 'gate_name' => $name, 'is_active' => true]
            );

            $gidStmt = $pdo->prepare('SELECT gate_id FROM campus_gates WHERE gate_code = :c');
            $gidStmt->execute([':c' => $code]);
            $newGateId = (int) $gidStmt->fetchColumn();

            return ['gate_id' => $newGateId, 'gate_code' => $code, 'gate_name' => $name];
        });
    }

    public function toggleGateActive(array $adminUser, int $gateId, bool $active): void
    {
        if (!$this->rbac->hasPermission($adminUser, 'admin.settings.manage')) {
            throw new AuthException('Access denied.', 403);
        }

        $adminId = (string) $adminUser['user_id'];
        $adminRole = (string) ($adminUser['roles'][0] ?? RbacService::ROLE_ADMIN);
        $adminEmail = (string) ($adminUser['email'] ?? $adminId);

        $this->db->transaction(function (Database $db) use ($gateId, $active, $adminId, $adminRole, $adminEmail): void {
            $pdo = $db->pdo();
            $stmt = $pdo->prepare('SELECT * FROM campus_gates WHERE gate_id = :gid' . $db->forUpdate());
            $stmt->execute([':gid' => $gateId]);
            $gate = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$gate) {
                throw new InvalidArgumentException('Campus gate not found.');
            }

            if (!$active) {
                $activeOthers = (int) $pdo->query('SELECT COUNT(*) FROM campus_gates WHERE is_active = TRUE AND gate_id <> ' . (int) $gateId)->fetchColumn();
                if ($activeOthers < 1) {
                    throw new RuntimeException('Cannot deactivate the last active campus gate.');
                }
            }

            $upd = $pdo->prepare('UPDATE campus_gates SET is_active = :act, updated_at = :uat WHERE gate_id = :gid');
            $upd->bindValue(':act', $active, PDO::PARAM_BOOL);
            $upd->bindValue(':uat', Security::utcNow());
            $upd->bindValue(':gid', $gateId, PDO::PARAM_INT);
            $upd->execute();

            $this->audit->logTransactional(
                $adminId,
                $adminRole,
                $adminEmail,
                'SYSTEM_SETTINGS',
                $active ? 'CAMPUS_GATE_ENABLED' : 'CAMPUS_GATE_DISABLED',
                'campus_gates',
                (string) $gate['gate_code'],
                'SUCCESS',
                'Updated campus gate status',
                ['is_active' => !empty($gate['is_active'])],
                ['is_active' => $active]
            );
        });
    }

    private function validateSettingValue(string $key, string $valueType, string $raw): string
    {
        $val = trim($raw);

        switch ($valueType) {
            case 'BOOLEAN':
                $norm = strtolower($val);
                if (!in_array($norm, ['true', 'false', '1', '0', 'yes', 'no', 'on', 'off'], true)) {
                    throw new InvalidArgumentException("Setting '{$key}' must be a boolean (true/false).");
                }
                return filter_var($norm, FILTER_VALIDATE_BOOLEAN) ? 'true' : 'false';

            case 'INTEGER':
                if (!preg_match('/^-?\d+$/', $val)) {
                    throw new InvalidArgumentException("Setting '{$key}' must be an integer.");
                }
                $num = (int) $val;
                $this->assertIntegerBounds($key, $num);
                return (string) $num;

            case 'TIME':
                if (!preg_match('/^([01]\d|2[0-3]):([0-5]\d)$/', $val)) {
                    throw new InvalidArgumentException("Setting '{$key}' must use 24-hour HH:MM format.");
                }
                return $val;

            case 'JSON':
                $decoded = json_decode($val, true);
                if (!is_array($decoded) || $decoded === []) {
                    throw new InvalidArgumentException("Setting '{$key}' must be a non-empty valid JSON array.");
                }
                if ($key === 'pass.download_formats') {
                    foreach ($decoded as $fmt) {
                        if (!in_array($fmt, ['PDF', 'PNG_QR', 'PRINT_HTML'], true)) {
                            throw new InvalidArgumentException('Unsupported download format in pass.download_formats.');
                        }
                    }
                }
                return json_encode(array_values($decoded), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

            default:
                if ($val === '') {
                    throw new InvalidArgumentException("Setting '{$key}' cannot be blank.");
                }
                if ($key === 'doc.unmasked_aadhaar_policy' && !in_array($val, ['REJECT_UNMASKED', 'AUTO_MASK'], true)) {
                    throw new InvalidArgumentException("Setting '{$key}' must be REJECT_UNMASKED or AUTO_MASK.");
                }
                return $val;
        }
    }

    private function assertIntegerBounds(string $key, int $num): void
    {
        $bounds = [
            'pass.validity_days_default'      => [1, 30],
            'pass.entry_grace_minutes'        => [0, 120],
            'pass.daily_campus_quota'         => [0, 50000],
            'pass.hearing_advance_booking_days'=> [0, 90],
            'campus.overstay_alert_minutes'   => [5, 1440],
            'doc.max_upload_size_mb'          => [1, 10],
            'doc.visitor_retention_days'      => [1, 3650],
            'ocr.timeout_seconds'             => [5, 60],
            'cnr.timeout_seconds'             => [2, 30],
            'auth.max_failed_logins'          => [3, 20],
            'auth.lockout_minutes'            => [5, 1440],
            'auth.session_idle_minutes'       => [5, 480],
            'auth.password_reset_ttl_minutes' => [5, 120],
        ];
        if (isset($bounds[$key])) {
            [$min, $max] = $bounds[$key];
            if ($num < $min || $num > $max) {
                throw new InvalidArgumentException("Setting '{$key}' must be between {$min} and {$max}.");
            }
        }
    }
}
