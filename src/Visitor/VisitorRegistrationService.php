<?php
declare(strict_types=1);

namespace Cvms\Visitor;

use Cvms\Auth\RbacService;
use Cvms\Core\AuditLogger;
use Cvms\Core\Database;
use Cvms\Core\Security;
use Cvms\Core\SettingsRepository;
use Cvms\Integration\ManualCaseService;
use Cvms\Notification\NotificationService;
use Cvms\Ocr\AadhaarPrivacyParser;
use Cvms\Ocr\VisitorDocumentService;
use Cvms\Pass\CaseVerificationClassifier;
use Cvms\Pass\PassGenerationHandoff;
use Cvms\Pass\PassGenerationService;
use InvalidArgumentException;
use PDO;

/**
 * Handles complete server-side validation and ACID persistence for:
 * - M-3 Litigant Registration (Self & On-Behalf, Manual M-24 case info entry, 3 conditional purposes)
 * - M-4 Others Registration (Witness, Companion, Police Visitor, Court Attendee, Court Observer)
 * - M-5 Compulsory Supporting Document & OCR review persistence
 * - M-6 Automatic Visitor Pass Generation trigger & Handoff for validated standard apps
 * - M-27 Non-blocking Notification dispatch
 */
final class VisitorRegistrationService
{
    private const SESSION_SUBMIT_TOKENS = '_cvms_used_submit_tokens';

    public function __construct(
        private Database $db,
        private VisitorCatalogRepository $catalog,
        private ManualCaseService $manualCase,
        private VisitorDocumentService $docService,
        private AadhaarPrivacyParser $privacyParser,
        private PassGenerationHandoff $passHandoff,
        private SettingsRepository $settings,
        private AuditLogger $audit,
        private ?PassGenerationService $passService = null,
        private ?NotificationService $notifications = null
    ) {
    }

    /**
     * Submits a Litigant registration (Self or On-Behalf).
     */
    public function submitLitigant(array $input): array
    {
        if ($this->settings->getBool('campus.maintenance_mode', false)) {
            throw new InvalidArgumentException('New visitor registrations are temporarily paused during scheduled campus system maintenance.');
        }

        $this->consumeSubmissionToken((string) ($input['submission_token'] ?? ''));

        if (empty($input['declaration_accepted'])) {
            throw new InvalidArgumentException('You must confirm the declaration before submitting.');
        }

        $category = $this->catalog->findCategoryByCode('LITIGANT');
        if ($category === null) {
            throw new \RuntimeException('Litigant category configuration missing.');
        }

        $mode = strtoupper(trim((string) ($input['application_mode'] ?? 'SELF')));
        if (!in_array($mode, ['SELF', 'ON_BEHALF'], true)) {
            throw new InvalidArgumentException('Invalid litigant application mode.');
        }

        $purposeCode = strtoupper(trim((string) ($input['purpose_code'] ?? '')));
        $purpose = $this->catalog->findPurposeByCode($purposeCode);
        if ($purpose === null || !in_array((string) $purpose['applicable_group'], ['LITIGANT', 'BOTH'], true)) {
            throw new InvalidArgumentException('Please select a valid litigant visit purpose.');
        }

        $stagedToken = trim((string) ($input['staged_doc_token'] ?? ''));
        $stagedEntry = $this->docService->getStagedDocumentForSession($stagedToken);
        if ($stagedEntry === null) {
            throw new InvalidArgumentException('A validated supporting government-issued document upload is compulsory.');
        }
        if (empty($input['ocr_review_confirmed'])) {
            throw new InvalidArgumentException('Please review and confirm the extracted/manual document details.');
        }

        // Validate Actual Litigant & Applicant cleanly as separate persons
        $litigantData = $this->extractPersonData($input, 'litigant_', true, $mode === 'SELF');
        $partyRole = strtoupper(trim((string) ($input['litigant_party_role'] ?? '')));
        if (!in_array($partyRole, ['PETITIONER', 'RESPONDENT', 'COMPLAINANT', 'ACCUSED', 'OTHER'], true)) {
            throw new InvalidArgumentException('Please select the litigant party role.');
        }

        if ($mode === 'ON_BEHALF') {
            $applicantData = $this->extractPersonData($input, 'applicant_', true, true);
            $relationship = trim((string) ($input['relationship_to_litigant'] ?? ''));
            $onBehalfReason = strtoupper(trim((string) ($input['on_behalf_reason'] ?? '')));
            if ($relationship === '' || !in_array($onBehalfReason, ['ARRESTED_IN_CUSTODY', 'HOSPITALIZED_INCAPACITATED', 'ELDERLY_MINOR_UNABLE', 'OTHER'], true)) {
                throw new InvalidArgumentException('Relationship and reason why the litigant cannot apply personally are required.');
            }
            $passHolderChoice = strtoupper(trim((string) ($input['pass_holder_role'] ?? 'APPLICANT')));
            if (!in_array($passHolderChoice, ['APPLICANT', 'ACTUAL_LITIGANT'], true)) {
                $passHolderChoice = 'APPLICANT';
            }
        } else {
            $applicantData = $litigantData;
            $relationship = null;
            $onBehalfReason = null;
            $passHolderChoice = 'ACTUAL_LITIGANT';
        }

        // Purpose, Visit Date & Conditional Manual Case Information Rules (M-3, M-24)
        $requestedDate = trim((string) ($input['requested_visit_date'] ?? ''));
        $this->assertValidCalendarDate($requestedDate, 'Requested visit date');
        $today = $this->todayLocalDate();
        if ($requestedDate < $today) {
            throw new InvalidArgumentException('Visit date cannot be in the past.');
        }

        $advocateName = trim((string) ($input['advocate_name'] ?? ''));
        $advocateBarId = trim((string) ($input['advocate_bar_id'] ?? ''));
        $meetingNotes = trim((string) ($input['meeting_purpose_notes'] ?? ''));
        $purposeDesc = trim((string) ($input['purpose_description'] ?? ''));

        if ($purposeCode === 'ADVOCATE_VISIT' && $advocateName === '') {
            throw new InvalidArgumentException('Advocate name is required for an Advocate Visit.');
        }
        if ($purposeCode === 'OTHER_LEGITIMATE' && mb_strlen($purposeDesc) < 10) {
            throw new InvalidArgumentException('Please provide a clear description (at least 10 characters) for your legitimate court-related visit.');
        }

        $manualCaseData = $this->manualCase->validateAndNormalizeLitigantCase(
            $purposeCode,
            $input,
            $requestedDate,
            $today
        );

        // Standard validated Litigant workflows (including manual Case Hearing meeting rules) do not force Admin bottleneck
        $requiresAdminApproval = (bool) $purpose['requires_admin_approval'];
        $workflowStatus = $requiresAdminApproval ? 'SUBMITTED' : 'APPROVED';
        $referenceNo = $this->generateReferenceNumber();
        $reviewedFields = $this->extractReviewedOcrFields($input, $passHolderChoice === 'APPLICANT' ? $applicantData : $litigantData);

        $result = $this->db->transaction(function (Database $db) use (
            $category,
            $purpose,
            $purposeCode,
            $mode,
            $applicantData,
            $litigantData,
            $passHolderChoice,
            $partyRole,
            $relationship,
            $onBehalfReason,
            $input,
            $advocateName,
            $advocateBarId,
            $meetingNotes,
            $requestedDate,
            $purposeDesc,
            $requiresAdminApproval,
            $workflowStatus,
            $referenceNo,
            $manualCaseData,
            $stagedToken,
            $reviewedFields
        ): array {
            $appId = Security::uuidV4();
            $now = Security::utcNow();

            $litigantPersonId = $this->insertPerson($litigantData);
            $applicantPersonId = $mode === 'ON_BEHALF'
                ? $this->insertPerson($applicantData)
                : $litigantPersonId;
            $passHolderPersonId = ($mode === 'ON_BEHALF' && $passHolderChoice === 'APPLICANT')
                ? $applicantPersonId
                : $litigantPersonId;

            $this->insertApplication(
                $appId,
                $referenceNo,
                (int) $category['category_id'],
                (int) $purpose['purpose_id'],
                $mode,
                $applicantPersonId,
                $litigantPersonId,
                $passHolderPersonId,
                $requestedDate,
                $purposeDesc !== '' ? $purposeDesc : ($purpose['display_name'] ?? $purposeCode),
                $requiresAdminApproval,
                $workflowStatus,
                $now
            );

            $litSql = sprintf(
                'INSERT INTO litigant_application_details (
                    application_id, relationship_to_litigant, on_behalf_reason, on_behalf_notes,
                    is_litigant_in_custody, litigant_party_role, advocate_name, advocate_bar_id, meeting_purpose_notes
                ) VALUES (%s, :rel, :ob_reason, :ob_notes, :custody, :prole, :adv_name, :adv_bar, :mnotes)',
                $db->castUuid(':aid')
            );
            $stmtLit = $db->pdo()->prepare($litSql);
            $stmtLit->bindValue(':aid', $appId);
            $stmtLit->bindValue(':rel', $relationship);
            $stmtLit->bindValue(':ob_reason', $onBehalfReason);
            $stmtLit->bindValue(':ob_notes', trim((string) ($input['on_behalf_notes'] ?? '')) ?: null);
            $stmtLit->bindValue(':custody', $onBehalfReason === 'ARRESTED_IN_CUSTODY', PDO::PARAM_BOOL);
            $stmtLit->bindValue(':prole', $partyRole);
            $stmtLit->bindValue(':adv_name', $advocateName !== '' ? $advocateName : null);
            $stmtLit->bindValue(':adv_bar', $advocateBarId !== '' ? $advocateBarId : null);
            $stmtLit->bindValue(':mnotes', $meetingNotes !== '' ? $meetingNotes : null);
            $stmtLit->execute();

            $this->manualCase->persistManualCaseRecord($appId, $manualCaseData, $now);

            $docResult = $this->docService->commitDocumentAndOcrReview($stagedToken, $appId, $passHolderPersonId, $reviewedFields);

            $this->insertStatusHistory($appId, null, 'SUBMITTED', 'Litigant application submitted (' . $mode . ')', $now);
            if (!$requiresAdminApproval) {
                $this->insertStatusHistory($appId, 'SUBMITTED', 'APPROVED', 'Standard manual case & document validation passed', $now);
            }

            $issuedPass = null;
            $finalStatus = $workflowStatus;
            if (!$requiresAdminApproval
                && $this->passService !== null
                && $this->settings->getBool('pass.auto_issue_standard_enabled', true)
            ) {
                $issuedPass = $this->passService->issuePassWithinTransaction($appId, 'AUTO_VALIDATED');
                $finalStatus = 'PASS_GENERATED';
            }

            $this->audit->logTransactional(
                null,
                RbacService::ROLE_PUBLIC_VISITOR,
                $applicantData['mobile_number'] ?? $applicantData['full_name'],
                'VISITOR_APPLICATION',
                'VISITOR_APPLICATION_SUBMITTED',
                'visitor_applications',
                $appId,
                'SUCCESS',
                'Litigant registration mode=' . $mode . ', case_source=MANUALLY_ENTERED',
                null,
                [
                    'reference_number'        => $referenceNo,
                    'category_code'           => 'LITIGANT',
                    'purpose_code'            => $purposeCode,
                    'requires_admin_approval' => $requiresAdminApproval,
                    'is_officially_verified'  => false,
                    'case_data_source'        => ManualCaseService::SOURCE_MANUALLY_ENTERED,
                    'case_verification_status'=> $manualCaseData['verification_status'],
                    'workflow_status'         => $finalStatus,
                ]
            );

            $caseBadge = CaseVerificationClassifier::classify(
                [
                    'lookup_outcome'         => $manualCaseData['lookup_outcome'],
                    'verification_status'    => $manualCaseData['verification_status'],
                    'case_status'            => $manualCaseData['case_status'],
                    'is_officially_verified' => false,
                ],
                $purposeCode,
                $finalStatus
            );

            $handoff = $this->passHandoff->prepareHandoffPayload(
                $appId,
                $referenceNo,
                $passHolderPersonId,
                'LITIGANT',
                $purposeCode,
                $requestedDate,
                $requiresAdminApproval,
                $finalStatus,
                false,
                $issuedPass
            );

            return [
                'application_id'    => $appId,
                'reference_number'  => $referenceNo,
                'workflow_status'   => $finalStatus,
                'document_id'       => $docResult['document_id'],
                'case_verification' => $caseBadge,
                'pass'              => $issuedPass,
                'm6_handoff'        => $handoff,
            ];
        });

        // Post-commit non-blocking session auth & M-27 notification dispatch
        $notifyContact = ($passHolderChoice === 'APPLICANT') ? $applicantData : $litigantData;
        if (!empty($result['pass']['pass_id']) && $this->passService !== null) {
            $this->passService->authorizePassInSession((string) $result['pass']['pass_id'], (string) $result['application_id']);
            $this->notifications?->notifyPassGenerated(
                (string) $result['application_id'],
                $referenceNo,
                (string) $result['pass']['pass_number'],
                $notifyContact['email'] ?? ($applicantData['email'] ?? null),
                $notifyContact['mobile_number'] ?? ($applicantData['mobile_number'] ?? null),
                $requestedDate
            );
        } elseif ($requiresAdminApproval) {
            $this->notifications?->notifyApplicationSubmitted(
                (string) $result['application_id'],
                $referenceNo,
                $applicantData['email'] ?? ($litigantData['email'] ?? null),
                $applicantData['mobile_number'] ?? ($litigantData['mobile_number'] ?? null)
            );
        }

        return $result;
    }

    /**
     * Submits an Others registration (Witness, Companion, Police Visitor, Court Attendee, Court Observer).
     */
    public function submitOthers(array $input): array
    {
        if ($this->settings->getBool('campus.maintenance_mode', false)) {
            throw new InvalidArgumentException('New visitor registrations are temporarily paused during scheduled campus system maintenance.');
        }

        $this->consumeSubmissionToken((string) ($input['submission_token'] ?? ''));

        if (empty($input['declaration_accepted'])) {
            throw new InvalidArgumentException('You must confirm the declaration before submitting.');
        }

        $categoryCode = strtoupper(trim((string) ($input['category_code'] ?? '')));
        $category = $this->catalog->findCategoryByCode($categoryCode);
        if ($category === null || (string) $category['primary_group'] !== 'OTHERS') {
            throw new InvalidArgumentException('Please select a valid Others visitor subcategory.');
        }

        $stagedToken = trim((string) ($input['staged_doc_token'] ?? ''));
        $stagedEntry = $this->docService->getStagedDocumentForSession($stagedToken);
        if ($stagedEntry === null) {
            throw new InvalidArgumentException('A compulsory government-issued supporting document image is required.');
        }
        if (empty($input['ocr_review_confirmed'])) {
            throw new InvalidArgumentException('Please review and confirm the extracted/manual document details.');
        }

        $visitorData = $this->extractPersonData($input, 'visitor_', true, true);
        $requestedDate = trim((string) ($input['requested_visit_date'] ?? ''));
        $this->assertValidCalendarDate($requestedDate, 'Requested visit date');
        if ($requestedDate < $this->todayLocalDate()) {
            throw new InvalidArgumentException('Visit date cannot be in the past.');
        }

        $purposeMap = [
            'OTHERS_COURT_OBSERVER'    => 'COURT_OBSERVATION',
            'OTHERS_WITNESS'           => 'WITNESS_APPEARANCE',
            'OTHERS_WITNESS_COMPANION' => 'COMPANION_SUPPORT',
            'OTHERS_POLICE'            => 'OFFICIAL_POLICE_DUTY',
            'OTHERS_COURT_ATTENDEE'    => 'GENERAL_COURT_ATTENDANCE',
        ];
        $purposeCode = $purposeMap[$categoryCode] ?? 'GENERAL_COURT_ATTENDANCE';
        $purpose = $this->catalog->findPurposeByCode($purposeCode);
        if ($purpose === null) {
            throw new \RuntimeException('Visit purpose mapping missing: ' . $purposeCode);
        }

        $purposeDesc = trim((string) ($input['purpose_description'] ?? ''));
        $obsCaseRef = trim((string) ($input['observer_case_ref'] ?? ''));
        $obsCourt = trim((string) ($input['observer_court_name'] ?? ''));
        $obsParties = trim((string) ($input['observer_party_context'] ?? ''));
        $witnessSummons = trim((string) ($input['witness_summons_ref'] ?? ''));
        $witnessCourt = trim((string) ($input['witness_court_name'] ?? ''));
        $primaryWitnessName = trim((string) ($input['primary_witness_name'] ?? ''));
        $primaryWitnessRef = trim((string) ($input['primary_witness_ref'] ?? ''));
        $companionRel = trim((string) ($input['companion_relationship'] ?? ''));
        $polBadge = trim((string) ($input['visiting_police_badge_no'] ?? ''));
        $polUnit = trim((string) ($input['visiting_police_unit'] ?? ''));
        $polDutyRef = trim((string) ($input['visiting_police_duty_ref'] ?? ''));

        $isObserver = ($categoryCode === 'OTHERS_COURT_OBSERVER');
        if ($isObserver) {
            if (mb_strlen($purposeDesc) < 10) {
                throw new InvalidArgumentException('Detailed purpose of visit is compulsory for observing ongoing court proceedings.');
            }
            if ($obsCaseRef === '' || $obsCourt === '') {
                throw new InvalidArgumentException('Relevant case details (Case Number/CNR and Presiding Court) are compulsory for court observers.');
            }
        } else {
            if ($purposeDesc === '') {
                throw new InvalidArgumentException('Purpose of visit is required.');
            }
            if ($categoryCode === 'OTHERS_WITNESS_COMPANION' && $primaryWitnessName === '') {
                throw new InvalidArgumentException('Primary witness name is required for a Witness Companion.');
            }
            if ($categoryCode === 'OTHERS_POLICE' && ($polBadge === '' || $polUnit === '')) {
                throw new InvalidArgumentException('Badge number and police station/unit are required for visiting Police officers.');
            }
        }

        // Ongoing court observers unconditionally require Admin approval before pass generation
        $requiresAdminApproval = $isObserver || (bool) $category['requires_admin_approval'];
        $workflowStatus = $requiresAdminApproval ? 'SUBMITTED' : 'APPROVED';
        $referenceNo = $this->generateReferenceNumber();
        $reviewedFields = $this->extractReviewedOcrFields($input, $visitorData);

        $result = $this->db->transaction(function (Database $db) use (
            $category,
            $categoryCode,
            $purpose,
            $purposeCode,
            $visitorData,
            $requestedDate,
            $purposeDesc,
            $requiresAdminApproval,
            $workflowStatus,
            $referenceNo,
            $obsCaseRef,
            $obsCourt,
            $obsParties,
            $witnessSummons,
            $witnessCourt,
            $primaryWitnessName,
            $primaryWitnessRef,
            $companionRel,
            $polBadge,
            $polUnit,
            $polDutyRef,
            $stagedToken,
            $reviewedFields
        ): array {
            $appId = Security::uuidV4();
            $now = Security::utcNow();

            $personId = $this->insertPerson($visitorData);

            $this->insertApplication(
                $appId,
                $referenceNo,
                (int) $category['category_id'],
                (int) $purpose['purpose_id'],
                'SELF',
                $personId,
                $personId,
                $personId,
                $requestedDate,
                $purposeDesc,
                $requiresAdminApproval,
                $workflowStatus,
                $now
            );

            $othSql = sprintf(
                'INSERT INTO others_application_details (
                    application_id, observer_case_ref, observer_court_name, observer_party_context,
                    witness_summons_ref, witness_court_name,
                    primary_witness_name, primary_witness_ref, companion_relationship,
                    visiting_police_badge_no, visiting_police_unit, visiting_police_duty_ref
                ) VALUES (%s, :ocr, :ocn, :opc, :wsr, :wcn, :pwn, :pwr, :crel, :pbadge, :punit, :pduty)',
                $db->castUuid(':aid')
            );
            $db->pdo()->prepare($othSql)->execute([
                ':aid'    => $appId,
                ':ocr'    => $obsCaseRef !== '' ? $obsCaseRef : null,
                ':ocn'    => $obsCourt !== '' ? $obsCourt : null,
                ':opc'    => $obsParties !== '' ? $obsParties : null,
                ':wsr'    => $witnessSummons !== '' ? $witnessSummons : null,
                ':wcn'    => $witnessCourt !== '' ? $witnessCourt : null,
                ':pwn'    => $primaryWitnessName !== '' ? $primaryWitnessName : null,
                ':pwr'    => $primaryWitnessRef !== '' ? $primaryWitnessRef : null,
                ':crel'   => $companionRel !== '' ? $companionRel : null,
                ':pbadge' => $polBadge !== '' ? $polBadge : null,
                ':punit'  => $polUnit !== '' ? $polUnit : null,
                ':pduty'  => $polDutyRef !== '' ? $polDutyRef : null,
            ]);

            $docResult = $this->docService->commitDocumentAndOcrReview($stagedToken, $appId, $personId, $reviewedFields);

            $this->insertStatusHistory($appId, null, 'SUBMITTED', 'Others application submitted (' . $categoryCode . ')', $now);
            if (!$requiresAdminApproval) {
                $this->insertStatusHistory($appId, 'SUBMITTED', 'APPROVED', 'Standard validation passed', $now);
            }

            $issuedPass = null;
            $finalStatus = $workflowStatus;
            if (!$requiresAdminApproval
                && $this->passService !== null
                && $this->settings->getBool('pass.auto_issue_standard_enabled', true)
            ) {
                $issuedPass = $this->passService->issuePassWithinTransaction($appId, 'AUTO_VALIDATED');
                $finalStatus = 'PASS_GENERATED';
            }

            $this->audit->logTransactional(
                null,
                RbacService::ROLE_PUBLIC_VISITOR,
                $visitorData['mobile_number'] ?? $visitorData['full_name'],
                'VISITOR_APPLICATION',
                'VISITOR_APPLICATION_SUBMITTED',
                'visitor_applications',
                $appId,
                'SUCCESS',
                'Others registration subcategory=' . $categoryCode,
                null,
                [
                    'reference_number'        => $referenceNo,
                    'category_code'           => $categoryCode,
                    'requires_admin_approval' => $requiresAdminApproval,
                    'workflow_status'         => $finalStatus,
                ]
            );

            $caseBadge = CaseVerificationClassifier::classify(null, $purposeCode, $finalStatus);

            $handoff = $this->passHandoff->prepareHandoffPayload(
                $appId,
                $referenceNo,
                $personId,
                $categoryCode,
                $purposeCode,
                $requestedDate,
                $requiresAdminApproval,
                $finalStatus,
                false,
                $issuedPass
            );

            return [
                'application_id'    => $appId,
                'reference_number'  => $referenceNo,
                'workflow_status'   => $finalStatus,
                'document_id'       => $docResult['document_id'],
                'case_verification' => $caseBadge,
                'pass'              => $issuedPass,
                'm6_handoff'        => $handoff,
            ];
        });

        if (!empty($result['pass']['pass_id']) && $this->passService !== null) {
            $this->passService->authorizePassInSession((string) $result['pass']['pass_id'], (string) $result['application_id']);
            $this->notifications?->notifyPassGenerated(
                (string) $result['application_id'],
                $referenceNo,
                (string) $result['pass']['pass_number'],
                $visitorData['email'] ?? null,
                $visitorData['mobile_number'] ?? null,
                $requestedDate
            );
        } elseif ($requiresAdminApproval) {
            $this->notifications?->notifyApplicationSubmitted(
                (string) $result['application_id'],
                $referenceNo,
                $visitorData['email'] ?? null,
                $visitorData['mobile_number'] ?? null
            );
        }

        return $result;
    }

    public function issueSubmissionToken(): string
    {
        $tok = bin2hex(random_bytes(16));
        $_SESSION['_cvms_active_submit_tokens'][$tok] = time();
        return $tok;
    }

    private function consumeSubmissionToken(string $token): void
    {
        $clean = trim($token);
        if ($clean === '' || empty($_SESSION['_cvms_active_submit_tokens'][$clean])) {
            throw new InvalidArgumentException('Duplicate or expired submission detected. Please refresh the form to submit again.');
        }
        unset($_SESSION['_cvms_active_submit_tokens'][$clean]);
        $_SESSION[self::SESSION_SUBMIT_TOKENS][$clean] = time();
    }

    private function extractPersonData(array $input, string $prefix, bool $requireName, bool $requireMobile): array
    {
        $fullName = trim((string) ($input[$prefix . 'full_name'] ?? ''));
        $mobile   = trim((string) ($input[$prefix . 'mobile_number'] ?? ''));
        $email    = Security::normalizeEmail((string) ($input[$prefix . 'email'] ?? ''));
        $gender   = trim((string) ($input[$prefix . 'gender'] ?? ''));
        $dob      = trim((string) ($input[$prefix . 'date_of_birth'] ?? ''));
        $ageRaw   = trim((string) ($input[$prefix . 'age_years'] ?? ''));
        $address  = trim((string) ($input[$prefix . 'address_text'] ?? ''));
        $docCode  = trim((string) ($input[$prefix . 'gov_id_type'] ?? 'MASKED_AADHAAR'));
        $maskedId = trim((string) ($input[$prefix . 'gov_id_masked_number'] ?? ''));

        if ($requireName && $fullName === '') {
            throw new InvalidArgumentException("Full name is required ({$prefix}).");
        }
        if ($requireMobile && !preg_match('/^[0-9+\-\s]{7,20}$/', $mobile)) {
            throw new InvalidArgumentException("Valid mobile number is required ({$prefix}).");
        }
        if ($mobile !== '' && !preg_match('/^[0-9+\-\s]{7,20}$/', $mobile)) {
            throw new InvalidArgumentException("Mobile number format is invalid ({$prefix}).");
        }
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException("Email format is invalid ({$prefix}).");
        }

        $docType = $docCode !== '' ? $this->catalog->findDocumentTypeByCode($docCode) : null;
        if ($docType !== null && !empty($docType['aadhaar_masking_required']) && $maskedId !== '') {
            if ($this->privacyParser->containsUnmasked12DigitAadhaar($maskedId)) {
                throw new InvalidArgumentException('Full 12-digit unmasked Aadhaar number cannot be entered. Use masked format (XXXX-XXXX-1234).');
            }
        }

        $dobVal = null;
        if ($dob !== '') {
            $this->assertValidCalendarDate($dob, 'Date of birth');
            $dobVal = $dob;
        }
        $ageVal = ($ageRaw !== '' && is_numeric($ageRaw)) ? (int) $ageRaw : null;

        return [
            'full_name'            => $fullName,
            'mobile_number'        => $mobile !== '' ? $mobile : null,
            'email'                => $email !== '' ? $email : null,
            'gender'               => $gender !== '' ? $gender : null,
            'date_of_birth'        => $dobVal,
            'age_years'            => $ageVal,
            'address_text'         => $address !== '' ? $this->privacyParser->maskAadhaarText($address) : null,
            'doc_type_id'          => $docType ? (int) $docType['doc_type_id'] : null,
            'gov_id_masked_number' => $maskedId !== '' ? $this->privacyParser->maskAadhaarText($maskedId) : null,
        ];
    }

    private function extractReviewedOcrFields(array $input, array $fallbackPerson): array
    {
        return [
            'full_name'  => trim((string) ($input['ocr_reviewed_name'] ?? $fallbackPerson['full_name'])),
            'masked_id'  => trim((string) ($input['ocr_reviewed_masked_id'] ?? ($fallbackPerson['gov_id_masked_number'] ?? ''))),
            'dob_or_yob' => trim((string) ($input['ocr_reviewed_dob'] ?? ($fallbackPerson['date_of_birth'] ?? ''))),
            'gender'     => trim((string) ($input['ocr_reviewed_gender'] ?? ($fallbackPerson['gender'] ?? ''))),
            'address'    => trim((string) ($input['ocr_reviewed_address'] ?? ($fallbackPerson['address_text'] ?? ''))),
        ];
    }

    private function insertPerson(array $p): string
    {
        $pid = Security::uuidV4();
        $sql = sprintf(
            'INSERT INTO visitor_persons (
                person_id, full_name, mobile_number, email, gender, date_of_birth,
                age_years, address_text, doc_type_id, gov_id_masked_number, created_at
            ) VALUES (%s, :fn, :mob, :em, :gen, :dob, :age, :addr, :dtid, :gid, :cat)',
            $this->db->castUuid(':pid')
        );
        $this->db->pdo()->prepare($sql)->execute([
            ':pid'  => $pid,
            ':fn'   => $p['full_name'],
            ':mob'  => $p['mobile_number'],
            ':em'   => $p['email'],
            ':gen'  => $p['gender'],
            ':dob'  => $p['date_of_birth'],
            ':age'  => $p['age_years'],
            ':addr' => $p['address_text'],
            ':dtid' => $p['doc_type_id'],
            ':gid'  => $p['gov_id_masked_number'],
            ':cat'  => Security::utcNow(),
        ]);
        return $pid;
    }

    private function insertApplication(
        string $appId,
        string $referenceNo,
        int $categoryId,
        int $purposeId,
        string $mode,
        string $applicantPersonId,
        string $actualVisitorPersonId,
        string $passHolderPersonId,
        string $requestedVisitDate,
        string $purposeDescription,
        bool $requiresAdminApproval,
        string $workflowStatus,
        string $now
    ): void {
        $sql = sprintf(
            'INSERT INTO visitor_applications (
                application_id, reference_number, category_id, purpose_id, application_mode,
                applicant_person_id, actual_visitor_person_id, pass_holder_person_id,
                requested_visit_date, purpose_description, requires_admin_approval,
                workflow_status, declaration_accepted, submitted_at, updated_at
            ) VALUES (
                %s, :ref, :cid, :pid, :mode,
                %s, %s, %s,
                :vdate, :pdesc, :req_app,
                :wstat, TRUE, :sub_at, :upd_at
            )',
            $this->db->castUuid(':aid'),
            $this->db->castUuid(':apid'),
            $this->db->castUuid(':vpid'),
            $this->db->castUuid(':phpid')
        );
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->bindValue(':aid', $appId);
        $stmt->bindValue(':ref', $referenceNo);
        $stmt->bindValue(':cid', $categoryId, PDO::PARAM_INT);
        $stmt->bindValue(':pid', $purposeId, PDO::PARAM_INT);
        $stmt->bindValue(':mode', $mode);
        $stmt->bindValue(':apid', $applicantPersonId);
        $stmt->bindValue(':vpid', $actualVisitorPersonId);
        $stmt->bindValue(':phpid', $passHolderPersonId);
        $stmt->bindValue(':vdate', $requestedVisitDate);
        $stmt->bindValue(':pdesc', $purposeDescription);
        $stmt->bindValue(':req_app', $requiresAdminApproval, PDO::PARAM_BOOL);
        $stmt->bindValue(':wstat', $workflowStatus);
        $stmt->bindValue(':sub_at', $now);
        $stmt->bindValue(':upd_at', $now);
        $stmt->execute();
    }

    private function insertStatusHistory(string $appId, ?string $fromStatus, string $toStatus, string $note, string $now): void
    {
        $sql = sprintf(
            'INSERT INTO application_status_history (
                status_history_id, application_id, from_status, to_status, change_note, changed_at
            ) VALUES (%s, %s, :from_s, :to_s, :note, :at)',
            $this->db->castUuid(':shid'),
            $this->db->castUuid(':aid')
        );
        $this->db->pdo()->prepare($sql)->execute([
            ':shid'   => Security::uuidV4(),
            ':aid'    => $appId,
            ':from_s' => $fromStatus,
            ':to_s'   => $toStatus,
            ':note'   => $note,
            ':at'     => $now,
        ]);
    }

    private function generateReferenceNumber(): string
    {
        return 'CVMS-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(4)));
    }

    private function assertValidCalendarDate(string $date, string $label): void
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            throw new InvalidArgumentException("{$label} must be in YYYY-MM-DD format.");
        }
        $dt = \DateTimeImmutable::createFromFormat('Y-m-d', $date);
        if (!$dt || $dt->format('Y-m-d') !== $date) {
            throw new InvalidArgumentException("{$label} is not a valid calendar date.");
        }
    }

    private function todayLocalDate(): string
    {
        return date('Y-m-d');
    }
}
