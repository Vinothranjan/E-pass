<?php
declare(strict_types=1);

namespace Cvms\Integration;

use Cvms\Auth\RbacService;
use Cvms\Core\AuditLogger;
use Cvms\Core\Database;
use Cvms\Core\Security;
use Cvms\Core\SettingsRepository;
use DateTimeImmutable;
use InvalidArgumentException;
use PDO;

/**
 * M-24 Manual Case Information Handling & Validation Service.
 * Replaces automatic CNR court API retrieval with conditional, purpose-driven
 * manual case entry, format validation, and transparent verification-status tracking.
 *
 * Strictly guarantees manually submitted case records are never labeled as
 * officially verified from an external court database.
 */
final class ManualCaseService
{
    public const SOURCE_MANUALLY_ENTERED = 'MANUALLY_ENTERED';

    public const STATUS_MANUALLY_ENTERED      = 'MANUALLY_ENTERED';
    public const STATUS_MANUAL_REVIEW_PENDING = 'MANUAL_REVIEW_PENDING';
    public const STATUS_MANUALLY_REVIEWED     = 'MANUALLY_REVIEWED';

    public function __construct(
        private Database $db,
        private SettingsRepository $settings,
        private AuditLogger $audit
    ) {
    }

    public static function normalizeCnr(string $rawCnr): string
    {
        return strtoupper(preg_replace('/\s+/', '', trim($rawCnr)) ?? '');
    }

    /**
     * Format validation only: confirms 16-character alphanumeric CNR syntax
     * (4 uppercase state/district chars + 12 alphanumeric chars). Never implies existence in a registry.
     */
    public static function isValidCnrSyntax(string $cnr): bool
    {
        return preg_match('/^[A-Z]{4}[A-Z0-9]{12}$/', $cnr) === 1;
    }

    /**
     * Validates and normalizes Litigant manual case details conditionally by visit purpose (M-3, M-24).
     *
     * @return array{
     *   cnr_number: ?string,
     *   case_number: ?string,
     *   case_type: ?string,
     *   case_title: ?string,
     *   court_name: ?string,
     *   case_stage: ?string,
     *   case_status: ?string,
     *   hearing_date: ?string,
     *   visit_purpose_code: string,
     *   lookup_outcome: string,
     *   data_source: string,
     *   verification_status: string,
     *   is_officially_verified: bool
     * }
     */
    public function validateAndNormalizeLitigantCase(
        string $purposeCode,
        array $input,
        string $requestedVisitDate,
        string $today
    ): array {
        $purpose = strtoupper(trim($purposeCode));

        $cnr         = self::normalizeCnr((string) ($input['cnr_number'] ?? ''));
        $caseNumber  = trim((string) ($input['manual_case_number'] ?? $input['case_number'] ?? ''));
        $caseType    = trim((string) ($input['manual_case_type'] ?? $input['case_type'] ?? ''));
        $caseTitle   = trim((string) ($input['manual_party_names'] ?? $input['manual_case_title'] ?? $input['case_title'] ?? ''));
        $courtName   = trim((string) ($input['manual_court_name'] ?? $input['court_name'] ?? ''));
        $caseStage   = trim((string) ($input['manual_case_stage'] ?? $input['case_stage'] ?? ''));
        $caseStatus  = trim((string) ($input['manual_case_status'] ?? $input['case_status'] ?? ''));
        $hearingDate = trim((string) ($input['manual_hearing_date'] ?? $input['hearing_date'] ?? ''));

        if ($cnr !== '' && !self::isValidCnrSyntax($cnr)) {
            throw new InvalidArgumentException('CNR number must be a valid 16-character alphanumeric reference (e.g., MHAU010012342026).');
        }

        if ($hearingDate !== '') {
            $this->assertCalendarDate($hearingDate, 'Hearing date');
        }

        if ($purpose === 'CASE_HEARING') {
            if ($cnr === '') {
                throw new InvalidArgumentException('CNR number (16 characters) is required for a Case Hearing visit.');
            }
            if (mb_strlen($caseNumber) < 2) {
                throw new InvalidArgumentException('Manual Case Number is required for a Case Hearing visit.');
            }
            if (mb_strlen($caseType) < 2) {
                throw new InvalidArgumentException('Case Type (e.g., Civil Suit, Criminal Appeal, Writ) is required for a Case Hearing visit.');
            }
            if (mb_strlen($caseTitle) < 3) {
                throw new InvalidArgumentException('Case Title / Parties Names are required for a Case Hearing visit.');
            }
            if (mb_strlen($courtName) < 2) {
                throw new InvalidArgumentException('Presiding Court Name is required for a Case Hearing visit.');
            }
            if ($hearingDate === '') {
                throw new InvalidArgumentException('Hearing Date is required for a Case Hearing visit.');
            }
            if ($hearingDate < $today) {
                throw new InvalidArgumentException('Declared Hearing Date cannot be in the past.');
            }
            if (strtoupper($caseStatus) === 'DISPOSED') {
                throw new InvalidArgumentException('Cases declared as DISPOSED are not eligible for a Case Hearing visit pass.');
            }
            if ($requestedVisitDate !== $hearingDate) {
                throw new InvalidArgumentException(
                    "Case Hearing visit date ({$requestedVisitDate}) must match your declared Hearing Date ({$hearingDate})."
                );
            }
            $maxDays = $this->settings->getInt('pass.hearing_advance_booking_days', 7);
            $maxAllowed = (new DateTimeImmutable($today))->modify("+{$maxDays} days")->format('Y-m-d');
            if ($requestedVisitDate > $maxAllowed) {
                throw new InvalidArgumentException("Case Hearing registration opens {$maxDays} days prior to the declared hearing date.");
            }
        } elseif ($purpose === 'ADVOCATE_VISIT') {
            if ($cnr === '') {
                throw new InvalidArgumentException('CNR number (16 characters) is required for an Advocate Visit.');
            }
            if (mb_strlen($caseNumber) < 2) {
                throw new InvalidArgumentException('Case Number is required for an Advocate Visit.');
            }
            if (mb_strlen($courtName) < 2) {
                throw new InvalidArgumentException('Court Name is required for an Advocate Visit.');
            }
        } elseif ($purpose !== 'OTHER_LEGITIMATE') {
            throw new InvalidArgumentException('Unsupported litigant visit purpose.');
        }

        return [
            'cnr_number'             => $cnr !== '' ? $cnr : null,
            'case_number'            => $caseNumber !== '' ? $caseNumber : null,
            'case_type'              => $caseType !== '' ? $caseType : null,
            'case_title'             => $caseTitle !== '' ? $caseTitle : null,
            'court_name'             => $courtName !== '' ? $courtName : null,
            'case_stage'             => $caseStage !== '' ? $caseStage : null,
            'case_status'            => $caseStatus !== '' ? strtoupper($caseStatus) : null,
            'hearing_date'           => $hearingDate !== '' ? $hearingDate : null,
            'visit_purpose_code'     => $purpose,
            'lookup_outcome'         => self::SOURCE_MANUALLY_ENTERED,
            'data_source'            => self::SOURCE_MANUALLY_ENTERED,
            'verification_status'    => self::STATUS_MANUALLY_ENTERED,
            'is_officially_verified' => false,
        ];
    }

    /**
     * Persists a manually entered case record strictly bound 1-to-1 with an application.
     */
    public function persistManualCaseRecord(string $applicationId, array $caseData, string $now): string
    {
        $recordId = Security::uuidV4();
        $sql = sprintf(
            'INSERT INTO case_records (
                case_record_id, application_id, cnr_number, lookup_outcome, is_officially_verified,
                case_type, case_status, visit_purpose_code, data_source, verification_status,
                manual_case_number, manual_court_name, manual_party_names, manual_case_stage, manual_hearing_date,
                created_at, updated_at
            ) VALUES (
                %s, %s, :cnr, :outcome, FALSE,
                :ctype, :cstat, :vpc, :dsrc, :vstat,
                :mcn, :mcourt, :mparties, :mstg, :mhd,
                :cat, :uat
            )',
            $this->db->castUuid(':cid'),
            $this->db->castUuid(':aid')
        );

        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute([
            ':cid'      => $recordId,
            ':aid'      => $applicationId,
            ':cnr'      => $caseData['cnr_number'] ?? null,
            ':outcome'  => (string) ($caseData['lookup_outcome'] ?? self::SOURCE_MANUALLY_ENTERED),
            ':ctype'    => $caseData['case_type'] ?? null,
            ':cstat'    => $caseData['case_status'] ?? null,
            ':vpc'      => $caseData['visit_purpose_code'] ?? null,
            ':dsrc'     => (string) ($caseData['data_source'] ?? self::SOURCE_MANUALLY_ENTERED),
            ':vstat'    => (string) ($caseData['verification_status'] ?? self::STATUS_MANUALLY_ENTERED),
            ':mcn'      => $caseData['case_number'] ?? null,
            ':mcourt'   => $caseData['court_name'] ?? null,
            ':mparties' => $caseData['case_title'] ?? null,
            ':mstg'     => $caseData['case_stage'] ?? null,
            ':mhd'      => $caseData['hearing_date'] ?? null,
            ':cat'      => $now,
            ':uat'      => $now,
        ]);

        return $recordId;
    }

    /**
     * Records an Admin manual verification decision on visitor-submitted case information (M-14 / M-24).
     * Never sets is_officially_verified = TRUE.
     */
    public function updateManualReviewStatus(
        array $adminUser,
        string $applicationId,
        string $newStatus,
        string $reviewNotes = ''
    ): array {
        $cleanStatus = strtoupper(trim($newStatus));
        if (!in_array($cleanStatus, [self::STATUS_MANUAL_REVIEW_PENDING, self::STATUS_MANUALLY_REVIEWED], true)) {
            throw new InvalidArgumentException('Invalid manual case verification status.');
        }

        $cleanNotes = trim($reviewNotes);
        if ($cleanStatus === self::STATUS_MANUALLY_REVIEWED && mb_strlen($cleanNotes) < 5) {
            throw new InvalidArgumentException('Please enter brief manual review notes (at least 5 characters) when marking manually reviewed.');
        }

        return $this->db->transaction(function (Database $db) use ($adminUser, $applicationId, $cleanStatus, $cleanNotes): array {
            $pdo = $db->pdo();
            $sel = $pdo->prepare(sprintf(
                'SELECT case_record_id, verification_status FROM case_records WHERE application_id = %s%s',
                $db->castUuid(':aid'),
                $db->forUpdate()
            ));
            $sel->execute([':aid' => $applicationId]);
            $row = $sel->fetch(PDO::FETCH_ASSOC);

            if (!$row) {
                throw new InvalidArgumentException('No case record is attached to this application.');
            }

            $oldStatus = (string) ($row['verification_status'] ?? self::STATUS_MANUALLY_ENTERED);
            $adminId = (string) $adminUser['user_id'];
            $now = Security::utcNow();

            $upd = sprintf(
                'UPDATE case_records
                 SET verification_status = :vstat,
                     reviewed_by_admin_id = %s,
                     reviewed_at = :rat,
                     review_notes = :rnotes,
                     updated_at = :uat
                 WHERE application_id = %s',
                $db->castUuid(':admin_id'),
                $db->castUuid(':aid')
            );
            $pdo->prepare($upd)->execute([
                ':vstat'    => $cleanStatus,
                ':admin_id' => $adminId,
                ':rat'      => $now,
                ':rnotes'   => $cleanNotes !== '' ? $cleanNotes : null,
                ':uat'      => $now,
                ':aid'      => $applicationId,
            ]);

            $this->audit->logTransactional(
                $adminId,
                (string) ($adminUser['roles'][0] ?? RbacService::ROLE_ADMIN),
                (string) ($adminUser['email'] ?? $adminId),
                'VISITOR_APPLICATION',
                'MANUAL_CASE_REVIEW_UPDATED',
                'case_records',
                (string) $row['case_record_id'],
                'SUCCESS',
                $cleanNotes !== '' ? $cleanNotes : 'Manual case verification status updated to ' . $cleanStatus,
                ['verification_status' => $oldStatus],
                ['verification_status' => $cleanStatus, 'is_officially_verified' => false]
            );

            return [
                'case_record_id'      => (string) $row['case_record_id'],
                'verification_status' => $cleanStatus,
                'reviewed_at'         => $now,
            ];
        });
    }

    private function assertCalendarDate(string $date, string $label): void
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            throw new InvalidArgumentException("{$label} must be in YYYY-MM-DD format.");
        }
        $dt = DateTimeImmutable::createFromFormat('Y-m-d', $date);
        if (!$dt || $dt->format('Y-m-d') !== $date) {
            throw new InvalidArgumentException("{$label} is not a valid calendar date.");
        }
    }
}
