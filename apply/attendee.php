<?php
declare(strict_types=1);

/**
 * /apply/delegate (and legacy alias /apply/attendee) -> apply/attendee.php
 * Purple Festival Gujarat 2027 — Streamlined Delegate Registration Form
 *
 * Structure aligned with organizer meeting decisions:
 *   Step 1: Contact details (Name, Email, Phone/WhatsApp, Language, City, State, Country)
 *   Step 2: About you — FIRST question: Disability Yes/No (+ 21 RPwD + 22nd Other + self-description),
 *           then Age group, Gender, Guardian/Behalf, "I am attending as" roles (incl. Media), Org/Designation
 *   Step 3: Festival days (28, 29, 30 January 2027 ONLY — sessions, para-sports athlete, travel/food removed)
 *   Step 4: Escort, emergency contact & 5 separate declarations (3 required, 2 optional) + Review & Submit
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/registration-validators.php';
require_once __DIR__ . '/../includes/form-components/applicant-details.php';
require_once __DIR__ . '/../includes/form-components/shared-accessibility.php';
require_once __DIR__ . '/../includes/form-components/consent-declarations.php';
require_once __DIR__ . '/../includes/form-components/wave-stepper.php';

$esc = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');

$pdo = null;
$registrationOpen = false;
$csrfToken = '';

try {
    $pdo = getDb();
    $registrationOpen = pfgIsPublicRegistrationOpen($pdo);
    $csrfToken = getCsrfToken();
} catch (Throwable $e) {
    error_log('[/apply/delegate] load warning: ' . $e->getMessage());
    $registrationOpen = defined('REGISTRATION_PUBLIC_OPEN') ? (bool)REGISTRATION_PUBLIC_OPEN : false;
    try {
        $csrfToken = getCsrfToken();
    } catch (Throwable $e2) {
        $csrfToken = '';
    }
}

$bootData = [
    'categoryCode'     => 'ATTENDEE',
    'categoryName'     => 'Delegate',
    'csrfToken'        => $csrfToken,
    'registrationOpen' => $registrationOpen,
];

$pageTitle = 'Delegate Registration | Purple Festival Gujarat 2027';
$pageDescription = 'Register as a Delegate for Purple Festival Gujarat 2027 (28–30 January 2027, Vadodara). Free online registration with official Registration ID and event-day QR pass.';
$extraHeadHtml = (isset($extraHeadHtml) ? $extraHeadHtml . "\n" : '')
    . '  <link rel="stylesheet" href="/assets/css/form-wave-stepper.css?v=3" />';

require_once __DIR__ . '/../includes/header.php';
?>
<main id="main-content" tabindex="-1" class="pfg-reg-shell focus:outline-none">
  <?= pfgRenderRegEdgeRibbons() ?>

  <div class="pfg-reg-wrap">
    <div class="pfg-reg-topbar">
      <nav aria-label="Breadcrumb">
        <a href="/apply" class="pfg-reg-back-hub">&larr; Back to registration options</a>
      </nav>
      <p class="pfg-reg-meta-pill">28–30 January 2027 &middot; Free registration</p>
    </div>

    <div class="pfg-reg-card">
      <?= pfgRenderRegCardHeader('Delegate Registration') ?>

      <div class="pfg-reg-card__body">
      <?php if (!$registrationOpen): ?>
        <?= pfgRenderRegistrationClosedCard('Delegate Registration') ?>
      <?php else: ?>
        <?php
        $wizardSteps = [
            ['number' => 1, 'title' => 'Contact details'],
            ['number' => 2, 'title' => 'About you'],
            ['number' => 3, 'title' => 'Festival days'],
            ['number' => 4, 'title' => 'Escort & confirm'],
        ];
        echo pfgRenderWaveStepper($wizardSteps);
        ?>

        <div class="space-y-6">
          <div
            id="pfg-form-error-summary"
            role="alert"
            aria-live="assertive"
            tabindex="-1"
            class="mb-6 rounded-xl border-2 border-red-600 bg-red-50 p-4 text-sm text-red-900"
            hidden
          ></div>

          <form id="pfg-category-form" novalidate data-wizard-form="true">
            <!-- STEP 1: Contact details -->
            <div data-wizard-step="1" data-step-title="Contact details" class="pfg-wizard-step space-y-6">
              <?= pfgRenderApplicantDetails(true, 'Delegate') ?>
            </div>

            <!-- STEP 2: About you (Disability Yes/No FIRST per meeting decision) -->
            <div data-wizard-step="2" data-step-title="About you" class="pfg-wizard-step space-y-6" hidden>
              <div>
                <h2 class="pfg-step-heading">About you</h2>
                <p class="pfg-step-lead">Tell us a little about yourself and how you are joining the festival.</p>
              </div>

              <!-- FIRST QUESTION in About You: Disability Identification (Yes / No ONLY) -->
              <?= pfgRenderDisabilityIdentificationSection($pdo, [], ['showList' => true]) ?>

              <fieldset class="min-w-0 max-w-full border-0 p-0" data-field-wrap="ageGroup">
                <legend class="text-sm font-bold text-[#202D59]">
                  Age group <span class="text-red-700" aria-hidden="true">*</span>
                </legend>
                <div class="mt-2.5 grid gap-2.5 sm:grid-cols-2 lg:grid-cols-4" role="radiogroup" aria-label="Age group">
                  <?php foreach (PFG_ATTENDEE_AGE_GROUPS as $agCode => $agLabel):
                      $agId = 'pfg-ag-' . strtolower($agCode);
                  ?>
                    <label for="<?= $esc($agId) ?>" class="pfg-choice-box">
                      <input id="<?= $esc($agId) ?>" type="radio" name="ageGroup" value="<?= $esc($agCode) ?>" required class="h-4 w-4 accent-[#5B2A86]" />
                      <span><?= $esc($agLabel) ?></span>
                    </label>
                  <?php endforeach; ?>
                </div>
              </fieldset>

              <div class="max-w-sm">
                <label for="pfg-att-gender" class="block text-sm font-bold text-[#202D59]">
                  Gender <span class="font-normal text-[#334068]">(optional)</span>
                </label>
                <select id="pfg-att-gender" name="gender" class="pfg-input mt-1.5">
                  <option value="">Select (optional)</option>
                  <?php foreach (PFG_GENDER_OPTIONS as $gOpt): ?>
                    <option value="<?= $esc($gOpt) ?>"><?= $esc($gOpt) ?></option>
                  <?php endforeach; ?>
                </select>
              </div>

              <label for="pfg-registering-behalf" class="pfg-choice-box">
                <input id="pfg-registering-behalf" type="checkbox" name="registeringOnBehalf" value="1" class="mt-0.5 h-5 w-5 shrink-0 accent-[#5B2A86]" />
                <span>I am registering on behalf of a child (under 18) or another participant</span>
              </label>

              <div id="pfg-guardian-panel" class="space-y-4 rounded-xl border border-[#DCE5F7] bg-[#FAF9FF] p-4" hidden>
                <div>
                  <h3 class="text-sm font-bold text-[#202D59]">Parent, Legal Guardian, or Representative</h3>
                  <p class="mt-0.5 text-xs text-[#334068]">Required when the participant is under 18 or registered by someone else.</p>
                </div>
                <div class="grid gap-4 sm:grid-cols-3">
                  <div data-field-wrap="guardianName">
                    <label for="pfg-guardian-name" class="block text-sm font-bold text-[#202D59]">Full name <span class="text-red-700" aria-hidden="true">*</span></label>
                    <input id="pfg-guardian-name" type="text" name="guardianName" maxlength="150" class="pfg-input mt-1.5" />
                  </div>
                  <div data-field-wrap="guardianRelationship">
                    <label for="pfg-guardian-rel" class="block text-sm font-bold text-[#202D59]">Relationship <span class="text-red-700" aria-hidden="true">*</span></label>
                    <select id="pfg-guardian-rel" name="guardianRelationship" class="pfg-input mt-1.5">
                      <option value="">Select relationship</option>
                      <?php foreach (PFG_GUARDIAN_RELATIONSHIPS as $gr): ?>
                        <option value="<?= $esc($gr) ?>"><?= $esc($gr) ?></option>
                      <?php endforeach; ?>
                    </select>
                  </div>
                  <div data-field-wrap="guardianPhone">
                    <label for="pfg-guardian-phone" class="block text-sm font-bold text-[#202D59]">Phone number</label>
                    <input id="pfg-guardian-phone" type="tel" name="guardianPhone" maxlength="20" placeholder="+91 98765 43210" class="pfg-input mt-1.5" />
                  </div>
                </div>
              </div>

              <fieldset class="min-w-0 max-w-full border-0 p-0" data-field-wrap="selfIdentificationTags">
                <legend class="text-sm font-bold text-[#202D59]">
                  I am attending as <span class="text-red-700" aria-hidden="true">*</span>
                </legend>
                <p class="mt-0.5 text-xs text-[#334068]">Select all that apply.</p>
                <div class="mt-2.5 grid gap-2.5 sm:grid-cols-2">
                  <?php foreach (PFG_ATTENDEE_SELF_ID_TAGS as $idx => $tag):
                      $tId = 'pfg-self-tag-' . $idx;
                  ?>
                    <label for="<?= $esc($tId) ?>" class="pfg-choice-box">
                      <input id="<?= $esc($tId) ?>" type="checkbox" name="selfIdentificationTags[]" value="<?= $esc($tag) ?>" class="mt-0.5 h-4 w-4 shrink-0 accent-[#5B2A86]" />
                      <span class="leading-snug"><?= $esc($tag) ?></span>
                    </label>
                  <?php endforeach; ?>
                </div>
              </fieldset>

              <div class="grid gap-4 sm:grid-cols-2">
                <div>
                  <label for="pfg-att-org" class="block text-sm font-bold text-[#202D59]">
                    Organisation / School / College / NGO <span class="font-normal text-[#334068]">(optional)</span>
                  </label>
                  <input id="pfg-att-org" type="text" name="organizationName" maxlength="200" placeholder="If applicable" class="pfg-input mt-1.5" />
                </div>
                <div>
                  <label for="pfg-att-desig" class="block text-sm font-bold text-[#202D59]">
                    Designation / Class / Course <span class="font-normal text-[#334068]">(optional)</span>
                  </label>
                  <input id="pfg-att-desig" type="text" name="designation" maxlength="150" placeholder="If applicable" class="pfg-input mt-1.5" />
                </div>
              </div>
            </div>

            <!-- STEP 3: Festival days (28–30 January 2027 ONLY) -->
            <div data-wizard-step="3" data-step-title="Festival days" class="pfg-wizard-step space-y-6" hidden>
              <div>
                <h2 class="pfg-step-heading">Festival days</h2>
                <p class="pfg-step-lead">Select the festival days you plan to attend in Vadodara (28–30 January 2027).</p>
              </div>

              <fieldset class="min-w-0 max-w-full border-0 p-0" data-field-wrap="attendingDays">
                <legend class="text-sm font-bold text-[#202D59]">
                  Festival days I will attend <span class="text-red-700" aria-hidden="true">*</span>
                </legend>
                <div class="mt-2.5 grid gap-2.5 sm:grid-cols-3">
                  <?php
                  $dayOpts = [
                      'DAY_1' => 'Day 1 — Thu, 28 Jan 2027',
                      'DAY_2' => 'Day 2 — Fri, 29 Jan 2027',
                      'DAY_3' => 'Day 3 — Sat, 30 Jan 2027',
                  ];
                  foreach ($dayOpts as $dCode => $dLabel):
                      $dId = 'pfg-day-' . strtolower($dCode);
                  ?>
                    <label for="<?= $esc($dId) ?>" class="pfg-choice-box">
                      <input id="<?= $esc($dId) ?>" type="checkbox" name="attendingDays[]" value="<?= $esc($dCode) ?>" class="h-4 w-4 accent-[#5B2A86]" />
                      <span><?= $esc($dLabel) ?></span>
                    </label>
                  <?php endforeach; ?>
                </div>
              </fieldset>
            </div>

            <!-- STEP 4: Escort, Emergency Contact & Separate Declarations -->
            <div data-wizard-step="4" data-step-title="Escort, emergency contact & confirmation" class="pfg-wizard-step space-y-6" hidden>
              <div>
                <h2 class="pfg-step-heading">Escort, emergency contact &amp; confirmation</h2>
                <p class="pfg-step-lead">Add escort and emergency contact details, then review your declarations to complete registration.</p>
              </div>

              <?= pfgRenderEscortSection([]) ?>

              <div class="space-y-4 border-t border-[#E6E0F5] pt-5">
                <div class="flex flex-wrap items-center justify-between gap-2">
                  <h3 class="text-base font-bold text-[#202D59]">Emergency Contact</h3>
                  <span id="pfg-emergency-requirement-badge" class="rounded-full bg-[#F2E9FE] px-3 py-0.5 text-xs font-bold text-[#5B2A86]">
                    Optional for adult delegates
                  </span>
                </div>
                <div class="grid gap-4 sm:grid-cols-3">
                  <div data-field-wrap="emergencyContactName">
                    <label for="pfg-ec-name" class="block text-sm font-bold text-[#202D59]">
                      Full name <span data-ec-star="true" class="hidden text-red-700" aria-hidden="true">*</span>
                    </label>
                    <input id="pfg-ec-name" type="text" name="emergencyContactName" maxlength="150" class="pfg-input mt-1.5" />
                  </div>
                  <div data-field-wrap="emergencyContactRelationship">
                    <label for="pfg-ec-rel" class="block text-sm font-bold text-[#202D59]">Relationship</label>
                    <select id="pfg-ec-rel" name="emergencyContactRelationship" class="pfg-input mt-1.5">
                      <option value="">Select relationship</option>
                      <?php foreach (PFG_EMERGENCY_RELATIONSHIPS as $er): ?>
                        <option value="<?= $esc($er) ?>"><?= $esc($er) ?></option>
                      <?php endforeach; ?>
                    </select>
                  </div>
                  <div data-field-wrap="emergencyContactPhone">
                    <label for="pfg-ec-phone" class="block text-sm font-bold text-[#202D59]">
                      Phone number <span data-ec-star="true" class="hidden text-red-700" aria-hidden="true">*</span>
                    </label>
                    <input id="pfg-ec-phone" type="tel" name="emergencyContactPhone" maxlength="20" placeholder="+91 98765 43210" class="pfg-input mt-1.5" />
                  </div>
                </div>
              </div>

              <div class="border-t border-[#E6E0F5] pt-5">
                <?= pfgRenderConsentDeclarations('ATTENDEE', []) ?>
              </div>
            </div>

            <!-- Wizard Navigation Bar -->
            <div class="pfg-wizard-nav">
              <div class="pfg-wizard-nav__left">
                <a id="pfg-btn-cancel" href="/apply" class="pfg-wizard-btn-prev">Cancel</a>
                <button type="button" id="pfg-btn-prev" class="pfg-wizard-btn-prev" hidden>
                  <span aria-hidden="true">&larr;</span>
                  <span>Previous</span>
                </button>
              </div>
              <div class="pfg-wizard-nav__right">
                <button type="button" id="pfg-btn-next" class="pfg-wizard-btn-next">
                  <span id="pfg-btn-next-label">Next: About you</span>
                  <span aria-hidden="true">&rarr;</span>
                </button>
                <button type="button" id="pfg-btn-review" class="pfg-wizard-btn-prev" hidden>
                  Review details
                </button>
                <button type="submit" id="pfg-btn-submit" class="pfg-wizard-btn-next" hidden>
                  Confirm &amp; Submit Registration
                </button>
              </div>
            </div>
          </form>

          <section id="pfg-review-panel" aria-labelledby="pfg-review-heading" tabindex="-1" class="space-y-4" hidden></section>
          <section id="pfg-confirmation-panel" aria-live="polite" tabindex="-1" class="space-y-4" hidden></section>
        </div>
      <?php endif; ?>
      </div>
    </div>
  </div>
</main>

<script>window.__PFG_FORM_BOOT__ = <?= pfgSafeJsonForScript($bootData) ?>;</script>
<script src="/assets/js/qrcode-gen.js?v=2"></script>
<script src="/assets/js/shared-accessibility.js?v=2"></script>
<script src="/assets/js/category-forms.js?v=5"></script>
<?php require_once __DIR__ . '/../includes/footer.php'; ?>
