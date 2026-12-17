/**
 * Purple Festival Gujarat 2027 — Public Registration Forms Controller (DELEGATE & EXHIBITOR)
 * Zero-framework Vanilla JS handling conditional sections, live word counter,
 * review-before-submit summary, anonymous session CSRF, accessible honeypot,
 * Idempotency-Key submission, Razorpay Checkout (when server-configured),
 * inline validation feedback, and confirmation screens with scannable QR pass.
 */
(function () {
  'use strict';

  function escHtml(str) {
    return String(str == null ? '' : str)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#39;');
  }

  function generateIdempotencyKey(categoryCode) {
    if (window.crypto && typeof window.crypto.randomUUID === 'function') {
      return 'pfg-' + categoryCode.toLowerCase() + '-' + window.crypto.randomUUID();
    }
    return 'pfg-' + categoryCode.toLowerCase() + '-' + Date.now() + '-' + Math.random().toString(36).slice(2, 10);
  }

  function getCheckedValues(form, name) {
    var out = [];
    form.querySelectorAll('input[name="' + name + '"]:checked').forEach(function (el) {
      out.push(el.value);
    });
    return out;
  }

  function getRadioValue(form, name) {
    var el = form.querySelector('input[name="' + name + '"]:checked');
    return el ? el.value : '';
  }

  function getFieldValue(form, name) {
    var el = form.querySelector('[name="' + name + '"]');
    return el ? (el.value || '').trim() : '';
  }

  function countWords(text) {
    var cleaned = String(text || '').trim();
    if (!cleaned) return 0;
    return cleaned.split(/\s+/).filter(Boolean).length;
  }

  function formatDayLabels(days) {
    var map = {
      DAY_1: 'Day 1 (Thu, 28 Jan 2027)',
      DAY_2: 'Day 2 (Fri, 29 Jan 2027)',
      DAY_3: 'Day 3 (Sat, 30 Jan 2027)'
    };
    return (Array.isArray(days) ? days : []).map(function (d) {
      return map[String(d).toUpperCase()] || d;
    });
  }

  function formatStallLabel(code) {
    var map = {
      NGO: 'NGO',
      ASSISTIVE_TECHNOLOGY: 'Assistive Technology',
      STARTUP: 'Startup'
    };
    return map[String(code || '').toUpperCase()] || code || 'Not selected';
  }

  function init() {
    var boot = window.__PFG_FORM_BOOT__;
    var form = document.getElementById('pfg-category-form');
    if (!boot || !form) return;

    var categoryCode = String(boot.categoryCode || '').toUpperCase();
    var categoryName = String(boot.categoryName || categoryCode);
    var csrfToken = String(boot.csrfToken || '');
    var razorpayConfig = boot.razorpay || { enabled: false, keyId: '', pricing: {} };
    var idempotencyKey = generateIdempotencyKey(categoryCode);
    var submitting = false;

    var errorSummary = document.getElementById('pfg-form-error-summary');
    var reviewBtn = document.getElementById('pfg-btn-review');
    var submitBtn = document.getElementById('pfg-btn-submit');
    var prevBtn = document.getElementById('pfg-btn-prev');
    var nextBtn = document.getElementById('pfg-btn-next');
    var nextBtnLabel = document.getElementById('pfg-btn-next-label');
    var cancelBtn = document.getElementById('pfg-btn-cancel');
    var reviewPanel = document.getElementById('pfg-review-panel');
    var confirmationPanel = document.getElementById('pfg-confirmation-panel');

    var waveStepper = document.getElementById('pfg-wave-stepper');
    var waveProgressFill = document.getElementById('pfg-wave-progress-path');
    var waveStepCounter = document.getElementById('pfg-wave-step-counter');
    var waveStepTitle = document.getElementById('pfg-wave-step-title');
    var wizardSteps = Array.prototype.slice.call(form.querySelectorAll('[data-wizard-step]'));
    var totalSteps = wizardSteps.length;
    var currentStep = 1;

    function computeStepCompletion(stepNum) {
      if (categoryCode === 'ATTENDEE') {
        if (stepNum === 1) {
          var fn = getFieldValue(form, 'fullName');
          var fnScore = fn.length >= 2 ? 1 : (fn.length === 1 ? 0.35 : 0);

          var em = getFieldValue(form, 'email');
          var emScore = /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(em)
            ? 1
            : (/^[^\s@]+@/.test(em) ? 0.65 : (em.length >= 2 ? 0.3 : 0));

          var phDigits = getFieldValue(form, 'phone').replace(/\D/g, '');
          var phScore = phDigits.length >= 7 ? 1 : (phDigits.length >= 4 ? 0.55 : (phDigits.length >= 1 ? 0.25 : 0));

          var countryValid = getFieldValue(form, 'country').length >= 2;
          var reqScore = (fnScore + emScore + phScore) / 3;

          if (fnScore === 1 && emScore === 1 && phScore === 1 && countryValid) {
            return 1;
          }

          var optFilled = 0;
          if (getFieldValue(form, 'preferredLanguage')) optFilled += 1;
          if (getFieldValue(form, 'cityDistrict')) optFilled += 1;
          if (getFieldValue(form, 'state')) optFilled += 1;

          var combined = reqScore + (optFilled * 0.05);
          if (!countryValid) {
            combined = Math.min(combined, 0.72);
          }
          return Math.max(0, Math.min(0.84, combined));
        }

        if (stepNum === 2) {
          var items = [];
          var pwdVal = getRadioValue(form, 'isPersonWithDisability');
          items.push((pwdVal === 'YES' || pwdVal === 'NO') ? 1 : 0);

          var ag = getRadioValue(form, 'ageGroup');
          items.push(ag ? 1 : 0);

          var behalf = !!(document.getElementById('pfg-registering-behalf') && document.getElementById('pfg-registering-behalf').checked);
          if (ag === 'UNDER_18' || behalf) {
            var gn = getFieldValue(form, 'guardianName');
            items.push(gn.length >= 2 ? 1 : (gn.length === 1 ? 0.4 : 0));
            items.push(getFieldValue(form, 'guardianRelationship') ? 1 : 0);
          }

          var tags = getCheckedValues(form, 'selfIdentificationTags[]');
          items.push(tags.length > 0 ? 1 : 0);

          var sum = 0;
          var allDone = true;
          for (var i = 0; i < items.length; i += 1) {
            sum += items[i];
            if (items[i] < 1) allDone = false;
          }
          if (allDone) return 1;

          var base = items.length > 0 ? (sum / items.length) : 0;
          var opt2 = 0;
          if (getFieldValue(form, 'gender')) opt2 += 1;
          if (getFieldValue(form, 'organizationName')) opt2 += 1;
          if (getFieldValue(form, 'designation')) opt2 += 1;
          if (pwdVal === 'YES' && (getCheckedValues(form, 'disabilityCategoryCodes[]').length > 0 || getFieldValue(form, 'disabilitySelfDescription'))) {
            opt2 += 1;
          }
          return Math.max(0, Math.min(0.85, base + (opt2 * 0.04)));
        }

        if (stepNum === 3) {
          return getCheckedValues(form, 'attendingDays[]').length > 0 ? 1 : 0;
        }

        return 1;
      }

      // Generic fallback for any future multi-step wizard form
      var panel = wizardSteps[stepNum - 1];
      if (!panel) return 0;
      var reqEls = panel.querySelectorAll('input[required]:not([type="hidden"]), select[required], textarea[required]');
      if (!reqEls.length) return 0;
      var seenNames = {};
      var total = 0;
      var filled = 0;
      reqEls.forEach(function (el) {
        if (el.closest('[hidden]')) return;
        var key = (el.type === 'radio' || el.type === 'checkbox') ? (el.name || el.id) : (el.name || el.id || String(total));
        if (seenNames[key]) return;
        seenNames[key] = true;
        total += 1;
        if (el.type === 'radio') {
          if (getRadioValue(form, el.name)) filled += 1;
        } else if (el.type === 'checkbox') {
          if (el.checked) filled += 1;
        } else if ((el.value || '').trim().length > 0) {
          filled += 1;
        }
      });
      return total > 0 ? (filled / total) : 0;
    }

    function updateStepperProgress() {
      if (!waveProgressFill || totalSteps <= 1) return;
      var segments = totalSteps - 1;
      var fraction = 0;

      if (currentStep >= totalSteps) {
        fraction = 1;
      } else {
        var stepFill = computeStepCompletion(currentStep);
        var segProgress = stepFill > 0.001 ? (0.14 + Math.min(1, stepFill) * 0.72) : 0;
        fraction = ((currentStep - 1) + segProgress) / segments;
      }

      fraction = Math.max(0, Math.min(1, fraction));
      var formatted = fraction.toFixed(4);
      waveProgressFill.style.setProperty('--pfg-step-progress', formatted);
      waveProgressFill.setAttribute('data-progress', formatted);
    }

    function getStepTitle(stepNum) {
      var panel = wizardSteps[stepNum - 1];
      return panel ? (panel.getAttribute('data-step-title') || ('Step ' + stepNum)) : ('Step ' + stepNum);
    }

    function clearFieldWrapError(wrap) {
      if (!wrap) return;
      wrap.classList.remove('pfg-has-error');
      wrap.querySelectorAll('[aria-invalid="true"]').forEach(function (ctrl) {
        ctrl.removeAttribute('aria-invalid');
      });
      wrap.querySelectorAll('.pfg-field-error').forEach(function (msg) {
        if (msg.parentNode) msg.parentNode.removeChild(msg);
      });
    }

    function clearInlineFieldErrors() {
      form.querySelectorAll('[data-field-wrap]').forEach(clearFieldWrapError);
    }

    function renderInlineFieldErrors(errs) {
      clearInlineFieldErrors();
      var firstControl = null;
      Object.keys(errs || {}).forEach(function (fieldKey) {
        var wrap = form.querySelector('[data-field-wrap="' + fieldKey + '"]');
        if (!wrap) return;
        wrap.classList.add('pfg-has-error');
        var errId = 'pfg-inline-err-' + fieldKey;
        var p = document.createElement('p');
        p.id = errId;
        p.className = 'pfg-field-error';
        p.setAttribute('role', 'alert');
        p.textContent = errs[fieldKey];
        wrap.appendChild(p);

        var ctrl = wrap.querySelector('input:not([type="hidden"]), select, textarea');
        if (ctrl) {
          ctrl.setAttribute('aria-invalid', 'true');
          var existingDesc = (ctrl.getAttribute('aria-describedby') || '').trim();
          if (existingDesc.indexOf(errId) === -1) {
            ctrl.setAttribute('aria-describedby', (existingDesc ? existingDesc + ' ' : '') + errId);
          }
          if (!firstControl) firstControl = ctrl;
        }
      });
      return firstControl;
    }

    form.addEventListener('input', function (ev) {
      var wrap = ev.target && ev.target.closest ? ev.target.closest('[data-field-wrap]') : null;
      if (wrap && wrap.classList.contains('pfg-has-error')) {
        clearFieldWrapError(wrap);
      }
      updateStepperProgress();
    });
    form.addEventListener('change', function (ev) {
      var wrap = ev.target && ev.target.closest ? ev.target.closest('[data-field-wrap]') : null;
      if (wrap && wrap.classList.contains('pfg-has-error')) {
        clearFieldWrapError(wrap);
      }
      updateStepperProgress();
    });

    function validateStep(stepNum) {
      var errs = {};
      if (categoryCode === 'EXHIBITOR') {
        var exName = getFieldValue(form, 'fullName');
        if (!exName || exName.length < 2) errs.fullName = 'Please enter your full name.';
        var exOrg = getFieldValue(form, 'organizationName');
        if (!exOrg || exOrg.length < 2) errs.organizationName = 'Please enter your organisation or startup name.';
        var exEmail = getFieldValue(form, 'email');
        if (!exEmail || !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(exEmail)) {
          errs.email = 'Please enter a valid email address.';
        }
        var exPhone = getFieldValue(form, 'phone');
        if (!exPhone || exPhone.replace(/\D/g, '').length < 7) {
          errs.phone = 'Please enter a valid mobile or WhatsApp number.';
        }
        var stallCat = getRadioValue(form, 'stallCategory');
        if (!stallCat) errs.stallCategory = 'Please select your exhibition stall category (NGO, Assistive Technology, or Startup).';
        var exPwd = getRadioValue(form, 'isPersonWithDisability');
        if (exPwd !== 'YES' && exPwd !== 'NO') {
          errs.isPersonWithDisability = 'Please indicate Yes or No for whether you are a person with a disability.';
        }
        var desc = getFieldValue(form, 'exhibitionDescription');
        if (!desc || desc.length < 10) {
          errs.exhibitionDescription = 'Please describe your exhibition (around 100 words).';
        }
        return errs;
      }

      if (stepNum === 1) {
        var fn = getFieldValue(form, 'fullName');
        if (!fn || fn.length < 2) errs.fullName = 'Please enter the delegate’s full name.';
        var em = getFieldValue(form, 'email');
        if (!em || !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(em)) {
          errs.email = 'Please enter a valid email address.';
        }
        var ph = getFieldValue(form, 'phone');
        var digits = ph.replace(/\D/g, '');
        if (!ph || digits.length < 7) {
          errs.phone = 'Please enter a valid mobile or WhatsApp number.';
        }
        var ctry = getFieldValue(form, 'country');
        if (!ctry || ctry.length < 2) {
          errs.country = 'Please enter your country.';
        }
      } else if (stepNum === 2) {
        if (categoryCode === 'ATTENDEE') {
          var pwdVal = getRadioValue(form, 'isPersonWithDisability');
          if (pwdVal !== 'YES' && pwdVal !== 'NO') {
            errs.isPersonWithDisability = 'Please select Yes or No for whether you are a person with a disability.';
          }
          var ag = getRadioValue(form, 'ageGroup');
          if (!ag) errs.ageGroup = 'Please select an age group.';
          var behalf = !!(document.getElementById('pfg-registering-behalf') && document.getElementById('pfg-registering-behalf').checked);
          if (ag === 'UNDER_18' || behalf) {
            if (!getFieldValue(form, 'guardianName')) errs.guardianName = 'Please enter the guardian or representative’s full name.';
            if (!getFieldValue(form, 'guardianRelationship')) errs.guardianRelationship = 'Please select a relationship.';
          }
          if (getCheckedValues(form, 'selfIdentificationTags[]').length === 0) {
            errs.selfIdentificationTags = 'Please select at least one option.';
          }
        }
      } else if (stepNum === 3) {
        if (categoryCode === 'ATTENDEE') {
          if (getCheckedValues(form, 'attendingDays[]').length === 0) {
            errs.attendingDays = 'Please select at least one festival day you will attend.';
          }
        }
      }
      return errs;
    }

    function goToStep(stepNum, options) {
      if (totalSteps === 0) return;
      var opts = options || {};
      var target = Math.max(1, Math.min(totalSteps, Number(stepNum) || 1));
      currentStep = target;

      wizardSteps.forEach(function (panel) {
        var n = Number(panel.getAttribute('data-wizard-step'));
        panel.hidden = (n !== currentStep);
      });

      if (waveStepper) {
        var nodeItems = waveStepper.querySelectorAll('[data-wave-node-item]');
        nodeItems.forEach(function (li) {
          var n = Number(li.getAttribute('data-wave-node-item'));
          li.classList.toggle('is-active', n === currentStep);
          li.classList.toggle('is-complete', n < currentStep);
          var btn = li.querySelector('[data-wave-step-btn]');
          if (btn) {
            btn.setAttribute('aria-current', n === currentStep ? 'step' : 'false');
          }
        });
      }

      updateStepperProgress();

      if (waveStepCounter) {
        waveStepCounter.textContent = 'Step ' + currentStep + ' of ' + totalSteps + ': ' + getStepTitle(currentStep);
      }
      if (waveStepTitle) {
        waveStepTitle.textContent = getStepTitle(currentStep);
      }

      if (prevBtn) prevBtn.hidden = (currentStep <= 1);
      if (cancelBtn) cancelBtn.hidden = (currentStep > 1);
      if (nextBtn) {
        nextBtn.hidden = (currentStep >= totalSteps);
        if (nextBtnLabel && currentStep < totalSteps) {
          nextBtnLabel.textContent = 'Next: ' + getStepTitle(currentStep + 1);
        }
      }
      if (reviewBtn) reviewBtn.hidden = (currentStep < totalSteps);
      if (submitBtn) submitBtn.hidden = (currentStep < totalSteps);

      if (!opts.keepErrors) {
        clearErrors();
        clearInlineFieldErrors();
      }

      if (opts.scroll !== false) {
        var scrollTarget = form.closest('.pfg-reg-card') || waveStepper || form;
        var reducedMotion = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        scrollTarget.scrollIntoView({ behavior: reducedMotion ? 'auto' : 'smooth', block: 'start' });
      }

      if (opts.focusStep) {
        var activePanel = wizardSteps[currentStep - 1];
        if (activePanel) {
          var firstHeading = activePanel.querySelector('h2');
          if (firstHeading) {
            if (!firstHeading.hasAttribute('tabindex')) firstHeading.setAttribute('tabindex', '-1');
            firstHeading.focus({ preventScroll: true });
          }
        }
      }
    }

    function attemptStepAdvance(targetStep) {
      if (targetStep <= currentStep) {
        goToStep(targetStep, { focusStep: true });
        return;
      }
      for (var s = currentStep; s < targetStep; s += 1) {
        var errs = validateStep(s);
        if (Object.keys(errs).length > 0) {
          if (s !== currentStep) {
            goToStep(s, { keepErrors: true, scroll: false });
          }
          var firstInvalid = renderInlineFieldErrors(errs);
          showErrors('Please check the highlighted fields in ' + getStepTitle(s) + ' before continuing.', errs);
          if (firstInvalid && typeof firstInvalid.focus === 'function') {
            firstInvalid.focus({ preventScroll: false });
          }
          return;
        }
      }
      goToStep(targetStep, { focusStep: true });
    }

    if (nextBtn) {
      nextBtn.addEventListener('click', function () {
        attemptStepAdvance(currentStep + 1);
      });
    }
    if (prevBtn) {
      prevBtn.addEventListener('click', function () {
        goToStep(currentStep - 1, { focusStep: true });
      });
    }
    if (waveStepper) {
      waveStepper.addEventListener('click', function (ev) {
        var btn = ev.target && ev.target.closest ? ev.target.closest('[data-wave-step-btn]') : null;
        if (!btn) return;
        var target = Number(btn.getAttribute('data-wave-step-btn'));
        if (target >= 1 && target <= totalSteps) {
          attemptStepAdvance(target);
        }
      });
    }

    if (totalSteps > 0) {
      goToStep(1, { scroll: false, focusStep: false });
    }

    // Conditional UI wiring
    function syncAttendeeConditionals() {
      var ageGroup = getRadioValue(form, 'ageGroup');
      var behalfCb = document.getElementById('pfg-registering-behalf');
      var needsGuardian = (ageGroup === 'UNDER_18') || !!(behalfCb && behalfCb.checked);
      var guardianPanel = document.getElementById('pfg-guardian-panel');
      var gName = document.getElementById('pfg-guardian-name');
      var gRel = document.getElementById('pfg-guardian-rel');
      if (guardianPanel) guardianPanel.hidden = !needsGuardian;
      if (gName) gName.required = needsGuardian;
      if (gRel) gRel.required = needsGuardian;

      var ecReq = (ageGroup === 'UNDER_18');
      var ecBadge = document.getElementById('pfg-emergency-requirement-badge');
      var ecName = document.getElementById('pfg-ec-name');
      var ecPhone = document.getElementById('pfg-ec-phone');
      if (ecName) ecName.required = ecReq;
      if (ecPhone) ecPhone.required = ecReq;
      if (ecBadge) {
        ecBadge.textContent = ecReq ? 'Required (Under 18)' : 'Optional for adult delegates';
      }
      document.querySelectorAll('[data-ec-star="true"]').forEach(function (el) {
        el.classList.toggle('hidden', !ecReq);
      });
      updateStepperProgress();
    }

    function syncExhibitorConditionals() {
      var descEl = document.getElementById('pfg-exh-description');
      var wordBadge = document.getElementById('pfg-exh-word-count');
      var wordHint = document.getElementById('pfg-exh-word-hint');
      if (descEl && wordBadge) {
        var wc = countWords(descEl.value);
        wordBadge.textContent = wc + ' / ~100 words';
        if (wordHint) {
          if (wc === 0) {
            wordHint.textContent = 'Target around 100 words describing your showcase or products.';
          } else if (wc <= 100) {
            wordHint.textContent = 'Within recommended ~100-word guideline.';
          } else {
            wordHint.textContent = 'Slightly over the ~100-word guideline (' + wc + ' words). Consider keeping it concise.';
          }
        }
      }

      var selectedStall = getRadioValue(form, 'stallCategory');
      var priceBox = document.getElementById('pfg-exh-fee-summary');
      if (priceBox && razorpayConfig && razorpayConfig.pricing) {
        var catFee = selectedStall && razorpayConfig.pricing[selectedStall];
        if (razorpayConfig.enabled && catFee && Number(catFee.amountInr) > 0) {
          var feeLine = 'Stall Fee (' + formatStallLabel(selectedStall) + '): INR ' + Number(catFee.amountInr).toLocaleString('en-IN');
          if (catFee.taxNote) {
            feeLine += ' (' + catFee.taxNote + ')';
          }
          priceBox.textContent = feeLine;
        }
      }
    }

    if (categoryCode === 'ATTENDEE') {
      form.addEventListener('change', syncAttendeeConditionals);
      syncAttendeeConditionals();
    } else if (categoryCode === 'EXHIBITOR') {
      form.addEventListener('change', syncExhibitorConditionals);
      form.addEventListener('input', syncExhibitorConditionals);
      syncExhibitorConditionals();
    }

    function collectPayload() {
      var access = window.PfgSharedAccessibility
        ? window.PfgSharedAccessibility.readPayload(form)
        : {};

      var base = Object.assign({
        categoryCode: categoryCode,
        websiteHp: getFieldValue(form, 'websiteHp'),
        fullName: getFieldValue(form, 'fullName'),
        email: getFieldValue(form, 'email').toLowerCase(),
        phone: getFieldValue(form, 'phone'),
        preferredLanguage: getFieldValue(form, 'preferredLanguage'),
        cityDistrict: getFieldValue(form, 'cityDistrict'),
        state: getFieldValue(form, 'state'),
        country: getFieldValue(form, 'country') || 'India',
        emergencyContactName: getFieldValue(form, 'emergencyContactName'),
        emergencyContactRelationship: getFieldValue(form, 'emergencyContactRelationship'),
        emergencyContactPhone: getFieldValue(form, 'emergencyContactPhone'),
        consentZeroTolerance: !!(form.querySelector('input[name="consentZeroTolerance"]') && form.querySelector('input[name="consentZeroTolerance"]').checked),
        consentDataProcessing: !!(form.querySelector('input[name="consentDataProcessing"]') && form.querySelector('input[name="consentDataProcessing"]').checked),
        consentAccuracy: !!(form.querySelector('input[name="consentAccuracy"]') && form.querySelector('input[name="consentAccuracy"]').checked),
        consentMediaPhotography: !!(form.querySelector('input[name="consentMediaPhotography"]') && form.querySelector('input[name="consentMediaPhotography"]').checked),
        consentFutureUpdates: !!(form.querySelector('input[name="consentFutureUpdates"]') && form.querySelector('input[name="consentFutureUpdates"]').checked)
      }, access);

      if (categoryCode === 'ATTENDEE') {
        base.organizationName = getFieldValue(form, 'organizationName');
        base.designation = getFieldValue(form, 'designation');
        base.attendingDays = getCheckedValues(form, 'attendingDays[]');
        base.attendeeDetails = {
          ageGroup: getRadioValue(form, 'ageGroup'),
          gender: getFieldValue(form, 'gender'),
          registeringOnBehalf: !!(document.getElementById('pfg-registering-behalf') && document.getElementById('pfg-registering-behalf').checked),
          guardianName: getFieldValue(form, 'guardianName'),
          guardianRelationship: getFieldValue(form, 'guardianRelationship'),
          guardianPhone: getFieldValue(form, 'guardianPhone'),
          selfIdentificationTags: getCheckedValues(form, 'selfIdentificationTags[]')
        };
      } else if (categoryCode === 'EXHIBITOR') {
        var desc = getFieldValue(form, 'exhibitionDescription');
        base.organizationName = getFieldValue(form, 'organizationName');
        base.attendingDays = ['DAY_1', 'DAY_2', 'DAY_3'];
        base.exhibitorDetails = {
          stallCategory: getRadioValue(form, 'stallCategory'),
          exhibitionDescription: desc,
          wordCount: countWords(desc)
        };
      }

      return base;
    }

    function showErrors(mainMessage, errorsMap) {
      if (!errorSummary) return;
      var itemsHtml = '';
      if (errorsMap && typeof errorsMap === 'object') {
        Object.keys(errorsMap).forEach(function (fieldKey) {
          itemsHtml += '<li>' + escHtml(errorsMap[fieldKey]) + '</li>';
        });
      }
      errorSummary.innerHTML =
        '<p class="font-bold">' + escHtml(mainMessage || 'Please review the highlighted fields below.') + '</p>' +
        (itemsHtml ? '<ul class="mt-2 list-disc pl-5 space-y-1">' + itemsHtml + '</ul>' : '');
      errorSummary.hidden = false;
      errorSummary.focus();
      errorSummary.scrollIntoView({ behavior: 'smooth', block: 'center' });
    }

    function clearErrors() {
      if (errorSummary) {
        errorSummary.hidden = true;
        errorSummary.innerHTML = '';
      }
    }

    function renderReviewPanel() {
      if (!reviewPanel) return;
      clearErrors();
      if (categoryCode === 'EXHIBITOR') {
        var exErrs = validateStep(1);
        if (Object.keys(exErrs).length > 0) {
          var firstInv = renderInlineFieldErrors(exErrs);
          showErrors('Please complete the highlighted fields before reviewing.', exErrs);
          if (firstInv && typeof firstInv.focus === 'function') firstInv.focus();
          return;
        }
      }

      var p = collectPayload();
      var loc = [p.cityDistrict, p.state, p.country].filter(Boolean).join(', ');
      var pwdLabel = p.isPersonWithDisability === 'YES'
        ? 'Yes' + (Array.isArray(p.disabilityCategoryCodes) && p.disabilityCategoryCodes.length > 0
          ? ' (' + p.disabilityCategoryCodes.length + ' category option(s) selected, stored confidentially)'
          : ' (stored confidentially)')
        : (p.isPersonWithDisability === 'NO' ? 'No' : 'Not selected');

      var rows = [
        ['Category', categoryName],
        ['Full Name', p.fullName || 'Not provided'],
        ['Email Address', p.email || 'Not provided'],
        ['Mobile / WhatsApp', p.phone || 'Not provided'],
        ['Person with Disability', pwdLabel]
      ];

      if (categoryCode === 'ATTENDEE' && p.attendeeDetails) {
        rows.push(['Location', loc || 'India']);
        rows.push(['Age Group', p.attendeeDetails.ageGroup || 'Not selected']);
        rows.push(['Attending Days', formatDayLabels(p.attendingDays).join(', ') || 'None selected']);
        rows.push(['Personal Assistant / Escort', p.escortAccompanying ? ('Yes' + (p.escortName ? ' — ' + p.escortName : '')) : 'No']);
      } else if (categoryCode === 'EXHIBITOR' && p.exhibitorDetails) {
        rows.push(['Organisation', p.organizationName || 'Not provided']);
        rows.push(['Type of Stall', formatStallLabel(p.exhibitorDetails.stallCategory)]);
        rows.push(['Exhibition Description', (p.exhibitorDetails.wordCount || 0) + ' words entered']);
      }

      rows.push(['Required Declarations', (p.consentZeroTolerance && p.consentDataProcessing && p.consentAccuracy) ? 'All 3 mandatory declarations accepted' : 'Incomplete — please check required declarations']);

      var dlHtml = rows.map(function (pair) {
        return '<div class="rounded-xl border border-[#DCE5F7] bg-[#FAF9FF] px-4 py-3">' +
          '<dt class="text-xs font-semibold uppercase tracking-wide text-[#334068]">' + escHtml(pair[0]) + '</dt>' +
          '<dd class="mt-1 text-sm font-bold text-[#202D59] break-words">' + escHtml(pair[1]) + '</dd>' +
          '</div>';
      }).join('');

      reviewPanel.innerHTML =
        '<p class="text-xs font-bold uppercase tracking-[0.12em] text-[#5B2A86]">Final Check</p>' +
        '<h2 id="pfg-review-heading" class="mt-1 text-2xl font-bold text-[#202D59]">Review Your ' + escHtml(categoryName) + ' Details</h2>' +
        '<p class="mt-1 text-sm text-[#334068]">Please verify your contact details carefully before submitting. Your official Registration ID and updates will be sent to your email address.</p>' +
        '<dl class="mt-5 grid gap-3 sm:grid-cols-2">' + dlHtml + '</dl>' +
        '<div class="mt-6 flex flex-wrap items-center justify-between gap-3">' +
        '<button type="button" id="pfg-btn-edit-details" class="touch-target inline-flex items-center justify-center rounded-lg border-2 border-[#202D59] bg-white px-5 py-3 text-sm font-bold text-[#202D59] hover:bg-[#DDDDF9]">Edit Details</button>' +
        '<button type="button" id="pfg-btn-confirm-submit" class="touch-target inline-flex items-center justify-center rounded-lg bg-[#6D28D9] px-7 py-3 text-base font-bold text-white hover:bg-[#5B21B6] disabled:opacity-50">Confirm &amp; Submit</button>' +
        '</div>';

      form.hidden = true;
      if (waveStepper) waveStepper.hidden = true;
      reviewPanel.hidden = false;
      reviewPanel.focus();
      reviewPanel.scrollIntoView({ behavior: 'smooth', block: 'start' });

      var editBtn = document.getElementById('pfg-btn-edit-details');
      var confirmBtn = document.getElementById('pfg-btn-confirm-submit');
      if (editBtn) {
        editBtn.addEventListener('click', function () {
          reviewPanel.hidden = true;
          form.hidden = false;
          if (waveStepper) waveStepper.hidden = false;
          form.scrollIntoView({ behavior: 'smooth', block: 'start' });
        });
      }
      if (confirmBtn) {
        confirmBtn.addEventListener('click', function () {
          submitRegistration(confirmBtn);
        });
      }
    }

    if (reviewBtn) {
      reviewBtn.addEventListener('click', renderReviewPanel);
    }

    function launchRazorpayCheckout(reg, paymentOrder, payload) {
      if (typeof window.Razorpay !== 'function' || !paymentOrder || !paymentOrder.providerOrderId) {
        renderConfirmation(reg, payload, null, null, 'Your exhibitor application has been recorded. Online payment checkout is not yet active; the Festival Secretariat will share payment instructions once fee rules are finalised.');
        return;
      }

      var rzp = new window.Razorpay({
        key: paymentOrder.keyId,
        amount: paymentOrder.amountPaise,
        currency: paymentOrder.currency || 'INR',
        name: 'Purple Festival Gujarat 2027',
        description: 'Exhibitor Stall Registration (' + formatStallLabel(payload.exhibitorDetails && payload.exhibitorDetails.stallCategory) + ')',
        order_id: paymentOrder.providerOrderId,
        prefill: {
          name: payload.fullName || '',
          email: payload.email || '',
          contact: payload.phone || ''
        },
        theme: { color: '#5B2A86' },
        handler: function (response) {
          fetch('/api/payments/razorpay-verify', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
              'Content-Type': 'application/json',
              'X-CSRF-Token': csrfToken
            },
            body: JSON.stringify({
              registrationId: reg.id,
              razorpay_order_id: response.razorpay_order_id,
              razorpay_payment_id: response.razorpay_payment_id,
              razorpay_signature: response.razorpay_signature
            })
          })
            .then(function (r) { return r.json().catch(function () { return {}; }).then(function (j) { return { ok: r.ok, json: j }; }); })
            .then(function (res) {
              if (res.ok && res.json && res.json.verified) {
                renderConfirmation(res.json.registration || reg, payload, res.json.qrPass || null, res.json.receipt || null, null);
              } else {
                renderConfirmation(reg, payload, null, null, (res.json && res.json.error) || 'Payment verification is pending. Please retry or contact purplefestivalgujarat@gmail.com with your Registration ID.');
              }
            })
            .catch(function () {
              renderConfirmation(reg, payload, null, null, 'We could not confirm payment verification due to a network interruption. Do not pay twice — please check your email or contact purplefestivalgujarat@gmail.com.');
            });
        },
        modal: {
          ondismiss: function () {
            renderConfirmation(reg, payload, null, null, 'Payment checkout was cancelled before completion. Your Exhibitor Registration ID is saved with payment status PENDING — you may retry payment or contact the Festival Secretariat.');
          }
        }
      });
      rzp.on('payment.failed', function () {
        renderConfirmation(reg, payload, null, null, 'Payment could not be completed. Your Exhibitor Registration ID is saved with payment status PENDING — please try again or contact purplefestivalgujarat@gmail.com.');
      });
      rzp.open();
    }

    function renderConfirmation(reg, payload, qrPass, receipt, paymentNotice) {
      form.hidden = true;
      if (waveStepper) waveStepper.hidden = true;
      if (reviewPanel) reviewPanel.hidden = true;
      clearErrors();

      var regCode = reg && reg.registrationCode ? reg.registrationCode : '';
      var status = reg && reg.status ? String(reg.status).toUpperCase() : 'CONFIRMED';
      var paymentStatus = reg && reg.paymentStatus ? String(reg.paymentStatus).toUpperCase() : 'NOT_REQUIRED';
      var isConfirmed = status === 'CONFIRMED' || status === 'APPROVED';
      var catDisplay = (reg && reg.categoryName) ? reg.categoryName : categoryName;
      var daysList = formatDayLabels(reg && reg.attendingDays).join(', ');
      var applicantEmail = payload && payload.email ? payload.email : '';
      var qrToken = qrPass && qrPass.token ? String(qrPass.token) : '';

      var statusBadgeText = categoryCode === 'EXHIBITOR'
        ? (paymentStatus === 'CAPTURED' ? 'Payment Verified & Confirmed' : (paymentStatus === 'PENDING' ? 'Application Recorded — Payment Pending' : 'Exhibitor Application Received'))
        : (isConfirmed ? 'Registration Confirmed' : 'Submitted');

      var heading = categoryCode === 'EXHIBITOR'
        ? (paymentStatus === 'CAPTURED' ? 'Your Exhibitor Stall Registration & Payment Are Confirmed!' : 'Your Exhibitor Registration Has Been Recorded')
        : 'Your Delegate Registration Is Confirmed!';

      var desc = categoryCode === 'EXHIBITOR'
        ? (paymentNotice || 'Thank you for registering as an Exhibitor for Purple Festival Gujarat 2027 (28–30 January 2027, Vadodara). Please save your official Registration ID below.')
        : 'Thank you for registering for Purple Festival Gujarat 2027 (28–30 January 2027, Vadodara). Please save your official Registration ID and event-day QR pass below for check-in at the Registration Desk.';

      var emailNotice = applicantEmail
        ? 'An acknowledgement email' + (qrToken ? ' along with your event-day QR pass and festival schedule summary' : '') + ' has been queued for ' + applicantEmail + '.'
        : 'An acknowledgement email has been queued for your provided email address.';

      var receiptHtml = '';
      if (receipt && receipt.receiptNumber) {
        receiptHtml =
          '<div class="mt-4 rounded-xl border-2 border-emerald-600/30 bg-emerald-50 p-4 text-sm text-emerald-950">' +
          '<p class="font-bold">Payment Receipt Confirmed</p>' +
          '<p class="mt-1 text-xs">Receipt Number: <strong class="font-mono">' + escHtml(receipt.receiptNumber) + '</strong> &middot; Amount Paid: <strong>INR ' + escHtml(receipt.amountInr) + '</strong></p>' +
          '</div>';
      }

      var qrHtml = '';
      if (qrToken) {
        qrHtml =
          '<div class="mt-5 flex flex-col items-center rounded-xl border-2 border-[#5B2A86]/25 bg-white p-5 text-center">' +
          '<p class="text-xs font-bold uppercase tracking-wide text-[#5B2A86]">Event-Day Check-In QR Pass</p>' +
          '<div id="pfg-confirm-qr-box" class="mt-3 flex items-center justify-center rounded-lg border border-[#DCE5F7] bg-white p-3" aria-label="Event-day check-in QR code for ' + escHtml(regCode) + '"></div>' +
          '<p class="mt-2 text-xs text-[#334068]">Present this QR code, your Registration ID (<strong>' + escHtml(regCode) + '</strong>), or your registered mobile number at the Vadodara Registration Desk.</p>' +
          '<button type="button" id="pfg-print-pass-btn" class="mt-3 touch-target inline-flex items-center justify-center rounded-lg border-2 border-[#5B2A86] bg-white px-4 py-2 text-xs font-bold text-[#5B2A86] hover:bg-[#F2E9FE]">Print / Save Pass</button>' +
          '</div>';
      }

      if (confirmationPanel) {
        confirmationPanel.innerHTML =
          '<span class="inline-flex items-center rounded-full px-3 py-1 text-xs font-bold ' +
          (isConfirmed ? 'bg-emerald-100 text-emerald-900' : 'bg-[#F2E9FE] text-[#5B2A86]') + '">' +
          escHtml(statusBadgeText) +
          '</span>' +
          '<h2 class="mt-3 text-2xl font-bold text-[#202D59]">' + escHtml(heading) + '</h2>' +
          '<p class="mt-2 text-sm leading-relaxed text-[#334068]">' + escHtml(desc) + '</p>' +
          (regCode
            ? '<div class="mt-5 rounded-xl border-2 border-[#202D59]/15 bg-[#F6F5FE] p-4">' +
            '<p class="text-xs font-bold uppercase tracking-wide text-[#5B2A86]">Official Registration ID</p>' +
            '<p data-registration-code="true" class="mt-1 font-mono text-2xl font-bold tracking-wider text-[#202D59]">' + escHtml(regCode) + '</p>' +
            '<p class="mt-2 text-xs text-[#334068]">Category: <strong>' + escHtml(catDisplay) + '</strong> &middot; Status: <strong>' + escHtml(status) + '</strong></p>' +
            (daysList ? '<p class="mt-1 text-xs text-[#334068]">Attending Days: <strong>' + escHtml(daysList) + '</strong></p>' : '') +
            '</div>'
            : '') +
          receiptHtml +
          qrHtml +
          '<div class="mt-4 rounded-xl border border-[#DCE5F7] bg-[#FAF9FF] p-4 text-sm text-[#202D59]">' +
          '<p class="font-semibold">Email Communication</p>' +
          '<p class="mt-1 text-xs leading-relaxed text-[#334068]">' + escHtml(emailNotice) + '</p>' +
          '</div>' +
          '<div class="mt-4 rounded-xl border border-[#DCE5F7] bg-white p-4 text-xs leading-relaxed text-[#334068]">' +
          '<p class="font-bold text-[#202D59]">Festival Secretariat Contact</p>' +
          '<p class="mt-1">Need assistance? Email <a href="mailto:purplefestivalgujarat@gmail.com" class="font-semibold text-[#5B2A86] underline">purplefestivalgujarat@gmail.com</a> (quote your Registration ID) or call Radha Tandon (+91 99743 83920) / Satish Kapoor (+91 92117 60202).</p>' +
          '</div>' +
          '<div class="mt-6 flex flex-wrap gap-3">' +
          '<a href="/" class="touch-target inline-flex items-center justify-center rounded-lg bg-[#202D59] px-6 py-3 text-sm font-bold text-white hover:bg-[#5B2A86]">Return to Homepage</a>' +
          '<a href="/apply" class="touch-target inline-flex items-center justify-center rounded-lg border-2 border-[#202D59] bg-white px-5 py-3 text-sm font-bold text-[#202D59] hover:bg-[#DDDDF9]">Register Another Person or Stall</a>' +
          '</div>';

        if (qrToken && window.PFGQrCode && typeof window.PFGQrCode.renderToElement === 'function') {
          var qrBox = document.getElementById('pfg-confirm-qr-box');
          if (qrBox) {
            window.PFGQrCode.renderToElement(qrBox, qrToken, {
              width: 210,
              ariaLabel: 'QR pass for Registration ID ' + regCode
            });
          }
        }
        var printBtn = document.getElementById('pfg-print-pass-btn');
        if (printBtn) {
          printBtn.addEventListener('click', function () {
            window.print();
          });
        }

        confirmationPanel.hidden = false;
        confirmationPanel.focus();
        confirmationPanel.scrollIntoView({ behavior: 'smooth', block: 'start' });
      }
    }

    function submitRegistration(activeBtn) {
      if (submitting) return;
      if (categoryCode === 'EXHIBITOR') {
        var exErrs = validateStep(1);
        if (Object.keys(exErrs).length > 0) {
          var firstInv = renderInlineFieldErrors(exErrs);
          showErrors('Please complete the highlighted fields before submitting.', exErrs);
          if (firstInv && typeof firstInv.focus === 'function') firstInv.focus();
          return;
        }
      }
      submitting = true;
      clearErrors();

      var payload = collectPayload();
      var btn = activeBtn || submitBtn;
      var origLabel = btn ? btn.textContent : '';
      if (btn) {
        btn.disabled = true;
        btn.textContent = 'Submitting...';
      }

      fetch('/api/registrations', {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
          'Content-Type': 'application/json',
          'X-CSRF-Token': csrfToken,
          'Idempotency-Key': idempotencyKey
        },
        body: JSON.stringify(payload)
      })
        .then(function (res) {
          return res.json().catch(function () { return {}; }).then(function (json) {
            return { ok: res.ok, status: res.status, json: json };
          });
        })
        .then(function (result) {
          if (result.ok && result.json && result.json.registration) {
            if (result.json.paymentRequired && result.json.paymentOrder) {
              launchRazorpayCheckout(result.json.registration, result.json.paymentOrder, payload);
              return;
            }
            renderConfirmation(result.json.registration, payload, result.json.qrPass || null, result.json.receipt || null, result.json.paymentNotice || null);
            return;
          }
          submitting = false;
          if (btn) {
            btn.disabled = false;
            btn.textContent = origLabel;
          }
          if (reviewPanel && !reviewPanel.hidden) {
            reviewPanel.hidden = true;
            form.hidden = false;
            if (waveStepper) waveStepper.hidden = false;
          }
          var errMsg = (result.json && result.json.error) || 'Please review the highlighted fields and try again.';
          var errMap = (result.json && result.json.errors) || null;
          if (errMap) renderInlineFieldErrors(errMap);
          showErrors(errMsg, errMap);
        })
        .catch(function () {
          submitting = false;
          if (btn) {
            btn.disabled = false;
            btn.textContent = origLabel;
          }
          if (reviewPanel && !reviewPanel.hidden) {
            reviewPanel.hidden = true;
            form.hidden = false;
            if (waveStepper) waveStepper.hidden = false;
          }
          showErrors('A network error occurred while submitting. Please try again.');
        });
    }

    form.addEventListener('submit', function (e) {
      e.preventDefault();
      if (totalSteps > 0 && currentStep < totalSteps) {
        attemptStepAdvance(currentStep + 1);
        return;
      }
      submitRegistration(submitBtn);
    });
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();
