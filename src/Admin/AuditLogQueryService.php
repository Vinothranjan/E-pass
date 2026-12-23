<?php
declare(strict_types=1);

namespace Cvms\Admin;

use Cvms\Auth\RbacService;
use Cvms\Core\AuditLogger;
use Cvms\Core\Database;
use InvalidArgumentException;
use PDO;

/**
 * Read-only immutable Audit Logs query service for Admin inspection (M-21).
 * Exposes zero update or delete operations.
 */
final class AuditLogQueryService
{
    public const EVENT_CATEGORIES = [
        'AUTHENTICATION',
        'ACCOUNT_GOVERNANCE',
        'VISITOR_APPLICATION',
        'VISITOR_PASS',
        'PASS_LIFECYCLE',
        'GATE_MOVEMENT',
        'GATE_SECURITY',
        'OCCUPANCY_CORRECTION',
        'DOCUMENT_ACCESS',
        'CNR_INTEGRATION',
        'SYSTEM_SETTINGS',
        'SECURITY_EVENT',
        'REPORT_EXPORT',
    ];

    public function __construct(
        private Database $db,
        private AuditLogger $audit
    ) {
    }

    public function queryAuditLogs(array $filters = []): array
    {
        $category = strtoupper(trim((string) ($filters['event_category'] ?? '')));
        $role = strtoupper(trim((string) ($filters['actor_role_code'] ?? '')));
        $outcome = strtoupper(trim((string) ($filters['outcome'] ?? '')));
        $targetType = trim((string) ($filters['target_entity_type'] ?? ''));
        $dateFrom = $this->validateIsoDate((string) ($filters['date_from'] ?? ''), 'Date From');
        $dateTo = $this->validateIsoDate((string) ($filters['date_to'] ?? ''), 'Date To');
        $q = trim((string) ($filters['q'] ?? ''));

        if ($dateFrom !== '' && $dateTo !== '' && $dateFrom > $dateTo) {
            throw new InvalidArgumentException('Date From cannot be later than Date To.');
        }

        $where = ['1=1'];
        $params = [];

        if (in_array($category, self::EVENT_CATEGORIES, true)) {
            $where[] = 'al.event_category = :cat';
            $params[':cat'] = $category;
        }
        if ($role !== '') {
            $where[] = 'al.actor_role_code = :arole';
            $params[':arole'] = $role;
        }
        if (in_array($outcome, ['SUCCESS', 'FAILURE', 'DENIED'], true)) {
            $where[] = 'al.outcome = :out';
            $params[':out'] = $outcome;
        }
        if ($targetType !== '') {
            $where[] = 'al.target_entity_type = :ttype';
            $params[':ttype'] = $targetType;
        }
        if ($dateFrom !== '') {
            $startUtc = (new \DateTimeImmutable($dateFrom . ' 00:00:00'))
                ->setTimezone(new \DateTimeZone('UTC'))
                ->format('Y-m-d H:i:sP');
            $where[] = 'al.occurred_at >= :df';
            $params[':df'] = $startUtc;
        }
        if ($dateTo !== '') {
            $endUtcExcl = (new \DateTimeImmutable($dateTo . ' 00:00:00'))
                ->modify('+1 day')
                ->setTimezone(new \DateTimeZone('UTC'))
                ->format('Y-m-d H:i:sP');
            $where[] = 'al.occurred_at < :dt';
            $params[':dt'] = $endUtcExcl;
        }
        if ($q !== '') {
            $where[] = "(upper(al.action_type) LIKE :q OR lower(coalesce(al.actor_identifier_snapshot, '')) LIKE :ql OR lower(coalesce(al.reason, '')) LIKE :ql OR lower(al.target_entity_id) LIKE :ql OR lower(coalesce(u.full_name, '')) LIKE :ql)";
            $params[':q'] = '%' . strtoupper($q) . '%';
            $params[':ql'] = '%' . mb_strtolower($q) . '%';
        }

        $sql = 'SELECT al.*, u.full_name AS actor_full_name
                FROM audit_logs al
                LEFT JOIN users u ON u.user_id = al.actor_user_id
                WHERE ' . implode(' AND ', $where) . '
                ORDER BY al.occurred_at DESC, al.audit_id DESC
                LIMIT :lim';

        $stmt = $this->db->pdo()->prepare($sql);
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v);
        }
        $limit = max(1, min(300, (int) ($filters['limit'] ?? 150)));
        $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function listTargetEntityTypes(): array
    {
        return $this->db->pdo()
            ->query('SELECT DISTINCT target_entity_type FROM audit_logs ORDER BY target_entity_type ASC')
            ->fetchAll(PDO::FETCH_COLUMN);
    }

    public function logAuditExport(array $adminUser, array $filters, int $rowCount): void
    {
        $adminId = (string) ($adminUser['user_id'] ?? '');
        $this->audit->logStandalone(
            $adminId !== '' ? $adminId : null,
            (string) ($adminUser['roles'][0] ?? RbacService::ROLE_ADMIN),
            (string) ($adminUser['email'] ?? $adminId),
            'REPORT_EXPORT',
            'AUDIT_LOG_EXPORTED',
            'audit_logs',
            'audit_logs',
            'SUCCESS',
            "Exported {$rowCount} immutable audit rows",
            null,
            ['row_count' => $rowCount, 'event_category' => $filters['event_category'] ?? '']
        );
    }

    private function validateIsoDate(string $val, string $label): string
    {
        $clean = trim($val);
        if ($clean === '') {
            return '';
        }
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $clean, $m)
            || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])
        ) {
            throw new InvalidArgumentException("{$label} must be a valid YYYY-MM-DD date.");
        }
        return $clean;
    }
}
