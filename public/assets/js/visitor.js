/**
 * CVMS Phase 5: Visitor Portal Client Behavior (CSP-compliant, zero inline JS).
 */
(function () {
  'use strict';

  function byId(id) {
    return document.getElementById(id);
  }

  function setHidden(el, hidden) {
    if (!el) return;
    el.classList.toggle('is-hidden', Boolean(hidden));
  }

  function setRequired(id, isRequired) {
    var el = byId(id);
    if (!el) return;
    el.required = Boolean(isRequired);
  }

  function getCsrfToken(form) {
    if (!form) return '';
    var input = form.querySelector('input[name="csrf_token"]');
    return input ? input.value : '';
  }

  // =========================================================================
  // M-2: Visitor Category Selection
  // =========================================================================
  function initCategorySelection() {
    var form = byId('category-select-form');
    if (!form) return;

    var radioLitigant = byId('radio-cat-litigant');
    var radioOthers = byId('radio-cat-others');
    var cardLitigant = byId('card-cat-litigant');
    var cardOthers = byId('card-cat-others');
    var othersPanel = byId('others-subcategory-panel');

    function syncCategoryUI() {
      var isOthers = Boolean(radioOthers && radioOthers.checked);
      if (cardLitigant) cardLitigant.classList.toggle('is-selected', !isOthers);
      if (cardOthers) cardOthers.classList.toggle('is-selected', isOthers);
      setHidden(othersPanel, !isOthers);
    }

    if (radioLitigant) radioLitigant.addEventListener('change', syncCategoryUI);
    if (radioOthers) radioOthers.addEventListener('change', syncCategoryUI);
    syncCategoryUI();
  }

  // =========================================================================
  // M-3: Litigant Registration Mode, Purpose Date Lock, and M-24 CNR Lookup
  // =========================================================================
  function initLitigantRegistration() {
    var form = byId('litigant-registration-form');
    if (!form) return;

    var modeSelf = byId('mode_self');
    var modeOnBehalf = byId('mode_on_behalf');
    var onBehalfCard = byId('on-behalf-applicant-card');
    var litigantMobReq = byId('litigant-mobile-req');

    function syncApplicationMode() {
      var onBehalf = Boolean(modeOnBehalf && modeOnBehalf.checked);
      setHidden(onBehalfCard, !onBehalf);
      setHidden(litigantMobReq, onBehalf);
      setRequired('litigant_mobile_number', !onBehalf);
      setRequired('applicant_full_name', onBehalf);
      setRequired('applicant_mobile_number', onBehalf);
      setRequired('relationship_to_litigant', onBehalf);
    }

    if (modeSelf) modeSelf.addEventListener('change', syncApplicationMode);
    if (modeOnBehalf) modeOnBehalf.addEventListener('change', syncApplicationMode);
    syncApplicationMode();

    // Purpose & Manual Case Information conditional enforcement (M-3 / M-24)
    var purposeSelect = byId('purpose_code');
    var visitDateInput = byId('requested_visit_date');
    var visitDateHint = byId('visit-date-hint');
    var advPanel = byId('purpose-advocate-panel');
    var otherPanel = byId('purpose-other-panel');
    var hearingWrapper = byId('hearing-date-wrapper');
    var manualHearingInput = byId('manual_hearing_date');
    var cnrInput = byId('cnr_number');
    var reviewBtn = byId('btn-review-litigant');
    var reviewCard = byId('litigant-review-card');

    function setReqBadge(badgeId, isRequired) {
      var badge = byId(badgeId);
      if (badge) {
        badge.classList.toggle('is-hidden', !isRequired);
      }
    }

    function syncPurposeUI() {
      if (!purposeSelect) return;
      var code = purposeSelect.value;
      var isHearing = code === 'CASE_HEARING';
      var isAdvocate = code === 'ADVOCATE_VISIT';
      var isOther = code === 'OTHER_LEGITIMATE';

      setHidden(advPanel, !isAdvocate);
      setHidden(otherPanel, !isOther);
      setRequired('advocate_name', isAdvocate);
      setRequired('purpose_description', isOther);

      // Conditional required manual case fields per purpose
      setRequired('cnr_number', !isOther);
      setRequired('manual_case_number', !isOther);
      setRequired('manual_court_name', !isOther);
      setRequired('manual_case_type', isHearing);
      setRequired('manual_party_names', isHearing);
      setRequired('manual_hearing_date', isHearing);
      setHidden(hearingWrapper, isAdvocate);

      setReqBadge('req-cnr', !isOther);
      setReqBadge('req-case-no', !isOther);
      setReqBadge('req-court', !isOther);
      setReqBadge('req-case-type', isHearing);
      setReqBadge('req-parties', isHearing);
      setReqBadge('req-hearing-date', isHearing);

      if (visitDateInput) {
        visitDateInput.readOnly = false;
        visitDateInput.classList.remove('cvms-input--locked');
        if (isHearing && manualHearingInput) {
          if (manualHearingInput.value && visitDateInput.value !== manualHearingInput.value) {
            visitDateInput.value = manualHearingInput.value;
          } else if (!manualHearingInput.value && visitDateInput.value) {
            manualHearingInput.value = visitDateInput.value;
          }
        }
        if (visitDateHint) {
          visitDateHint.textContent = isHearing
            ? 'For Case Hearing, Visit Date must match your manually entered Hearing Date (not Disposed).'
            : (isAdvocate
              ? 'Hearing Date is not required for Advocate Consultation visits.'
              : 'Select your planned court visit date. CNR and Hearing Date are optional for Other Legitimate Visits.');
        }
      }
      refreshReviewCard();
    }

    function refreshReviewCard() {
      if (!reviewCard || reviewCard.classList.contains('is-hidden')) return;
      var valOf = function (id) {
        var el = byId(id);
        return el && el.value ? el.value.trim() : '';
      };
      var modeLabel = modeOnBehalf && modeOnBehalf.checked ? 'ON_BEHALF' : 'SELF';
      var visitorName = valOf('litigant_full_name') || '—';
      var purposeLabel = purposeSelect ? (purposeSelect.options[purposeSelect.selectedIndex]?.text || purposeSelect.value) : '—';
      var vDate = valOf('requested_visit_date') || '—';
      var cnr = valOf('cnr_number').toUpperCase() || 'Not Provided';
      var caseNo = valOf('manual_case_number') || 'Not Provided';
      var caseType = valOf('manual_case_type') || '—';
      var court = valOf('manual_court_name') || 'Not Provided';
      var hearing = (purposeSelect && purposeSelect.value === 'ADVOCATE_VISIT')
        ? 'Not Applicable (Advocate Visit)'
        : (valOf('manual_hearing_date') || 'Not Provided');
      var parties = valOf('manual_party_names') || '—';
      var caseStatus = valOf('manual_case_status') || 'Not Specified';

      if (byId('rev-visitor-mode')) byId('rev-visitor-mode').textContent = visitorName + ' (' + modeLabel + ')';
      if (byId('rev-purpose-date')) byId('rev-purpose-date').textContent = purposeLabel + ' · ' + vDate;
      if (byId('rev-cnr')) byId('rev-cnr').textContent = cnr;
      if (byId('rev-case-no-type')) byId('rev-case-no-type').textContent = caseNo + ' · ' + caseType;
      if (byId('rev-court')) byId('rev-court').textContent = court;
      if (byId('rev-hearing-date')) byId('rev-hearing-date').textContent = hearing;
      if (byId('rev-parties-status')) byId('rev-parties-status').textContent = parties + ' [' + caseStatus + ']';
    }

    if (purposeSelect) purposeSelect.addEventListener('change', syncPurposeUI);
    if (manualHearingInput && visitDateInput) {
      manualHearingInput.addEventListener('change', function () {
        if (purposeSelect && purposeSelect.value === 'CASE_HEARING' && manualHearingInput.value) {
          visitDateInput.value = manualHearingInput.value;
        }
        refreshReviewCard();
      });
      visitDateInput.addEventListener('change', function () {
        if (purposeSelect && purposeSelect.value === 'CASE_HEARING' && visitDateInput.value) {
          manualHearingInput.value = visitDateInput.value;
        }
        refreshReviewCard();
      });
    }
    if (cnrInput) {
      cnrInput.addEventListener('input', function () {
        cnrInput.value = (cnrInput.value || '').replace(/\s+/g, '').toUpperCase();
      });
    }
    if (reviewBtn && reviewCard) {
      reviewBtn.addEventListener('click', function () {
        var wasHidden = reviewCard.classList.contains('is-hidden');
        setHidden(reviewCard, !wasHidden);
        reviewBtn.textContent = wasHidden ? 'Hide Review Summary' : 'Review Details';
        refreshReviewCard();
      });
    }
    form.addEventListener('input', refreshReviewCard);
    syncPurposeUI();
  }

  // =========================================================================
  // M-4: Others Registration Subcategories
  // =========================================================================
  function initOthersRegistration() {
    var form = byId('others-registration-form');
    if (!form) return;

    var catSelect = byId('others_category_code');
    var observerBanner = byId('observer-approval-banner');
    var subpanels = [
      'OTHERS_COURT_OBSERVER',
      'OTHERS_WITNESS',
      'OTHERS_WITNESS_COMPANION',
      'OTHERS_POLICE'
    ];

    function syncSubcategoryUI() {
      if (!catSelect) return;
      var selected = catSelect.value;

      setHidden(observerBanner, selected !== 'OTHERS_COURT_OBSERVER');
      subpanels.forEach(function (code) {
        setHidden(byId('subpanel-' + code), selected !== code);
      });

      setRequired('observer_case_ref', selected === 'OTHERS_COURT_OBSERVER');
      setRequired('observer_court_name', selected === 'OTHERS_COURT_OBSERVER');
      setRequired('primary_witness_name', selected === 'OTHERS_WITNESS_COMPANION');
      setRequired('visiting_police_badge_no', selected === 'OTHERS_POLICE');
      setRequired('visiting_police_unit', selected === 'OTHERS_POLICE');
    }

    if (catSelect) catSelect.addEventListener('change', syncSubcategoryUI);
    syncSubcategoryUI();
  }

  // =========================================================================
  // M-5 & M-25: Supporting Document Upload, Preview & OCR Review Binding
  // =========================================================================
  function initDocumentUploadAndOcr() {
    var form = byId('litigant-registration-form') || byId('others-registration-form');
    if (!form) return;

    var btnUpload = byId('btn-upload-ocr');
    var fileInput = byId('supporting_document');
    var docTypeSelect = byId('upload_doc_type_code');
    var tokenInput = byId('staged_doc_token');
    var statusBox = byId('ocr-upload-status');
    var statusTitle = byId('ocr-status-title');
    var statusText = byId('ocr-status-text');
    var previewBox = byId('doc-preview-box');

    function setUploadAlert(cls, title, msg) {
      if (!statusBox) return;
      statusBox.className = 'cvms-alert ' + cls;
      if (statusTitle) statusTitle.textContent = title;
      if (statusText) statusText.textContent = msg;
    }

    function fillIfEmpty(id, val) {
      var el = byId(id);
      if (el && val && el.value.trim() === '') {
        el.value = val;
      }
    }

    function renderPreview(previewBase, token, mimeType, fileName) {
      if (!previewBox) return;
      while (previewBox.firstChild) {
        previewBox.removeChild(previewBox.firstChild);
      }

      if (mimeType === 'application/pdf') {
        var badge = document.createElement('span');
        badge.className = 'cvms-badge cvms-badge--info';
        badge.textContent = 'PDF Staged: ' + fileName;
        previewBox.appendChild(badge);
      } else {
        var img = document.createElement('img');
        img.src = previewBase + '?token=' + encodeURIComponent(token);
        img.alt = 'Staged supporting document preview';
        previewBox.appendChild(img);
      }
    }

    if (btnUpload && fileInput) {
      btnUpload.addEventListener('click', function () {
        var endpoint = form.getAttribute('data-ocr-endpoint');
        var previewBase = form.getAttribute('data-preview-url');
        if (!endpoint) return;

        if (!fileInput.files || fileInput.files.length === 0) {
          setUploadAlert('cvms-alert--danger', 'No File Selected', 'Please select a JPG, PNG, or PDF supporting document first.');
          return;
        }

        btnUpload.disabled = true;
        setUploadAlert('cvms-alert--info', 'Validating & Running OCR...', 'Checking file signature, Aadhaar privacy rules, and OCR extraction.');

        var fd = new FormData();
        fd.append('supporting_document', fileInput.files[0]);
        fd.append('doc_type_code', docTypeSelect ? docTypeSelect.value : 'MASKED_AADHAAR');
        fd.append('csrf_token', getCsrfToken(form));

        fetch(endpoint, { method: 'POST', body: fd, credentials: 'same-origin' })
          .then(function (resp) { return resp.json(); })
          .then(function (payload) {
            if (!payload.ok || !payload.data) {
              if (tokenInput) tokenInput.value = '';
              setUploadAlert('cvms-alert--danger', 'Upload Rejected', payload.error || 'Document validation failed.');
              return;
            }

            var d = payload.data;
            var ocr = d.ocr || {};
            var fields = ocr.extracted_fields || {};
            if (tokenInput) tokenInput.value = d.staged_token || '';

            renderPreview(previewBase, d.staged_token, d.mime_type, d.original_filename || 'document');

            if (ocr.ocr_status === 'SUCCESS' || ocr.ocr_status === 'PARTIAL') {
              setUploadAlert(
                'cvms-alert--success',
                'Document Staged & OCR Complete (' + ocr.ocr_status + ')',
                'Review extracted values below and correct any mistakes. OCR is never authenticity proof.'
              );
            } else {
              setUploadAlert(
                'cvms-alert--warn',
                'Document Staged (' + (ocr.ocr_status || 'MANUAL') + ')',
                ocr.error_message || 'OCR unavailable; please enter/confirm details manually below.'
              );
            }

            if (byId('ocr_reviewed_name') && fields.full_name) byId('ocr_reviewed_name').value = fields.full_name;
            if (byId('ocr_reviewed_masked_id') && fields.masked_id) byId('ocr_reviewed_masked_id').value = fields.masked_id;
            if (byId('ocr_reviewed_dob') && fields.dob_or_yob) byId('ocr_reviewed_dob').value = fields.dob_or_yob;
            if (byId('ocr_reviewed_gender') && fields.gender) byId('ocr_reviewed_gender').value = fields.gender;
            if (byId('ocr_reviewed_address') && fields.address) byId('ocr_reviewed_address').value = fields.address;

            // Convenience prefill into Others / Litigant empty fields without overwriting user input
            fillIfEmpty('visitor_full_name', fields.full_name);
            fillIfEmpty('visitor_gov_id_masked_number', fields.masked_id);
            fillIfEmpty('visitor_address_text', fields.address);
            if (docTypeSelect) {
              var visType = byId('visitor_gov_id_type');
              var litType = byId('litigant_gov_id_type');
              if (visType) visType.value = docTypeSelect.value;
              if (litType) litType.value = docTypeSelect.value;
            }
          })
          .catch(function () {
            setUploadAlert('cvms-alert--danger', 'Upload Error', 'Failed to upload document to server.');
          })
          .finally(function () { btnUpload.disabled = false; });
      });
    }

    // Double-submit guard on final form POST
    form.addEventListener('submit', function () {
      var submitBtn = byId('btn-submit-registration');
      if (submitBtn) {
        submitBtn.disabled = true;
        submitBtn.textContent = 'Submitting Application...';
      }
    });
  }

  document.addEventListener('DOMContentLoaded', function () {
    initCategorySelection();
    initLitigantRegistration();
    initOthersRegistration();
    initDocumentUploadAndOcr();

    document.addEventListener('click', function (e) {
      if (e.target && e.target.closest('[data-print-pass]')) {
        window.print();
      }
    });
  });
})();
