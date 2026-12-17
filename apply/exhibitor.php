<?php
declare(strict_types=1);

/**
 * /apply/exhibitor -> apply/exhibitor.php
 * Purple Festival Gujarat 2027 — Exhibitor Stall Registration Form
 *
 * Fields (per organizer meeting Section I):
 *   - Full Name, Email, Mobile / WhatsApp Phone
 *   - Organisation / Company / Startup Name
 *   - Type of Stall / Pavilion Category (NGO, Assistive Technology, Startup)
 *   - Are you a person with a disability? (Yes / No ONLY + conditional 21 + Other)
 *   - Exhibition Description (~100 words, accessible live word counter with soft guidance)
 *   - 5 separate declarations/consents (3 required, 2 optional)
 *   - Server-config-gated Razorpay fee summary & Checkout (ZERO guessed prices or hardcoded keys)
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/database.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/registration-validators.php';
require_once __DIR__ . '/../includes/razorpay-service.php';
require_once __DIR__ . '/../includes/form-components/applicant-details.php';
require_once __DIR__ . '/../includes/form-components/wave-stepper.php';
require_once __DIR__ . '/../includes/form-components/shared-accessibility.php';
require_once __DIR__ . '/../includes/form-components/consent-declarations.php';

$esc = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');

$pdo = null;
$registrationOpen = false;
$csrfToken = '';
$razorpayConfig = [
    'enabled'           => false,
    'hasCredentials'    => false,
    'hasPricing'        => false,
    'unresolvedPricing' => true,
    'keyId'             => '',
    'pricing'           => [],
];

try {
    $pdo = getDb();
    $registrationOpen = pfgIsPublicRegistrationOpen($pdo);
    $csrfToken = getCsrfToken();
    $razorpayConfig = pfgGetExhibitorPricingConfig($pdo);
} catch (Throwable $e) {
    error_log('[/apply/exhibitor] load warning: ' . $e->getMessage());
    $registrationOpen = defined('REGISTRATION_PUBLIC_OPEN') ? (bool)REGISTRATION_PUBLIC_OPEN : false;
    try {
        $csrfToken = getCsrfToken();
    } catch (Throwable $e2) {
        $csrfToken = '';
    }
}

$bootData = [
    'categoryCode'     => 'EXHIBITOR',
    'categoryName'     => 'Exhibitor',
    'csrfToken'        => $csrfToken,
    'registrationOpen' => $registrationOpen,
    'razorpay'         => [
        'enabled' => (bool)$razorpayConfig['enabled'],
        'keyId'   => $razorpayConfig['enabled'] ? (string)$razorpayConfig['keyId'] : '',
        'pricing' => $razorpayConfig['pricing'],
    ],
];

$pageTitle = 'Exhibitor Registration | Purple Festival Gujarat 2027';
$pageDescription = 'Register as an Exhibitor (NGO, Assistive Technology, or Startup pavilion) for Purple Festival Gujarat 2027 (28–30 January 2027, Vadodara).';
$extraHeadHtml = (isset($extraHeadHtml) ? $extraHeadHtml . "\n" : '')
    . '  <link rel="stylesheet" href="/assets/css/form-wave-stepper.css?v=2" />';

require_once __DIR__ . '/../includes/header.php';
?>
<main id="main-content" tabindex="-1" class="pfg-reg-shell focus:outline-none">
  <?= pfgRenderRegEdgeRibbons() ?>

  <div class="pfg-reg-wrap">
    <div class="pfg-reg-topbar">
      <nav aria-label="Breadcrumb">
        <a href="/apply" class="pfg-reg-back-hub">&larr; Back to registration options</a>
      </nav>
      <p class="pfg-reg-meta-pill">28–30 January 2027 &middot; Exhibition Stalls</p>
    </div>

    <div class="pfg-reg-card">
      <?= pfgRenderRegCardHeader('Exhibitor Stall Registration') ?>

      <div class="pfg-reg-card__body">
      <?php if (!$registrationOpen): ?>
        <?= pfgRenderRegistrationClosedCard('Exhibitor Registration') ?>
      <?php else: ?>
        <div class="space-y-6">
          <p class="text-sm text-[#334068]">
            Showcase your work across the NGO, Assistive Technology, and Startup pavilions in Vadodara.
          </p>
          <div
            id="pfg-form-error-summary"
            role="alert"
            aria-live="assertive"
            tabindex="-1"
            class="mb-6 rounded-xl border-2 border-red-600 bg-red-50 p-4 text-sm text-red-900"
            hidden
          ></div>

          <form id="pfg-category-form" novalidate class="space-y-6">
            <!-- Accessible anti-spam honeypot -->
            <div class="sr-only" aria-hidden="true">
              <label for="pfg-exh-hp">Leave this field empty</label>
              <input id="pfg-exh-hp" type="text" name="websiteHp" value="" tabindex="-1" autocomplete="off" />
            </div>

            <!-- 1. Exhibitor Contact & Organisation Details -->
            <section aria-labelledby="pfg-exh-contact-heading" class="space-y-4">
              <div>
                <h2 id="pfg-exh-contact-heading" class="pfg-step-heading">Exhibitor Details</h2>
                <p class="pfg-step-lead">Provide your contact details, organisation name, and exhibition stall category.</p>
              </div>

              <div class="grid gap-4 sm:grid-cols-2">
                <div data-field-wrap="fullName">
                  <label for="pfg-exh-name" class="block text-sm font-bold text-[#202D59]">
                    Full name <span class="text-red-700" aria-hidden="true">*</span>
                  </label>
                  <input id="pfg-exh-name" type="text" name="fullName" required maxlength="200" autocomplete="name" placeholder="Primary exhibitor contact name" class="pfg-input mt-1.5" />
                </div>

                <div data-field-wrap="organizationName">
                  <label for="pfg-exh-org" class="block text-sm font-bold text-[#202D59]">
                    Organisation / Startup name <span class="text-red-700" aria-hidden="true">*</span>
                  </label>
                  <input id="pfg-exh-org" type="text" name="organizationName" required maxlength="200" autocomplete="organization" placeholder="NGO, company, institution, or startup name" class="pfg-input mt-1.5" />
                </div>
              </div>

              <div class="grid gap-4 sm:grid-cols-2">
                <div data-field-wrap="email">
                  <label for="pfg-exh-email" class="block text-sm font-bold text-[#202D59]">
                    Email address <span class="text-red-700" aria-hidden="true">*</span>
                  </label>
                  <input id="pfg-exh-email" type="email" name="email" required maxlength="255" autocomplete="email" placeholder="name@organisation.org" class="pfg-input mt-1.5" />
                </div>

                <div data-field-wrap="phone">
                  <label for="pfg-exh-phone" class="block text-sm font-bold text-[#202D59]">
                    Mobile / WhatsApp number <span class="text-red-700" aria-hidden="true">*</span>
                  </label>
                  <input id="pfg-exh-phone" type="tel" name="phone" required maxlength="20" autocomplete="tel" placeholder="+91 98765 43210" class="pfg-input mt-1.5" />
                </div>
              </div>

              <input type="hidden" name="country" value="India" />
            </section>

            <!-- 2. Type of Stall / Pavilion Category -->
            <fieldset class="min-w-0 max-w-full border-0 p-0" data-field-wrap="stallCategory">
              <legend class="text-base font-bold text-[#202D59]">
                Type of stall / pavilion category <span class="text-red-700" aria-hidden="true">*</span>
              </legend>
              <p class="mt-1 text-xs text-[#334068]">Select the pavilion category that best describes your exhibition stall.</p>
              <div class="mt-3 grid gap-3 sm:grid-cols-3" role="radiogroup" aria-label="Type of stall">
                <?php
                $stallCards = [
                    'NGO'                  => ['title' => 'NGO', 'desc' => 'Non-profit organisations, DPOs, and community collectives'],
                    'ASSISTIVE_TECHNOLOGY' => ['title' => 'Assistive Technology', 'desc' => 'Assistive devices, accessibility software, and inclusive tools'],
                    'STARTUP'              => ['title' => 'Startup', 'desc' => 'Inclusive startups and social impact enterprises'],
                ];
                foreach ($stallCards as $sCode => $sMeta):
                    $sId = 'pfg-stall-' . strtolower($sCode);
                    $feeInr = $razorpayConfig['pricing'][$sCode]['amountInr'] ?? null;
                ?>
                  <label for="<?= $esc($sId) ?>" class="pfg-choice-box flex-col items-start gap-1 py-3">
                    <span class="flex items-center gap-2.5 font-bold">
                      <input id="<?= $esc($sId) ?>" type="radio" name="stallCategory" value="<?= $esc($sCode) ?>" required class="h-4 w-4 accent-[#5B2A86]" />
                      <span><?= $esc($sMeta['title']) ?></span>
                    </span>
                    <span class="pl-6 text-xs text-[#334068]"><?= $esc($sMeta['desc']) ?></span>
                    <?php if ($razorpayConfig['enabled'] && $feeInr !== null && (int)$feeInr > 0): ?>
                      <span class="pl-6 pt-1 text-xs font-bold text-[#5B2A86]">INR <?= number_format((int)$feeInr) ?></span>
                    <?php endif; ?>
                  </label>
                <?php endforeach; ?>
              </div>
            </fieldset>

            <!-- 3. Disability Identification (Yes / No ONLY) -->
            <?= pfgRenderDisabilityIdentificationSection($pdo, [], ['showList' => true]) ?>

            <!-- 4. Exhibition Description (~100 words, soft guidance + live word counter) -->
            <div data-field-wrap="exhibitionDescription" class="space-y-1.5">
              <div class="flex flex-wrap items-baseline justify-between gap-2">
                <label for="pfg-exh-description" class="block text-sm font-bold text-[#202D59]">
                  Describe your exhibition <span class="text-red-700" aria-hidden="true">*</span>
                </label>
                <span id="pfg-exh-word-count" class="rounded-full bg-[#F2E9FE] px-2.5 py-0.5 text-xs font-bold text-[#5B2A86]" aria-live="polite">
                  0 / ~100 words
                </span>
              </div>
              <p id="pfg-exh-word-hint" class="text-xs text-[#334068]">
                Target around 100 words describing what you will showcase at Purple Festival Gujarat 2027.
              </p>
              <textarea
                id="pfg-exh-description"
                name="exhibitionDescription"
                rows="4"
                required
                maxlength="2000"
                aria-describedby="pfg-exh-word-hint pfg-exh-word-count"
                placeholder="Briefly describe your products, assistive solutions, NGO work, or demonstration in about 100 words..."
                class="pfg-textarea mt-1"
              ></textarea>
            </div>

            <!-- 5. Transparent Stall Fee & Payment Status Box (ZERO guessed amounts) -->
            <div class="rounded-xl border-2 border-[#DCE5F7] bg-[#FAF9FF] p-4 text-sm text-[#202D59]" role="region" aria-label="Stall fee and payment information">
              <p class="font-bold text-[#202D59]">Stall Fee &amp; Payment Information</p>
              <?php if ($razorpayConfig['enabled']): ?>
                <p id="pfg-exh-fee-summary" class="mt-1 text-xs leading-relaxed text-[#334068]">
                  Select your stall category above to view the applicable stall fee. Clicking submit will open secure Razorpay payment checkout and issue a payment receipt upon server verification.
                </p>
              <?php else: ?>
                <p id="pfg-exh-fee-summary" class="mt-1 text-xs leading-relaxed text-[#334068]">
                  Category-wise stall fees, GST details, and online Razorpay payment checkout are pending final confirmation by the Festival Secretariat. You may submit your exhibitor application now — no online payment will be charged until final fees are confirmed and published.
                </p>
              <?php endif; ?>
            </div>

            <!-- 6. Separate Declarations & Consents -->
            <div class="border-t border-[#E6E0F5] pt-5">
              <?= pfgRenderConsentDeclarations('EXHIBITOR', []) ?>
            </div>

            <!-- Submit & Review Actions -->
            <div class="pfg-wizard-nav">
              <div class="pfg-wizard-nav__left">
                <a id="pfg-btn-cancel" href="/apply" class="pfg-wizard-btn-prev">Cancel</a>
              </div>
              <div class="pfg-wizard-nav__right">
                <button type="button" id="pfg-btn-review" class="pfg-wizard-btn-prev">
                  Review details
                </button>
                <button type="submit" id="pfg-btn-submit" class="pfg-wizard-btn-next">
                  <?= $razorpayConfig['enabled'] ? 'Proceed to Payment &amp; Submit' : 'Submit Exhibitor Application' ?>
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
<?php if ($razorpayConfig['enabled']): ?>
<script src="https://checkout.razorpay.com/v1/checkout.js"></script>
<?php endif; ?>
<script src="/assets/js/qrcode-gen.js?v=2"></script>
<script src="/assets/js/shared-accessibility.js?v=2"></script>
<script src="/assets/js/category-forms.js?v=4"></script>
<?php require_once __DIR__ . '/../includes/footer.php'; ?>
