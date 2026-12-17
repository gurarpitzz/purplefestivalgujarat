/**
 * Purple Festival Gujarat 2027 — Conditional Disability Identification & Escort Module JS
 * Zero-framework Vanilla JS, WCAG 2.2 AA focus-preserving search & strict stale-value clearing.
 */
(function () {
  'use strict';

  function initSharedAccessibility(root) {
    var scope = root || document;
    var pwdRadios = scope.querySelectorAll('input[name="isPersonWithDisability"]');
    var disclosurePanel = scope.querySelector('#pfg-disability-disclosure-panel');
    var searchInput = scope.querySelector('#pfg-a11y-disability-search');
    var searchStatus = scope.querySelector('#pfg-a11y-search-status');
    var groupsContainer = scope.querySelector('#pfg-a11y-disability-groups');
    var disSelfTextarea = scope.querySelector('#pfg-disability-self-desc');
    var escortCheckbox = scope.querySelector('#pfg-escort-accompanying');
    var escortWrap = scope.querySelector('#pfg-escort-name-wrap');
    var escortInput = scope.querySelector('#pfg-escort-name');

    function clearStaleDisabilityValues() {
      if (groupsContainer) {
        groupsContainer.querySelectorAll('input[name="disabilityCategoryCodes[]"]').forEach(function (cb) {
          cb.checked = false;
        });
      }
      if (disSelfTextarea) {
        disSelfTextarea.value = '';
        disSelfTextarea.dispatchEvent(new Event('input', { bubbles: true }));
      }
      if (searchInput && searchInput.value !== '') {
        searchInput.value = '';
        searchInput.dispatchEvent(new Event('input', { bubbles: true }));
      }
    }

    function syncDisabilityDisclosure() {
      var selected = scope.querySelector('input[name="isPersonWithDisability"]:checked');
      var isYes = !!(selected && selected.value === 'YES');
      if (disclosurePanel) {
        disclosurePanel.hidden = !isYes;
      }
      if (!isYes) {
        clearStaleDisabilityValues();
      }
      pwdRadios.forEach(function (r) {
        if (r.value === 'YES') {
          r.setAttribute('aria-expanded', isYes ? 'true' : 'false');
        }
      });
    }

    if (pwdRadios.length > 0) {
      pwdRadios.forEach(function (radio) {
        radio.addEventListener('change', syncDisabilityDisclosure);
      });
      syncDisabilityDisclosure();
    }

    // Focus-preserving live search across all 21 RPwD disabilities + 22nd Other
    if (searchInput && groupsContainer) {
      var allItems = Array.prototype.slice.call(groupsContainer.querySelectorAll('[data-disability-item="true"]'));
      var allGroups = Array.prototype.slice.call(groupsContainer.querySelectorAll('[data-disability-group]'));
      var totalCount = allItems.length;

      function applyFilter() {
        var q = (searchInput.value || '').trim().toLowerCase();
        var visibleCount = 0;

        allItems.forEach(function (item) {
          var haystack = (item.getAttribute('data-search-text') || '').toLowerCase();
          var matches = q === '' || haystack.indexOf(q) !== -1;
          item.hidden = !matches;
          if (matches) visibleCount++;
        });

        allGroups.forEach(function (grp) {
          var grpItems = grp.querySelectorAll('[data-disability-item="true"]');
          var hasAny = false;
          for (var i = 0; i < grpItems.length; i++) {
            if (!grpItems[i].hidden) {
              hasAny = true;
              break;
            }
          }
          grp.hidden = !hasAny;
        });

        if (searchStatus) {
          if (q === '') {
            searchStatus.textContent = 'Showing all ' + totalCount + ' options (21 RPwD categories + Other)';
          } else {
            searchStatus.textContent = 'Showing ' + visibleCount + ' of ' + totalCount + ' matching options';
          }
        }
      }

      searchInput.addEventListener('input', applyFilter);
    }

    // Personal Assistant / Escort conditional name input
    function syncEscort() {
      if (!escortCheckbox || !escortWrap) return;
      var checked = !!escortCheckbox.checked;
      escortWrap.hidden = !checked;
      if (!checked && escortInput) {
        escortInput.value = '';
      }
    }
    if (escortCheckbox) {
      escortCheckbox.addEventListener('change', syncEscort);
      syncEscort();
    }

    // Live character counters
    var counterSpans = scope.querySelectorAll('[data-char-count-for]');
    counterSpans.forEach(function (span) {
      var targetId = span.getAttribute('data-char-count-for');
      var el = targetId ? scope.querySelector('#' + targetId) : null;
      if (!el) return;
      var updateCount = function () {
        span.textContent = String((el.value || '').length);
      };
      el.addEventListener('input', updateCount);
      updateCount();
    });
  }

  function readPayload(formEl) {
    var root = formEl || document;
    var pwdChecked = root.querySelector('input[name="isPersonWithDisability"]:checked');
    var isPwd = pwdChecked ? pwdChecked.value : '';

    var disCodes = [];
    if (isPwd === 'YES') {
      root.querySelectorAll('input[name="disabilityCategoryCodes[]"]:checked').forEach(function (cb) {
        disCodes.push(cb.value);
      });
    }

    var disSelfEl = root.querySelector('textarea[name="disabilitySelfDescription"]');
    var disSelf = isPwd === 'YES' && disSelfEl ? (disSelfEl.value || '').trim() : '';

    var escortCb = root.querySelector('input[name="escortAccompanying"]');
    var escortAcc = !!(escortCb && escortCb.checked);
    var escortNameEl = root.querySelector('input[name="escortName"]');
    var escortName = escortAcc && escortNameEl ? (escortNameEl.value || '').trim() : '';

    return {
      isPersonWithDisability: isPwd,
      disabilityCategoryCodes: disCodes,
      disabilitySelfDescription: disSelf,
      accommodationTypes: [],
      accommodationFreeText: '',
      escortAccompanying: escortAcc,
      escortName: escortName
    };
  }

  function applyPayload(formEl, data) {
    if (!formEl || !data || typeof data !== 'object') return;
    if (data.isPersonWithDisability === 'YES' || data.isPersonWithDisability === 'NO') {
      var r = formEl.querySelector('input[name="isPersonWithDisability"][value="' + CSS.escape(String(data.isPersonWithDisability)) + '"]');
      if (r) {
        r.checked = true;
        r.dispatchEvent(new Event('change', { bubbles: true }));
      }
    }
    if (data.isPersonWithDisability === 'YES' && Array.isArray(data.disabilityCategoryCodes)) {
      data.disabilityCategoryCodes.forEach(function (code) {
        var cb = formEl.querySelector('input[name="disabilityCategoryCodes[]"][value="' + CSS.escape(String(code)) + '"]');
        if (cb) cb.checked = true;
      });
    }
    var disSelfEl = formEl.querySelector('textarea[name="disabilitySelfDescription"]');
    if (data.isPersonWithDisability === 'YES' && disSelfEl && typeof data.disabilitySelfDescription === 'string') {
      disSelfEl.value = data.disabilitySelfDescription;
      disSelfEl.dispatchEvent(new Event('input', { bubbles: true }));
    }
    var escortCb = formEl.querySelector('input[name="escortAccompanying"]');
    if (escortCb && typeof data.escortAccompanying === 'boolean') {
      escortCb.checked = data.escortAccompanying;
      escortCb.dispatchEvent(new Event('change', { bubbles: true }));
    }
    var escortNameEl = formEl.querySelector('input[name="escortName"]');
    if (escortNameEl && typeof data.escortName === 'string') {
      escortNameEl.value = data.escortName;
    }
  }

  window.PfgSharedAccessibility = {
    init: initSharedAccessibility,
    readPayload: readPayload,
    applyPayload: applyPayload
  };

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', function () { initSharedAccessibility(); });
  } else {
    initSharedAccessibility();
  }
})();
