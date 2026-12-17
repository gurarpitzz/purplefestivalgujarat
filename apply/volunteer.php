<?php
declare(strict_types=1);

/**
 * /apply/volunteer -> apply/volunteer.php
 * Public Festival Volunteer registration is disabled per organizer decision.
 * Existing internal volunteer records remain intact for authorized staff in /admin.
 */

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/database.php';

$pageTitle = 'Volunteer Coordination | Purple Festival Gujarat 2027';
$pageDescription = 'Festival volunteer onboarding for Purple Festival Gujarat 2027 (28–30 January 2027, Vadodara) is coordinated internally by the Festival Secretariat.';

require_once __DIR__ . '/../includes/header.php';
?>
<main id="main-content" tabindex="-1" class="min-h-[70vh] bg-[#FBF8F1] px-4 py-14 text-[#202D59] focus:outline-none sm:px-6">
  <div class="mx-auto max-w-2xl rounded-2xl border-2 border-[#202D59]/15 bg-white p-8 shadow-sm">
    <p class="text-xs font-bold uppercase tracking-[0.14em] text-[#5B2A86]">Purple Festival Gujarat 2027 &middot; 28–30 January 2027</p>
    <h1 class="mt-2 text-2xl font-extrabold text-[#202D59] sm:text-3xl">
      Public Volunteer Registration Is Not Available
    </h1>
    <p class="mt-4 text-sm leading-relaxed text-[#334068] sm:text-base">
      Volunteer onboarding for Purple Festival Gujarat 2027 is managed internally through partner
      institutions and the Festival Secretariat rather than through a public registration form.
    </p>
    <p class="mt-3 text-sm leading-relaxed text-[#334068] sm:text-base">
      You are warmly welcome to register as a <strong>Delegate</strong>, or contact
      <a href="mailto:purplefestivalgujarat@gmail.com" class="font-bold text-[#5B2A86] underline">purplefestivalgujarat@gmail.com</a>.
    </p>
    <div class="mt-6 flex flex-wrap gap-3">
      <a href="/apply/delegate" class="touch-target inline-flex items-center justify-center rounded-lg bg-[#5B2A86] px-6 py-3 text-sm font-bold text-white hover:bg-[#3F1964]">
        Register as Delegate
      </a>
      <a href="/apply" class="touch-target inline-flex items-center justify-center rounded-lg border-2 border-[#202D59] bg-white px-5 py-3 text-sm font-bold text-[#202D59] hover:bg-[#DDDDF9]">
        Back to Registration Options
      </a>
    </div>
  </div>
</main>
<?php require_once __DIR__ . '/../includes/footer.php'; ?>
