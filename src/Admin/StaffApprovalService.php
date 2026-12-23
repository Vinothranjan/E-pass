<?php
declare(strict_types=1);

namespace Cvms\Admin;

use Cvms\Auth\AuthException;
use Cvms\Auth\RbacService;
use Cvms\Auth\SessionManager;
use Cvms\Core\AuditLogger;
use Cvms\Core\Database;
use Cvms\Core\Security;
use Cvms\Notification\NotificationService;
use InvalidArgumentException;
use PDO;
use RuntimeException;

/**
 * Administrative approval, rejection, and lifecycle management for Police (M-19)
 * and Employee (M-18) registrations, with strict RBAC and audit trail (M-21).
 */
final class StaffApprovalService
{
    public function __construct(
        private Database $db,
        private RbacService $rbac,
        private SessionManager $sessions,
        private AuditLogger $audit,
        private ?NotificationService $notifications = null
    ) {
    }

    public function listPoliceRequests(array $filters = []): array
    {
        $status = strtoupper(trim((string) ($filters['status'] ?? '')));
        $q = trim((string) ($filters['q'] ?? ''));

        $where = ['1=1'];
        $params = [];
        if (in_array($status, ['PENDING_VERIFICATION', 'ACTIVE', 'REJECTED', 'SUSPENDED', 'DEACTIVATED'], true)) {
            $where[] = 'u.account_status = :ast';
            $params[':ast'] = $status;
        }
        if ($q !== '') {
            $where[] = '(lower(u.full_name) LIKE :ql OR lower(u.email) LIKE :ql OR upper(p.service_badge_number) LIKE :q OR lower(p.station_or_unit) LIKE :ql)';
            $params[':ql'] = '%' . mb_strtolower($q) . '%';
            $params[':q'] = '%' . strtoupper($q) . '%';
        }

        $sql = 'SELECT u.user_id, u.full_name, u.email, u.mobile_number, u.account_status,
                       u.failed_login_attempts, u.locked_until, u.last_login_at, u.created_at,
                       p.police_profile_id, p.service_badge_number, p.rank_title, p.station_or_unit,
                       p.assigned_gate_id, cg.gate_name AS assigned_gate_name,
                       p.service_doc_id, p.verification_status, p.verified_at,
                       vadm.full_name AS verified_by_name,
                       (SELECT COUNT(*) FROM scan_logs sl WHERE sl.officer_user_id = u.user_id) AS total_scans
                FROM police_profiles p
                JOIN users u ON u.user_id = p.user_id
                LEFT JOIN campus_gates cg ON cg.gate_id = p.assigned_gate_id
                LEFT JOIN users vadm ON vadm.user_id = p.verified_by_admin_id
                WHERE ' . implode(' AND ', $where) . '
                ORDER BY CASE WHEN p.verification_status = \'PENDING_VERIFICATION\' THEN 0 ELSE 1 END, u.created_at DESC';

        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function listEmployeeRequests(array $filters = []): array
    {
        $status = strtoupper(trim((string) ($filters['status'] ?? '')));
        $q = trim((string) ($filters['q'] ?? ''));

        $where = ['1=1'];
        $params = [];
        if (in_array($status, ['PENDING_VERIFICATION', 'ACTIVE', 'REJECTED', 'SUSPENDED', 'DEACTIVATED'], true)) {
            $where[] = 'u.account_status = :ast';
            $params[':ast'] = $status;
        }
        if ($q !== '') {
            $where[] = '(lower(u.full_name) LIKE :ql OR lower(u.email) LIKE :ql OR upper(e.employee_code) LIKE :q OR lower(e.department_unit) LIKE :ql OR upper(e.auth_doc_ref_number) LIKE :q)';
            $params[':ql'] = '%' . mb_strtolower($q) . '%';
            $params[':q'] = '%' . strtoupper($q) . '%';
        }

        $sql = 'SELECT u.user_id, u.full_name, u.email, u.mobile_number, u.account_status,
                       u.failed_login_attempts, u.locked_until, u.last_login_at, u.created_at,
                       e.employee_profile_id, e.employee_code, e.designation, e.department_unit,
                       e.auth_doc_ref_number, e.auth_document_id, e.original_doc_verified,
                       e.verification_status, e.verified_at,
                       vadm.full_name AS verified_by_name,
                       d.original_filename_sanitized, d.verification_status AS doc_verification_status
                FROM employee_profiles e
                JOIN users u ON u.user_id = e.user_id
                JOIN documents d ON d.document_id = e.auth_document_id
                LEFT JOIN users vadm ON vadm.user_id = e.verified_by_admin_id
                WHERE ' . implode(' AND ', $where) . '
                ORDER BY CASE WHEN e.verification_status = \'PENDING_VERIFICATION\' THEN 0 ELSE 1 END, u.created_at DESC';

        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function reviewPoliceAccount(
        array $adminCtx,
        string $targetUserId,
        string $decision,
        string $reason = '',
        ?int $assignedGateId = null
    ): void {
        $this->assertAdminPermission($adminCtx, 'admin.police.manage');

        $decision = strtoupper(trim($decision));
        if (!in_array($decision, ['APPROVE', 'REJECT', 'SUSPEND', 'REACTIVATE', 'DEACTIVATE'], true)) {
            throw new InvalidArgumentException('Invalid Police account review decision.');
        }
        if (in_array($decision, ['REJECT', 'SUSPEND', 'DEACTIVATE'], true) && trim($reason) === '') {
            throw new InvalidArgumentException('A mandatory reason is required to reject, suspend, or deactivate a Police account.');
        }
        if ($assignedGateId !== null && $assignedGateId <= 0) {
            $assignedGateId = null;
        }
        $isDeactivating = in_array($decision, ['REJECT', 'DEACTIVATE', 'SUSPEND'], true);
        if ($assignedGateId !== null && $isDeactivating) {
            throw new InvalidArgumentException(
                'Gate assignment is not allowed when rejecting, suspending, or deactivating a Police officer.',
                403
            );
        }
        if ($assignedGateId !== null) {
            $gStmt = $this->db->pdo()->prepare('SELECT gate_id FROM campus_gates WHERE gate_id = :gid AND is_active = TRUE');
            $gStmt->execute([':gid' => $assignedGateId]);
            if ($gStmt->fetchColumn() === false) {
                throw new InvalidArgumentException('Selected campus gate does not exist or is inactive.');
            }
        }

        $adminId = (string) $adminCtx['user_id'];
        $adminRole = (string) ($adminCtx['roles'][0] ?? 'ADMIN');
        $adminEmail = (string) ($adminCtx['email'] ?? '');

        $notifyInfo = $this->db->transaction(function (Database $db) use (
            $targetUserId,
            $decision,
            $isDeactivating,
            $reason,
            $assignedGateId,
            $adminId,
            $adminRole,
            $adminEmail
        ): array {
            $sql = sprintf(
                'SELECT u.user_id, u.email, u.mobile_number, u.account_status,
                        p.police_profile_id, p.verification_status, p.service_badge_number, p.assigned_gate_id
                 FROM users u
                 JOIN police_profiles p ON p.user_id = u.user_id
                 WHERE u.user_id = %s' . $db->forUpdate(),
                $db->castUuid(':uid')
            );
            $stmt = $db->pdo()->prepare($sql);
            $stmt->execute([':uid' => $targetUserId]);
            $target = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$target) {
                throw new InvalidArgumentException('Police account not found.');
            }

            $oldStatus = (string) $target['account_status'];
            $oldGateId = $target['assigned_gate_id'] !== null ? (int) $target['assigned_gate_id'] : null;
            $now = Security::utcNow();

            [$newUserStatus, $newProfStatus, $verDecision, $auditAction] = match ($decision) {
                'APPROVE'    => ['ACTIVE', 'APPROVED', 'APPROVED', 'POLICE_ACCOUNT_APPROVED'],
                'REJECT'     => ['REJECTED', 'REJECTED', 'REJECTED', 'POLICE_ACCOUNT_REJECTED'],
                'SUSPEND'    => ['SUSPENDED', (string) $target['verification_status'], 'SUSPENDED', 'POLICE_ACCOUNT_SUSPENDED'],
                'DEACTIVATE' => ['DEACTIVATED', (string) $target['verification_status'], 'DEACTIVATED', 'POLICE_ACCOUNT_DEACTIVATED'],
                'REACTIVATE' => ['ACTIVE', 'APPROVED', 'REACTIVATED', 'POLICE_ACCOUNT_REACTIVATED'],
            };

            if ($decision === 'APPROVE' && $oldStatus !== 'PENDING_VERIFICATION') {
                throw new RuntimeException('Police request is not in pending verification state (current: ' . $oldStatus . ').');
            }
            if ($decision === 'REJECT' && $oldStatus === 'REJECTED') {
                throw new RuntimeException('Police account is already rejected.');
            }
            if ($decision === 'REACTIVATE' && !in_array($oldStatus, ['SUSPENDED', 'DEACTIVATED'], true)) {
                throw new RuntimeException('Only suspended or deactivated Police accounts can be reactivated.');
            }

            // Revoke active gate assignment when an officer is rejected, deactivated, or suspended.
            $nextGateId = $isDeactivating ? null : ($assignedGateId ?? $oldGateId);

            $updUser = sprintf(
                'UPDATE users SET account_status = :status WHERE user_id = %s',
                $db->castUuid(':uid')
            );
            $db->pdo()->prepare($updUser)->execute([':status' => $newUserStatus, ':uid' => $targetUserId]);

            $updProf = sprintf(
                'UPDATE police_profiles
                 SET verification_status = :pstat,
                     assigned_gate_id = :gid,
                     verified_by_admin_id = %s,
                     verified_at = :vat
                 WHERE user_id = %s',
                $db->castUuid(':aid'),
                $db->castUuid(':uid')
            );
            $stmtProf = $db->pdo()->prepare($updProf);
            $stmtProf->bindValue(':pstat', $newProfStatus);
            $stmtProf->bindValue(':gid', $nextGateId, $nextGateId !== null ? PDO::PARAM_INT : PDO::PARAM_NULL);
            $stmtProf->bindValue(':aid', $adminId);
            $stmtProf->bindValue(':vat', $now);
            $stmtProf->bindValue(':uid', $targetUserId);
            $stmtProf->execute();

            if ($isDeactivating) {
                $revokeReason = match ($decision) {
                    'REJECT'     => 'ADMIN_REJECTED',
                    'SUSPEND'    => 'ADMIN_SUSPENDED',
                    'DEACTIVATE' => 'ADMIN_DEACTIVATED',
                };
                $this->sessions->revokeAllUserSessions($targetUserId, $revokeReason);
            }

            $verSql = sprintf(
                'INSERT INTO account_verifications (
                    verification_id, target_user_id, account_type, decision_status,
                    reviewed_by_admin_id, original_doc_verified, decision_reason, decided_at
                ) VALUES (%s, %s, \'POLICE\', :dstat, %s, FALSE, :reason, :dat)',
                $db->castUuid(':vid'),
                $db->castUuid(':tuid'),
                $db->castUuid(':aid')
            );
            $db->pdo()->prepare($verSql)->execute([
                ':vid'    => Security::uuidV4(),
                ':tuid'   => $targetUserId,
                ':dstat'  => $verDecision,
                ':aid'    => $adminId,
                ':reason' => trim($reason) !== '' ? trim($reason) : null,
                ':dat'    => $now,
            ]);

            $this->audit->logTransactional(
                $adminId,
                $adminRole,
                $adminEmail,
                'ACCOUNT_GOVERNANCE',
                $auditAction,
                'police_profiles',
                (string) $target['police_profile_id'],
                'SUCCESS',
                trim($reason) !== '' ? trim($reason) : 'Admin review action: ' . $decision,
                ['account_status' => $oldStatus, 'assigned_gate_id' => $oldGateId],
                [
                    'account_status'          => $newUserStatus,
                    'badge'                   => $target['service_badge_number'],
                    'assigned_gate_id'        => $nextGateId,
                    'gate_assignment_revoked' => ($oldGateId !== null && $nextGateId === null),
                ]
            );

            return [
                'email'      => $target['email'] ?? null,
                'mobile'     => $target['mobile_number'] ?? null,
                'identifier' => (string) ($target['service_badge_number'] ?? ''),
            ];
        });

        $this->notifications?->notifyStaffAccountDecision(
            $targetUserId,
            'POLICE',
            $decision,
            $notifyInfo['email'],
            $notifyInfo['mobile'],
            $notifyInfo['identifier'],
            trim($reason)
        );
    }

    public function reviewEmployeeAccount(
        array $adminCtx,
        string $targetUserId,
        string $decision,
        bool $originalDocVerified,
        string $reason = ''
    ): void {
        $this->assertAdminPermission($adminCtx, 'admin.employee.manage');

        $decision = strtoupper(trim($decision));
        if (!in_array($decision, ['APPROVE', 'REJECT', 'SUSPEND', 'REACTIVATE', 'DEACTIVATE'], true)) {
            throw new InvalidArgumentException('Invalid Employee account review decision.');
        }
        if ($decision === 'APPROVE' && !$originalDocVerified) {
            throw new InvalidArgumentException('Cannot approve Employee registration without confirming manual verification of the original organizational authorization document.');
        }
        if (in_array($decision, ['REJECT', 'SUSPEND', 'DEACTIVATE'], true) && trim($reason) === '') {
            throw new InvalidArgumentException('A mandatory reason is required to reject, suspend, or deactivate an Employee account.');
        }

        $adminId = (string) $adminCtx['user_id'];
        $adminRole = (string) ($adminCtx['roles'][0] ?? 'ADMIN');
        $adminEmail = (string) ($adminCtx['email'] ?? '');

        $notifyInfo = $this->db->transaction(function (Database $db) use (
            $targetUserId,
            $decision,
            $originalDocVerified,
            $reason,
            $adminId,
            $adminRole,
            $adminEmail
        ): array {
            $sql = sprintf(
                'SELECT u.user_id, u.email, u.mobile_number, u.account_status, e.employee_profile_id, e.verification_status,
                        e.employee_code, e.auth_document_id
                 FROM users u
                 JOIN employee_profiles e ON e.user_id = u.user_id
                 WHERE u.user_id = %s' . $db->forUpdate(),
                $db->castUuid(':uid')
            );
            $stmt = $db->pdo()->prepare($sql);
            $stmt->execute([':uid' => $targetUserId]);
            $target = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$target) {
                throw new InvalidArgumentException('Employee account not found.');
            }

            $oldStatus = (string) $target['account_status'];
            $now = Security::utcNow();

            [$newUserStatus, $newProfStatus, $verDecision, $docStatus, $auditAction] = match ($decision) {
                'APPROVE'    => ['ACTIVE', 'APPROVED', 'APPROVED', 'VERIFIED', 'EMPLOYEE_ACCOUNT_APPROVED'],
                'REJECT'     => ['REJECTED', 'REJECTED', 'REJECTED', 'REJECTED_UNCLEAR', 'EMPLOYEE_ACCOUNT_REJECTED'],
                'SUSPEND'    => ['SUSPENDED', (string) $target['verification_status'], 'SUSPENDED', null, 'EMPLOYEE_ACCOUNT_SUSPENDED'],
                'DEACTIVATE' => ['DEACTIVATED', (string) $target['verification_status'], 'DEACTIVATED', null, 'EMPLOYEE_ACCOUNT_DEACTIVATED'],
                'REACTIVATE' => ['ACTIVE', 'APPROVED', 'REACTIVATED', 'VERIFIED', 'EMPLOYEE_ACCOUNT_REACTIVATED'],
            };

            if ($decision === 'APPROVE' && $oldStatus !== 'PENDING_VERIFICATION') {
                throw new RuntimeException('Employee request is not in pending verification state (current: ' . $oldStatus . ').');
            }
            if ($decision === 'REJECT' && $oldStatus !== 'PENDING_VERIFICATION') {
                throw new RuntimeException('Only pending Employee requests can be rejected.');
            }
            if ($decision === 'REACTIVATE' && !in_array($oldStatus, ['SUSPENDED', 'DEACTIVATED'], true)) {
                throw new RuntimeException('Only suspended or deactivated Employee accounts can be reactivated.');
            }

            $updUser = sprintf(
                'UPDATE users SET account_status = :status WHERE user_id = %s',
                $db->castUuid(':uid')
            );
            $db->pdo()->prepare($updUser)->execute([':status' => $newUserStatus, ':uid' => $targetUserId]);

            $updProf = sprintf(
                'UPDATE employee_profiles
                 SET verification_status = :pstat,
                     original_doc_verified = :odv,
                     verified_by_admin_id = %s,
                     verified_at = :vat
                 WHERE user_id = %s',
                $db->castUuid(':aid'),
                $db->castUuid(':uid')
            );
            $stmtProf = $db->pdo()->prepare($updProf);
            $stmtProf->bindValue(':pstat', $newProfStatus);
            $stmtProf->bindValue(':odv', $originalDocVerified, PDO::PARAM_BOOL);
            $stmtProf->bindValue(':aid', $adminId);
            $stmtProf->bindValue(':vat', $now);
            $stmtProf->bindValue(':uid', $targetUserId);
            $stmtProf->execute();

            if ($docStatus !== null) {
                $updDoc = sprintf(
                    'UPDATE documents
                     SET verification_status = :dstat,
                         verified_by_admin_id = %s,
                         verified_at = :vat,
                         verification_notes = :notes
                     WHERE document_id = %s',
                    $db->castUuid(':aid'),
                    $db->castUuid(':did')
                );
                $db->pdo()->prepare($updDoc)->execute([
                    ':dstat' => $docStatus,
                    ':aid'   => $adminId,
                    ':vat'   => $now,
                    ':notes' => trim($reason) !== '' ? trim($reason) : 'Manual verification status: ' . $docStatus,
                    ':did'   => $target['auth_document_id'],
                ]);
            }

            if (in_array($decision, ['SUSPEND', 'DEACTIVATE'], true)) {
                $this->sessions->revokeAllUserSessions($targetUserId, 'ADMIN_' . $decision . 'D');
            }

            $verSql = sprintf(
                'INSERT INTO account_verifications (
                    verification_id, target_user_id, account_type, decision_status,
                    reviewed_by_admin_id, original_doc_verified, decision_reason, decided_at
                ) VALUES (%s, %s, \'EMPLOYEE\', :dstat, %s, :odv, :reason, :dat)',
                $db->castUuid(':vid'),
                $db->castUuid(':tuid'),
                $db->castUuid(':aid')
            );
            $stmtVer = $db->pdo()->prepare($verSql);
            $stmtVer->bindValue(':vid', Security::uuidV4());
            $stmtVer->bindValue(':tuid', $targetUserId);
            $stmtVer->bindValue(':dstat', $verDecision);
            $stmtVer->bindValue(':aid', $adminId);
            $stmtVer->bindValue(':odv', $originalDocVerified, PDO::PARAM_BOOL);
            $stmtVer->bindValue(':reason', trim($reason) !== '' ? trim($reason) : null, trim($reason) !== '' ? PDO::PARAM_STR : PDO::PARAM_NULL);
            $stmtVer->bindValue(':dat', $now);
            $stmtVer->execute();

            $this->audit->logTransactional(
                $adminId,
                $adminRole,
                $adminEmail,
                'ACCOUNT_GOVERNANCE',
                $auditAction,
                'employee_profiles',
                (string) $target['employee_profile_id'],
                'SUCCESS',
                trim($reason) !== '' ? trim($reason) : 'Manual employee document review: ' . $decision,
                ['account_status' => $oldStatus],
                ['account_status' => $newUserStatus, 'employee_code' => $target['employee_code'], 'original_doc_verified' => $originalDocVerified]
            );

            return [
                'email'      => $target['email'] ?? null,
                'mobile'     => $target['mobile_number'] ?? null,
                'identifier' => (string) ($target['employee_code'] ?? ''),
            ];
        });

        $this->notifications?->notifyStaffAccountDecision(
            $targetUserId,
            'EMPLOYEE',
            $decision,
            $notifyInfo['email'],
            $notifyInfo['mobile'],
            $notifyInfo['identifier'],
            trim($reason)
        );
    }

    public function assignPoliceGate(array $adminCtx, string $targetUserId, ?int $gateId): void
    {
        $this->assertAdminPermission($adminCtx, 'admin.police.manage');
        $adminId = (string) $adminCtx['user_id'];
        $adminRole = (string) ($adminCtx['roles'][0] ?? 'ADMIN');
        $adminEmail = (string) ($adminCtx['email'] ?? '');

        $normalizedGateId = ($gateId !== null && $gateId > 0) ? $gateId : null;

        // Enforce officer status check before gate modification and record denied attempts permanently.
        $preStmt = $this->db->pdo()->prepare(sprintf(
            'SELECT p.police_profile_id, p.assigned_gate_id, p.verification_status, p.service_badge_number, u.account_status
             FROM police_profiles p
             JOIN users u ON u.user_id = p.user_id
             WHERE p.user_id = %s',
            $this->db->castUuid(':uid')
        ));
        $preStmt->execute([':uid' => $targetUserId]);
        $preProf = $preStmt->fetch(PDO::FETCH_ASSOC);
        if (!$preProf) {
            throw new InvalidArgumentException('Police profile not found.');
        }

        $acctStatus = (string) ($preProf['account_status'] ?? '');
        $verStatus  = (string) ($preProf['verification_status'] ?? '');
        if ($acctStatus !== 'ACTIVE' || $verStatus !== 'APPROVED') {
            $this->audit->logStandalone(
                $adminId,
                $adminRole,
                $adminEmail,
                'ACCOUNT_GOVERNANCE',
                'POLICE_GATE_ASSIGNMENT_DENIED',
                'police_profiles',
                (string) $preProf['police_profile_id'],
                'DENIED',
                'Blocked gate assignment for ineligible police officer status: ' . $acctStatus,
                [
                    'account_status'      => $acctStatus,
                    'verification_status' => $verStatus,
                    'assigned_gate_id'    => $preProf['assigned_gate_id'],
                ],
                ['requested_gate_id' => $normalizedGateId]
            );
            throw new InvalidArgumentException(
                'Gate assignment is allowed only for approved and active police officers (current status: ' . $acctStatus . ').',
                403
            );
        }

        $this->db->transaction(function (Database $db) use ($targetUserId, $normalizedGateId, $adminId, $adminRole, $adminEmail): void {
            $pdo = $db->pdo();
            if ($normalizedGateId !== null) {
                $gChk = $pdo->prepare('SELECT gate_id FROM campus_gates WHERE gate_id = :gid AND is_active = TRUE');
                $gChk->execute([':gid' => $normalizedGateId]);
                if ($gChk->fetchColumn() === false) {
                    throw new InvalidArgumentException('Selected campus gate is inactive or not found.');
                }
            }

            $stmt = $pdo->prepare(sprintf(
                'SELECT p.police_profile_id, p.assigned_gate_id, p.verification_status, u.account_status
                 FROM police_profiles p
                 JOIN users u ON u.user_id = p.user_id
                 WHERE p.user_id = %s' . $db->forUpdate(),
                $db->castUuid(':uid')
            ));
            $stmt->execute([':uid' => $targetUserId]);
            $prof = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$prof) {
                throw new InvalidArgumentException('Police profile not found.');
            }
            if ((string) $prof['account_status'] !== 'ACTIVE' || (string) $prof['verification_status'] !== 'APPROVED') {
                throw new InvalidArgumentException(
                    'Gate assignment is allowed only for approved and active police officers (current status: ' . $prof['account_status'] . ').',
                    403
                );
            }

            $upd = $pdo->prepare(sprintf(
                'UPDATE police_profiles SET assigned_gate_id = :gid WHERE user_id = %s',
                $db->castUuid(':uid')
            ));
            $upd->bindValue(':gid', $normalizedGateId, $normalizedGateId !== null ? PDO::PARAM_INT : PDO::PARAM_NULL);
            $upd->bindValue(':uid', $targetUserId);
            $upd->execute();

            $this->audit->logTransactional(
                $adminId,
                $adminRole,
                $adminEmail,
                'ACCOUNT_GOVERNANCE',
                'POLICE_GATE_ASSIGNED',
                'police_profiles',
                (string) $prof['police_profile_id'],
                'SUCCESS',
                'Updated Police officer default gate assignment',
                ['assigned_gate_id' => $prof['assigned_gate_id']],
                ['assigned_gate_id' => $normalizedGateId]
            );
        });
    }

    public function unlockStaffAccount(array $adminCtx, string $targetUserId, string $scope = 'police'): void
    {
        $perm = $scope === 'employee' ? 'admin.employee.manage' : 'admin.police.manage';
        $this->assertAdminPermission($adminCtx, $perm);

        $adminId = (string) $adminCtx['user_id'];
        $adminRole = (string) ($adminCtx['roles'][0] ?? 'ADMIN');
        $adminEmail = (string) ($adminCtx['email'] ?? '');

        $this->db->transaction(function (Database $db) use ($targetUserId, $scope, $adminId, $adminRole, $adminEmail): void {
            $pdo = $db->pdo();
            $pdo->prepare(sprintf(
                'UPDATE users SET failed_login_attempts = 0, locked_until = NULL WHERE user_id = %s',
                $db->castUuid(':uid')
            ))->execute([':uid' => $targetUserId]);

            $this->audit->logTransactional(
                $adminId,
                $adminRole,
                $adminEmail,
                'ACCOUNT_GOVERNANCE',
                'STAFF_ACCOUNT_UNLOCKED',
                'users',
                $targetUserId,
                'SUCCESS',
                "Admin unlocked brute-force lockout ({$scope})"
            );
        });
    }

    private function assertAdminPermission(array $adminCtx, string $permission): void
    {
        if (empty($adminCtx['is_authenticated'])
            || !$this->rbac->hasAnyRole($adminCtx, [RbacService::ROLE_SUPER_ADMIN, RbacService::ROLE_ADMIN])
            || !$this->rbac->hasPermission($adminCtx, $permission)) {
            throw new AuthException('Access denied: administrator permission ' . $permission . ' is required.', 403);
        }
    }
}
