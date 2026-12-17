<?php
declare(strict_types=1);

/**
 * Section 7: Festival Venues & Directions
 * Displays organizer-approved venue names and Google Maps direction links cleanly
 * (no unrequested venue photos or unverified accessibility claims), structured as a
 * data-driven list so additional venues can be added easily once finalized.
 */

$pfgGroundsEscape = static function (string $value): string {
    if (function_exists('e')) {
        return (string)e($value);
    }
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
};

$pfgApprovedVenues = [
    [
        'name'    => 'MSU Baroda',
        'address' => 'The Maharaja Sayajirao University of Baroda, Pratapgunj, Vadodara, Gujarat',
        'mapUrl'  => 'https://www.google.com/maps/search/?api=1&query=The+Maharaja+Sayajirao+University+of+Baroda+Vadodara+Gujarat',
    ],
    [
        'name'    => 'Sama Indoor Stadium',
        'address' => 'Sama, Vadodara, Gujarat',
        'mapUrl'  => 'https://www.google.com/maps/search/?api=1&query=Sama+Indoor+Stadium+Vadodara+Gujarat',
    ],
];
?>
<section id="gallery" aria-labelledby="gallery-heading" class="pfg-ed-grounds">
  <div class="pfg-ed-grounds__ornament pfg-ed-grounds__ornament--left" aria-hidden="true"></div>
  <div class="pfg-ed-grounds__ornament pfg-ed-grounds__ornament--right" aria-hidden="true"></div>

  <div class="pfg-ed-grounds__inner">
    <h2 id="gallery-heading" class="pfg-ed-grounds__heading">Festival Venues</h2>
    <p class="pfg-ed-grounds__lead">
      Vadodara, Gujarat &middot; 28–30 January 2027. Additional venue assignments will be updated once finalised.
    </p>

    <div class="pfg-ed-grounds__venue-cards">
      <?php foreach ($pfgApprovedVenues as $venue): ?>
        <article class="pfg-ed-grounds__venue-card">
          <div class="pfg-ed-grounds__venue-meta">
            <h3 class="pfg-ed-grounds__venue-name"><?= $pfgGroundsEscape($venue['name']) ?></h3>
            <p class="pfg-ed-grounds__venue-addr"><?= $pfgGroundsEscape($venue['address']) ?></p>
          </div>
          <a
            href="<?= $pfgGroundsEscape($venue['mapUrl']) ?>"
            target="_blank"
            rel="noopener noreferrer"
            class="pfg-ed-grounds__map-link"
          >
            <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
              <path d="M20 10c0 4.993-5.539 10.193-7.399 11.799a1 1 0 0 1-1.202 0C9.539 20.193 4 14.993 4 10a8 8 0 0 1 16 0" />
              <circle cx="12" cy="10" r="3" />
            </svg>
            <span>Open in Google Maps</span>
            <span aria-hidden="true">&rarr;</span>
            <span class="sr-only"> (opens in a new tab)</span>
          </a>
        </article>
      <?php endforeach; ?>
    </div>
  </div>
</section>
