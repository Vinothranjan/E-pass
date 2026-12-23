<?php
declare(strict_types=1);

namespace Cvms\Admin;

use Cvms\Auth\RbacService;
use Cvms\Core\AuditLogger;
use Cvms\Core\Database;
use Cvms\Core\DocumentVault;
use Cvms\Core\Security;
use Cvms\Core\SettingsRepository;
use InvalidArgumentException;
use PDO;
use RuntimeException;

/**
 * Restricted Admin Document Governance & Verification Service (M-17 / M-25).
 * OCR extraction is strictly assistive and never proof of authenticity; all manual
 * verification decisions, streams, and eligible retention purges are audit-logged.
 */
final class DocumentGovernanceService
{
    public function __construct(
        private Database $db,
        private DocumentVault $vault,
        private SettingsRepository $settings,
        private AuditLogger $audit
    ) {
    }

    public function listDocuments(array $filters = []): array
    {
        $scope = strtoupper(trim((string) ($filters['entity_scope'] ?? '')));
        $docType = strtoupper(trim((string) ($filters['doc_type_code'] ?? '')));
        $verStat = strtoupper(trim((string) ($filters['verification_status'] ?? '')));
        $ocrStat = strtoupper(trim((string) ($filters['ocr_status'] ?? '')));
        $q = trim((string) ($filters['q'] ?? ''));

        $where = ['1=1'];
        $params = [];

        if (in_array($scope, ['VISITOR', 'EMPLOYEE', 'POLICE'], true)) {
            $where[] = 'dt.doc_scope = :scope';
            $params[':scope'] = $scope;
        }
        if ($docType !== '') {
            $where[] = 'dt.doc_type_code = :dtcode';
            $params[':dtcode'] = $docType;
        }
        if (in_array($verStat, ['PENDING', 'VERIFIED', 'REJECTED_UNCLEAR'], true)) {
            $where[] = 'd.verification_status = :vstat';
            $params[':vstat'] = $verStat;
        }
        if (in_array($ocrStat, ['QUEUED', 'SUCCESS', 'PARTIAL', 'FAILED', 'SKIPPED'], true)) {
            $where[] = 'oj.ocr_status = :ostat';
            $params[':ostat'] = $ocrStat;
        }
        if ($q !== '') {
            $where[] = '(lower(d.original_filename_sanitized) LIKE :ql OR lower(coalesce(vp.full_name, u_emp.full_name, u_pol.full_name, \'\')) LIKE :ql OR upper(coalesce(va.reference_number, ep.employee_code, pp.service_badge_number, \'\')) LIKE :q)';
            $params[':ql'] = '%' . mb_strtolower($q) . '%';
            $params[':q'] = '%' . strtoupper($q) . '%';
        }

        $sql = 'SELECT d.document_id, d.application_id, d.person_id, d.uploaded_by_user_id,
                       d.original_filename_sanitized, d.mime_type, d.file_size_bytes,
                       d.verification_status, d.verified_at, d.verification_notes,
                       d.is_purged, d.purged_at, d.uploaded_at,
                       dt.doc_type_code, dt.display_name AS doc_type_name, dt.doc_scope,
                       va.reference_number, va.workflow_status,
                       vp.full_name AS visitor_name, vp.gov_id_masked_number AS visitor_masked_id,
                       ep.employee_code, u_emp.full_name AS employee_name,
                       pp.service_badge_number, u_pol.full_name AS police_name,
                       oj.ocr_status, oj.confidence_score, oj.unmasked_aadhaar_detected,
                       oj.is_authenticity_proof, oj.extracted_name, oj.extracted_masked_id,
                       orec.was_manually_corrected
                FROM documents d
                JOIN document_types dt ON dt.doc_type_id = d.doc_type_id
                LEFT JOIN visitor_applications va ON va.application_id = d.application_id
                LEFT JOIN visitor_persons vp ON vp.person_id = d.person_id
                LEFT JOIN employee_profiles ep ON ep.auth_document_id = d.document_id
                LEFT JOIN users u_emp ON u_emp.user_id = ep.user_id
                LEFT JOIN police_profiles pp ON pp.service_doc_id = d.document_id
                LEFT JOIN users u_pol ON u_pol.user_id = pp.user_id
                LEFT JOIN ocr_jobs oj ON oj.document_id = d.document_id
                LEFT JOIN ocr_reviews orec ON orec.ocr_job_id = oj.ocr_job_id
                WHERE ' . implode(' AND ', $where) . '
                ORDER BY CASE WHEN d.verification_status = \'PENDING\' AND d.is_purged = FALSE THEN 0 ELSE 1 END, d.uploaded_at DESC
                LIMIT :lim';

        $stmt = $this->db->pdo()->prepare($sql);
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v);
        }
        $stmt->bindValue(':lim', 200, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function listDocumentTypes(): array
    {
        return $this->db->pdo()
            ->query('SELECT doc_type_code, display_name, doc_scope FROM document_types WHERE is_active = TRUE ORDER BY doc_scope ASC, display_name ASC')
            ->fetchAll(PDO::FETCH_ASSOC);
    }

    public function getDocumentInspectionDetail(string $documentId): array
    {
        $this->assertUuid($documentId);
        $pdo = $this->db->pdo();

        $sql = sprintf(
            'SELECT d.*, dt.doc_type_code, dt.display_name AS doc_type_name, dt.doc_scope,
                    va.reference_number, va.workflow_status, va.requested_visit_date,
                    vp.full_name AS visitor_name, vp.gov_id_masked_number AS visitor_masked_id,
                    ep.employee_code, ep.auth_doc_ref_number, u_emp.full_name AS employee_name,
                    pp.service_badge_number, u_pol.full_name AS police_name,
                    vadm.full_name AS verified_by_name,
                    oj.ocr_job_id, oj.engine_name, oj.ocr_status, oj.confidence_score,
                    oj.unmasked_aadhaar_detected, oj.is_authenticity_proof,
                    oj.extracted_name, oj.extracted_masked_id, oj.extracted_dob_or_yob, oj.extracted_gender,
                    orec.was_manually_corrected, orec.corrected_fields_jsonb, orec.final_confirmed_values_jsonb
             FROM documents d
             JOIN document_types dt ON dt.doc_type_id = d.doc_type_id
             LEFT JOIN visitor_applications va ON va.application_id = d.application_id
             LEFT JOIN visitor_persons vp ON vp.person_id = d.person_id
             LEFT JOIN employee_profiles ep ON ep.auth_document_id = d.document_id
             LEFT JOIN users u_emp ON u_emp.user_id = ep.user_id
             LEFT JOIN police_profiles pp ON pp.service_doc_id = d.document_id
             LEFT JOIN users u_pol ON u_pol.user_id = pp.user_id
             LEFT JOIN users vadm ON vadm.user_id = d.verified_by_admin_id
             LEFT JOIN ocr_jobs oj ON oj.document_id = d.document_id
             LEFT JOIN ocr_reviews orec ON orec.ocr_job_id = oj.ocr_job_id
             WHERE d.document_id = %s',
            $this->db->castUuid(':did')
        );
        $stmt = $pdo->prepare($sql);
        $stmt->execute([':did' => $documentId]);
        $doc = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$doc) {
            throw new InvalidArgumentException('Document record not found.');
        }

        $accStmt = $pdo->prepare(sprintf(
            'SELECT dal.*, u.full_name AS actor_name, u.login_identifier AS actor_identifier
             FROM document_access_logs dal
             JOIN users u ON u.user_id = dal.accessed_by_user_id
             WHERE dal.document_id = %s
             ORDER BY dal.accessed_at DESC
             LIMIT 25',
            $this->db->castUuid(':did')
        ));
        $accStmt->execute([':did' => $documentId]);
        $accessLogs = $accStmt->fetchAll(PDO::FETCH_ASSOC);

        return [
            'document'    => $doc,
            'access_logs' => $accessLogs,
        ];
    }

    /**
     * Records manual Admin verification decision on a stored supporting document (M-17).
     */
    public function verifyDocument(array $adminUser, string $documentId, string $decision, string $notes): array
    {
        $this->assertUuid($documentId);
        $status = strtoupper(trim($decision));
        if (!in_array($status, ['VERIFIED', 'REJECTED_UNCLEAR'], true)) {
            throw new InvalidArgumentException('Invalid document verification status.');
        }
        $cleanNotes = trim($notes);
        if ($status === 'REJECTED_UNCLEAR' && mb_strlen($cleanNotes) < 5) {
            throw new InvalidArgumentException('Mandatory verification notes (at least 5 characters) are required when rejecting an unclear document.');
        }

        $adminId = (string) ($adminUser['user_id'] ?? '');
        $adminRole = (string) ($adminUser['roles'][0] ?? RbacService::ROLE_ADMIN);
        $adminEmail = (string) ($adminUser['email'] ?? $adminId);

        return $this->db->transaction(function (Database $db) use ($documentId, $status, $cleanNotes, $adminId, $adminRole, $adminEmail): array {
            $pdo = $db->pdo();
            $stmt = $pdo->prepare(sprintf(
                'SELECT document_id, verification_status, is_purged FROM documents WHERE document_id = %s%s',
                $db->castUuid(':did'),
                $db->forUpdate()
            ));
            $stmt->execute([':did' => $documentId]);
            $doc = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$doc) {
                throw new InvalidArgumentException('Document not found.');
            }
            if (!empty($doc['is_purged'])) {
                throw new RuntimeException('Cannot verify a document whose binary has already been purged.');
            }

            $now = Security::utcNow();
            $prevStatus = (string) $doc['verification_status'];

            $pdo->prepare(sprintf(
                'UPDATE documents
                 SET verification_status = :vstat, verified_by_admin_id = %s, verified_at = :vat, verification_notes = :notes
                 WHERE document_id = %s',
                $db->castUuid(':aid'),
                $db->castUuid(':did')
            ))->execute([
                ':vstat' => $status,
                ':aid'   => $adminId,
                ':vat'   => $now,
                ':notes' => $cleanNotes !== '' ? $cleanNotes : 'Admin visual inspection: ' . $status,
                ':did'   => $documentId,
            ]);

            $accessAction = $status === 'VERIFIED' ? 'VERIFY' : 'REJECT_UNCLEAR';
            $pdo->prepare(sprintf(
                'INSERT INTO document_access_logs (access_id, document_id, accessed_by_user_id, access_action, ip_address, accessed_at)
                 VALUES (%s, %s, %s, :act, %s, :at)',
                $db->castUuid(':accid'),
                $db->castUuid(':did'),
                $db->castUuid(':uid'),
                $db->castInet(':ip')
            ))->execute([
                ':accid' => Security::uuidV4(),
                ':did'   => $documentId,
                ':uid'   => $adminId,
                ':act'   => $accessAction,
                ':ip'    => Security::clientIp(),
                ':at'    => $now,
            ]);

            $this->audit->logTransactional(
                $adminId,
                $adminRole,
                $adminEmail,
                'DOCUMENT_ACCESS',
                'DOCUMENT_' . $status,
                'documents',
                $documentId,
                'SUCCESS',
                $cleanNotes !== '' ? $cleanNotes : 'Manual verification status set to ' . $status,
                ['verification_status' => $prevStatus],
                ['verification_status' => $status]
            );

            return [
                'document_id'         => $documentId,
                'verification_status' => $status,
            ];
        });
    }

    /**
     * Controlled retention purge for visitor ID images after retention window (or explicit Admin purge
     * for completed/closed visitor applications). Never purges Staff docs or open INSIDE visitors.
     */
    public function purgeVisitorDocument(array $adminUser, string $documentId, string $reason): array
    {
        $this->assertUuid($documentId);
        $cleanReason = trim($reason);
        if (mb_strlen($cleanReason) < 5) {
            throw new InvalidArgumentException('A mandatory audit reason (at least 5 characters) is required to purge a document.');
        }

        $adminId = (string) ($adminUser['user_id'] ?? '');
        $adminRole = (string) ($adminUser['roles'][0] ?? RbacService::ROLE_ADMIN);
        $adminEmail = (string) ($adminUser['email'] ?? $adminId);

        return $this->db->transaction(function (Database $db) use ($documentId, $cleanReason, $adminId, $adminRole, $adminEmail): array {
            $pdo = $db->pdo();
            $stmt = $pdo->prepare(sprintf(
                'SELECT d.*, dt.doc_scope, va.workflow_status
                 FROM documents d
                 JOIN document_types dt ON dt.doc_type_id = d.doc_type_id
                 LEFT JOIN visitor_applications va ON va.application_id = d.application_id
                 WHERE d.document_id = %s%s',
                $db->castUuid(':did'),
                $db->forUpdate()
            ));
            $stmt->execute([':did' => $documentId]);
            $doc = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$doc) {
                throw new InvalidArgumentException('Document not found.');
            }
            if (!empty($doc['is_purged'])) {
                throw new RuntimeException('Document binary is already purged.');
            }
            if ((string) $doc['doc_scope'] !== 'VISITOR' || empty($doc['application_id'])) {
                throw new RuntimeException('Retention purge applies only to Visitor documents; Police and Employee authorization documents cannot be purged.');
            }

            // Guard: never purge documents linked to an active open INSIDE campus visit
            $openStmt = $pdo->prepare(sprintf(
                "SELECT COUNT(*) FROM campus_movements WHERE application_id = %s AND exit_at IS NULL",
                $db->castUuid(':aid')
            ));
            $openStmt->execute([':aid' => (string) $doc['application_id']]);
            if ((int) $openStmt->fetchColumn() > 0) {
                throw new RuntimeException('Cannot purge document while the visitor is currently INSIDE campus.');
            }

            // Guard: enforce configurable retention days unless application was REJECTED
            $retentionDays = max(1, $this->settings->getInt('doc.visitor_retention_days', 90));
            $uploadedTs = strtotime((string) $doc['uploaded_at']) ?: time();
            $ageDays = intdiv(max(0, time() - $uploadedTs), 86400);
            if ((string) ($doc['workflow_status'] ?? '') !== 'REJECTED' && $ageDays < $retentionDays) {
                throw new RuntimeException("Retention policy protects visitor documents for {$retentionDays} days (current age: {$ageDays} days).");
            }

            $absPath = $this->vault->resolveVaultAbsolutePath((string) $doc['storage_relative_path']);
            if (is_file($absPath) && !@unlink($absPath)) {
                throw new RuntimeException('Failed to delete physical document file from vault.');
            }

            $now = Security::utcNow();
            $pdo->prepare(sprintf(
                'UPDATE documents SET is_purged = TRUE, purged_at = :pat WHERE document_id = %s',
                $db->castUuid(':did')
            ))->execute([':pat' => $now, ':did' => $documentId]);

            $pdo->prepare(sprintf(
                'INSERT INTO document_access_logs (access_id, document_id, accessed_by_user_id, access_action, ip_address, accessed_at)
                 VALUES (%s, %s, %s, \'PURGE\', %s, :at)',
                $db->castUuid(':accid'),
                $db->castUuid(':did'),
                $db->castUuid(':uid'),
                $db->castInet(':ip')
            ))->execute([
                ':accid' => Security::uuidV4(),
                ':did'   => $documentId,
                ':uid'   => $adminId,
                ':ip'    => Security::clientIp(),
                ':at'    => $now,
            ]);

            $this->audit->logTransactional(
                $adminId,
                $adminRole,
                $adminEmail,
                'DOCUMENT_ACCESS',
                'DOCUMENT_PURGED',
                'documents',
                $documentId,
                'SUCCESS',
                $cleanReason,
                ['is_purged' => false, 'storage_relative_path' => $doc['storage_relative_path']],
                ['is_purged' => true, 'purged_at' => $now]
            );

            return ['document_id' => $documentId, 'is_purged' => true];
        });
    }

    private function assertUuid(string $id): void
    {
        if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $id)) {
            throw new InvalidArgumentException('Invalid document identifier.');
        }
    }
}
