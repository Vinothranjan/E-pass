/* CVMS Shared Progressive-Enhancement JS (Strict CSP Compliant — No Inline Handlers) */
(function () {
  "use strict";
  document.addEventListener("click", function (e) {
    var toggle = e.target.closest("[data-toggle-password]");
    if (!toggle) return;
    var targetId = toggle.getAttribute("data-toggle-password");
    var input = document.getElementById(targetId);
    if (!input) return;
    var showing = input.type === "text";
    input.type = showing ? "password" : "text";
    toggle.textContent = showing ? "Show" : "Hide";
  });

  function getMissingPasswordRequirements(password) {
    var missing = [];
    if (password.length < 8) {
      missing.push("at least 8 characters");
    }
    if (!/[A-Z]/.test(password)) {
      missing.push("one uppercase letter (A-Z)");
    }
    if (!/[a-z]/.test(password)) {
      missing.push("one lowercase letter (a-z)");
    }
    if (!/[0-9]/.test(password)) {
      missing.push("one number (0-9)");
    }
    if (!/[^A-Za-z0-9]/.test(password)) {
      missing.push("one special character");
    }
    return missing;
  }

  function initPoliceRegistrationValidation() {
    var form = document.getElementById("police-register-form");
    if (!form) return;

    var pwInput = document.getElementById("pol_reg_password");
    var confirmInput = document.getElementById("pol_reg_confirm_password");
    var alertBox = document.getElementById("police-reg-client-alert");
    var alertMsg = document.getElementById("police-reg-client-alert-msg");
    var pwErrEl = document.getElementById("pol-reg-password-error");
    var confirmErrEl = document.getElementById("pol-reg-confirm-error");
    if (!pwInput || !confirmInput) return;

    var hasAttemptedSubmit = false;

    function clearErrors() {
      pwInput.classList.remove("is-error");
      confirmInput.classList.remove("is-error");
      if (pwErrEl) {
        pwErrEl.textContent = "";
        pwErrEl.classList.add("is-hidden");
      }
      if (confirmErrEl) {
        confirmErrEl.textContent = "";
        confirmErrEl.classList.add("is-hidden");
      }
      if (alertBox && alertMsg) {
        alertMsg.textContent = "";
        alertBox.classList.add("is-hidden");
      }
    }

    function validateFields(focusInvalid) {
      clearErrors();
      var pw = pwInput.value || "";
      var cf = confirmInput.value || "";
      var missing = getMissingPasswordRequirements(pw);

      if (missing.length > 0) {
        var msg = "Weak password: Password must contain " + missing.join(", ") + ".";
        pwInput.classList.add("is-error");
        if (pwErrEl) {
          pwErrEl.textContent = msg;
          pwErrEl.classList.remove("is-hidden");
        }
        if (alertBox && alertMsg) {
          alertMsg.textContent = msg;
          alertBox.classList.remove("is-hidden");
        }
        if (focusInvalid) {
          if (alertBox) alertBox.scrollIntoView({ behavior: "smooth", block: "nearest" });
          pwInput.focus();
        }
        return false;
      }

      if (pw !== cf) {
        var matchMsg = "Password and confirmation password do not match.";
        confirmInput.classList.add("is-error");
        if (confirmErrEl) {
          confirmErrEl.textContent = matchMsg;
          confirmErrEl.classList.remove("is-hidden");
        }
        if (alertBox && alertMsg) {
          alertMsg.textContent = matchMsg;
          alertBox.classList.remove("is-hidden");
        }
        if (focusInvalid) {
          if (alertBox) alertBox.scrollIntoView({ behavior: "smooth", block: "nearest" });
          confirmInput.focus();
        }
        return false;
      }

      return true;
    }

    form.addEventListener("submit", function (e) {
      hasAttemptedSubmit = true;
      if (!validateFields(true)) {
        e.preventDefault();
      }
    });

    pwInput.addEventListener("input", function () {
      if (hasAttemptedSubmit) validateFields(false);
    });
    confirmInput.addEventListener("input", function () {
      if (hasAttemptedSubmit) validateFields(false);
    });
  }

  document.addEventListener("DOMContentLoaded", initPoliceRegistrationValidation);
})();
