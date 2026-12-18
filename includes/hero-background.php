<?php
declare(strict_types=1);

$heroStrokeColor = isset($strokeColor) && is_string($strokeColor) ? $strokeColor : '#9783C5';
$heroSecondaryStrokeColor = isset($secondaryStrokeColor) && is_string($secondaryStrokeColor) ? $secondaryStrokeColor : '#B5A4DF';
?>
<div
  aria-hidden="true"
  class="pfg-hero-bg pointer-events-none select-none absolute inset-0 z-0 overflow-hidden"
>
  <!-- Subtle luminous radial center wash keeping headline & body copy spotless -->
  <div class="pfg-hero-wash absolute inset-0"></div>

  <!-- CENTER-BOTTOM CONNECTING HORIZON WAVES -->
  <svg
    viewBox="0 0 1360 272"
    fill="none"
    xmlns="http://www.w3.org/2000/svg"
    class="pfg-hero-waves absolute bottom-[44px] left-0 h-auto w-full opacity-80 sm:bottom-[26px] sm:left-[6%] sm:w-[88%] sm:opacity-85 md:bottom-0 md:left-[14%] md:w-[72%] md:opacity-95"
    aria-hidden="true"
    focusable="false"
  >
    <image
      href="/assets/illustrations/horizon-waves.png"
      x="0"
      y="0"
      width="1360"
      height="272"
      preserveAspectRatio="none"
    />
    <path
      d="M 40 218 Q 340 162 660 212 T 1320 174"
      stroke="<?= htmlspecialchars($heroSecondaryStrokeColor, ENT_QUOTES, 'UTF-8') ?>"
      stroke-opacity="0.32"
      stroke-width="1.2"
      stroke-linecap="round"
    />
  </svg>

  <!-- UPPER LEFT — Statue of Unity -->
  <div class="pfg-hero-monument pfg-hero-monument--unity absolute left-0 top-[1%] w-[46vw] min-w-[168px] max-w-[235px] opacity-90 sm:top-[2%] sm:w-[250px] md:top-[4%] md:w-[295px] md:opacity-95 lg:w-[375px] lg:opacity-100 xl:top-[5%] xl:w-[445px]">
    <svg
      viewBox="0 0 700 440"
      fill="none"
      xmlns="http://www.w3.org/2000/svg"
      class="h-auto w-full"
      aria-hidden="true"
      focusable="false"
    >
      <image
        href="/assets/illustrations/statue-of-unity.png"
        x="0"
        y="0"
        width="700"
        height="440"
        preserveAspectRatio="xMinYMid meet"
      />
      <path
        d="M 0 382 Q 210 356 450 388 T 690 416"
        stroke="<?= htmlspecialchars($heroSecondaryStrokeColor, ENT_QUOTES, 'UTF-8') ?>"
        stroke-opacity="0.35"
        stroke-width="1.1"
        stroke-linecap="round"
      />
      <path
        d="M 118 332 L 264 312 L 442 354"
        stroke="<?= htmlspecialchars($heroStrokeColor, ENT_QUOTES, 'UTF-8') ?>"
        stroke-opacity="0.22"
        stroke-width="0.9"
        stroke-linecap="round"
      />
    </svg>
  </div>

  <!-- LOWER LEFT — Adalaj Stepwell -->
  <div class="pfg-hero-monument pfg-hero-monument--adalaj block absolute left-0 bottom-[52px] sm:bottom-[34px] md:bottom-0 w-[47vw] min-w-[170px] max-w-[240px] opacity-85 md:w-[310px] md:opacity-95 lg:w-[400px] lg:opacity-100 xl:w-[475px]">
    <svg
      viewBox="0 0 720 572"
      fill="none"
      xmlns="http://www.w3.org/2000/svg"
      class="h-auto w-full"
      aria-hidden="true"
      focusable="false"
    >
      <image
        href="/assets/illustrations/adalaj-stepwell.png"
        x="0"
        y="0"
        width="720"
        height="572"
        preserveAspectRatio="xMinYMax meet"
      />
      <path
        d="M 320 404 Q 495 362 695 438"
        stroke="<?= htmlspecialchars($heroSecondaryStrokeColor, ENT_QUOTES, 'UTF-8') ?>"
        stroke-opacity="0.32"
        stroke-width="1.1"
        stroke-linecap="round"
      />
      <path
        d="M 0 448 Q 210 478 460 546"
        stroke="<?= htmlspecialchars($heroStrokeColor, ENT_QUOTES, 'UTF-8') ?>"
        stroke-opacity="0.24"
        stroke-width="0.95"
        stroke-linecap="round"
      />
    </svg>
  </div>

  <!-- UPPER RIGHT — Somnath Temple -->
  <div class="pfg-hero-monument pfg-hero-monument--somnath absolute right-0 top-[1.5%] w-[48vw] min-w-[172px] max-w-[245px] opacity-90 sm:top-[3.5%] sm:w-[260px] md:top-[7%] md:w-[300px] md:opacity-95 lg:w-[385px] lg:opacity-100 xl:top-[9%] xl:w-[455px]">
    <svg
      viewBox="0 0 728 430"
      fill="none"
      xmlns="http://www.w3.org/2000/svg"
      class="h-auto w-full"
      aria-hidden="true"
      focusable="false"
    >
      <image
        href="/assets/illustrations/somnath-temple.png"
        x="0"
        y="0"
        width="728"
        height="430"
        preserveAspectRatio="xMaxYMid meet"
      />
      <path
        d="M 24 388 Q 260 334 510 316 T 728 324"
        stroke="<?= htmlspecialchars($heroSecondaryStrokeColor, ENT_QUOTES, 'UTF-8') ?>"
        stroke-opacity="0.32"
        stroke-width="1.1"
        stroke-linecap="round"
      />
      <path
        d="M 160 398 Q 410 344 728 352"
        stroke="<?= htmlspecialchars($heroStrokeColor, ENT_QUOTES, 'UTF-8') ?>"
        stroke-opacity="0.22"
        stroke-width="0.95"
        stroke-linecap="round"
      />
    </svg>
  </div>

  <!-- LOWER RIGHT — Gujarati Lakeside Pavilion -->
  <div class="pfg-hero-monument pfg-hero-monument--pavilion block absolute right-0 bottom-[54px] sm:bottom-[36px] md:bottom-0 w-[47vw] min-w-[170px] max-w-[240px] opacity-85 md:w-[310px] md:opacity-95 lg:w-[400px] lg:opacity-100 xl:w-[480px]">
    <svg
      viewBox="0 0 728 502"
      fill="none"
      xmlns="http://www.w3.org/2000/svg"
      class="h-auto w-full"
      aria-hidden="true"
      focusable="false"
    >
      <image
        href="/assets/illustrations/gujarat-pavilion.png"
        x="0"
        y="0"
        width="728"
        height="502"
        preserveAspectRatio="xMaxYMax meet"
      />
      <path
        d="M 36 244 Q 260 226 520 228 T 728 232"
        stroke="<?= htmlspecialchars($heroSecondaryStrokeColor, ENT_QUOTES, 'UTF-8') ?>"
        stroke-opacity="0.30"
        stroke-width="1.05"
        stroke-linecap="round"
      />
      <path
        d="M 110 472 Q 360 398 640 422"
        stroke="<?= htmlspecialchars($heroStrokeColor, ENT_QUOTES, 'UTF-8') ?>"
        stroke-opacity="0.24"
        stroke-width="0.95"
        stroke-linecap="round"
      />
    </svg>
  </div>

  <!-- Mobile-only soft central readability halo preserving crisp corner monuments -->
  <div class="pfg-hero-center-veil absolute inset-0"></div>
</div>
