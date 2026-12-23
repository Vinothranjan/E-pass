<?php
declare(strict_types=1);

namespace Cvms\Pass;

/**
 * Classifies stored case_records metadata into transparent manual case states (M-24).
 * Guarantees visitor-submitted manual case details (even after Admin manual review)
 * are never misrepresented as officially verified from a court database.
 */
final class CaseVerificationClassifier
{
    /**
     * @return array{code: string, label: string, badge: string, detail: string}
     */
    public static function classify(?array $caseRow, ?string $purposeCode, string $workflowStatus): array
    {
        if ($caseRow === null) {
            return [
                'code'   => 'NOT_APPLICABLE',
                'label'  => 'Not Applicable',
                'badge'  => 'cvms-badge--neutral',
                'detail' => 'Case information is not applicable for this visitor category.',
            ];
        }

        if ($workflowStatus === 'REJECTED') {
            return [
                'code'   => 'VERIFICATION_FAILED',
                'label'  => 'Application Rejected',
                'badge'  => 'cvms-badge--danger',
                'detail' => 'Application or case details did not pass administrative review.',
            ];
        }

        $verificationStatus = strtoupper((string) ($caseRow['verification_status'] ?? ''));
        $outcome = strtoupper((string) ($caseRow['lookup_outcome'] ?? ''));
        $caseStatus = strtoupper((string) ($caseRow['case_status'] ?? $caseRow['official_case_status'] ?? ''));

        if ($caseStatus === 'DISPOSED' && strtoupper((string) $purposeCode) === 'CASE_HEARING') {
            return [
                'code'   => 'VERIFICATION_FAILED',
                'label'  => 'Case Disposed',
                'badge'  => 'cvms-badge--danger',
                'detail' => 'Case is declared DISPOSED; Case Hearing pass cannot be issued.',
            ];
        }

        if ($verificationStatus === 'MANUALLY_REVIEWED') {
            return [
                'code'   => 'MANUALLY_REVIEWED',
                'label'  => 'Manually Reviewed (Admin)',
                'badge'  => 'cvms-badge--info',
                'detail' => 'Manually entered case details reviewed by Administration (not verified via external court API).',
            ];
        }

        if ($verificationStatus === 'MANUAL_REVIEW_PENDING' || $workflowStatus === 'SUBMITTED' || $workflowStatus === 'UNDER_VERIFICATION') {
            return [
                'code'   => 'MANUAL_REVIEW_PENDING',
                'label'  => 'Manual Review Pending',
                'badge'  => 'cvms-badge--warn',
                'detail' => 'Visitor-submitted manual case details awaiting review.',
            ];
        }

        // Preserve historical pre-change legacy row compatibility without breaking existing rows
        if ($outcome === 'FOUND_VERIFIED' && !empty($caseRow['is_officially_verified'])) {
            return [
                'code'   => 'LEGACY_RECORD',
                'label'  => 'Historical Record',
                'badge'  => 'cvms-badge--neutral',
                'detail' => 'Historical application record preserved prior to M-24 manual-only workflow.',
            ];
        }

        return [
            'code'   => 'MANUALLY_ENTERED',
            'label'  => 'Manually Entered — Unverified',
            'badge'  => 'cvms-badge--warn',
            'detail' => 'Submitted manually by visitor. Not automatically verified against official court records.',
        ];
    }
}
