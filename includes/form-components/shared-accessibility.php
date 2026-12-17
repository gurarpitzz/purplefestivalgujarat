<?php
declare(strict_types=1);

/**
 * Reusable Form Component 1: Disability Identification (Yes/No + 21 RPwD + Other)
 * and Personal Assistant / Escort Module.
 *
 * Meeting-aligned requirements:
 * - Disability Yes/No is placed FIRST in "About you" (no "Prefer not to say").
 * - If Yes: reveals all 21 canonical RPwD Act 2016 disabilities as checkboxes
 *   PLUS the 22nd "Other" checkbox and an optional self-description field.
 * - If No: hides the list and clears any stale selections client- and server-side.
 * - Communication/format/mobility/sensory accommodation request sections removed
 *   from public forms to avoid promising unguaranteed services.
 * - Escort / personal assistant checkbox preserved cleanly in confirmation step.
 */

if (!function_exists('pfgLoadDisabilitiesForForm')) {
    function pfgLoadDisabilitiesForForm(?PDO $pdo = null): array
    {
        $rows = [];
        if ($pdo instanceof PDO) {
            try {
                $stmt = $pdo->query('SELECT code, name, rpwd_group, display_order FROM disability_categories ORDER BY display_order ASC');
                if ($stmt) {
                    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
                        $code = strtoupper(trim((string)($r['code'] ?? '')));
                        if ($code === '' || $code === 'OTHER') {
                            continue;
                        }
                        $rows[] = [
                            'code'  => $code,
                            'name'  => (string)$r['name'],
                            'group' => (string)$r['rpwd_group'],
                        ];
                    }
                }
            } catch (Throwable $e) {
            }
        }
        if (empty($rows) && defined('RPWD_21_DISABILITIES')) {
            foreach (RPWD_21_DISABILITIES as $d) {
                $rows[] = [
                    'code'  => strtoupper((string)$d['code']),
                    'name'  => (string)$d['name'],
                    'group' => (string)$d['rpwdGroup'],
                ];
            }
        }
        return $rows;
    }
}

if (!function_exists('pfgRenderDisabilityIdentificationSection')) {
    /**
     * Renders the conditional Disability Identification (Yes/No + 21 RPwD + 22nd Other + Self-description).
     * Intended as the FIRST question in the "About you" section.
     */
    function pfgRenderDisabilityIdentificationSection(?PDO $pdo = null, array $state = [], array $options = []): string
    {
        $esc = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
        $disabilities = pfgLoadDisabilitiesForForm($pdo);

        $isPwd = strtoupper(trim((string)($state['isPersonWithDisability'] ?? '')));
        if (!in_array($isPwd, ['YES', 'NO'], true)) {
            $isPwd = '';
        }
        $selectedDisCodes = array_map('strtoupper', is_array($state['disabilityCategoryCodes'] ?? null) ? $state['disabilityCategoryCodes'] : []);
        $disSelfDesc = (string)($state['disabilitySelfDescription'] ?? '');
        $showList = !array_key_exists('showList', $options) || (bool)$options['showList'];

        // Preserve canonical RPwD grouping and order across all 21 disabilities, then append 22nd "Other"
        $disByGroup = [];
        foreach ($disabilities as $d) {
            $grp = $d['group'] !== '' ? $d['group'] : 'Specified Disability';
            $disByGroup[$grp][] = $d;
        }
        $disByGroup['Other'] = [
            [
                'code'  => 'OTHER',
                'name'  => 'Other (not listed above)',
                'group' => 'Other',
            ],
        ];
        $totalChoices = count($disabilities) + 1;

        ob_start();
        ?>
        <div
          id="pfg-disability-identification"
          data-shared-accessibility="true"
          class="space-y-4 rounded-xl border-2 border-[#DCE5F7] bg-[#FAF9FF] p-5"
        >
          <fieldset class="min-w-0 max-w-full border-0 p-0" data-field-wrap="isPersonWithDisability">
            <legend class="text-base font-bold text-[#202D59]">
              Are you a person with a disability? <span class="text-red-700" aria-hidden="true">*</span>
            </legend>
            <p class="mt-1 text-xs leading-relaxed text-[#334068]">
              Confidential under the DPDP Act, 2023. Restricted to authorised Festival Secretariat coordinators and never shared publicly.
            </p>
            <div class="mt-3 grid grid-cols-2 gap-3 max-w-md" role="radiogroup" aria-label="Are you a person with a disability?">
              <?php
              $pwdOpts = [
                  ['value' => 'YES', 'label' => 'Yes'],
                  ['value' => 'NO',  'label' => 'No'],
              ];
              foreach ($pwdOpts as $opt):
                  $checked = ($isPwd === $opt['value']);
                  $inputId = 'pfg-pwd-' . strtolower($opt['value']);
              ?>
                <label
                  for="<?= $esc($inputId) ?>"
                  class="touch-target flex cursor-pointer items-center gap-2.5 rounded-lg border-2 border-[#DCE5F7] bg-white px-4 py-3 text-sm font-semibold text-[#202D59] transition-colors hover:border-[#5B2A86] has-[:checked]:border-[#5B2A86] has-[:checked]:bg-[#F2E9FE]"
                >
                  <input
                    id="<?= $esc($inputId) ?>"
                    type="radio"
                    name="isPersonWithDisability"
                    value="<?= $esc($opt['value']) ?>"
                    required
                    <?= $checked ? 'checked' : '' ?>
                    <?php if ($opt['value'] === 'YES' && $showList): ?>aria-controls="pfg-disability-disclosure-panel" aria-expanded="<?= $checked ? 'true' : 'false' ?>"<?php endif; ?>
                    class="h-4 w-4 accent-[#5B2A86]"
                  />
                  <span><?= $esc($opt['label']) ?></span>
                </label>
              <?php endforeach; ?>
            </div>
          </fieldset>

          <?php if ($showList): ?>
          <!-- Conditional 21 RPwD Disabilities + 22nd Other Checkboxes (hidden & cleared when No) -->
          <div
            id="pfg-disability-disclosure-panel"
            class="space-y-4 rounded-xl border-2 border-[#5B2A86]/25 bg-white p-5"
            <?= $isPwd === 'YES' ? '' : 'hidden' ?>
          >
            <div>
              <h3 class="text-sm font-bold text-[#202D59]">
                Select applicable disability categories (21 RPwD Act, 2016 categories + Other)
              </h3>
              <p class="mt-1 text-xs text-[#334068]">
                Select all that apply. No medical certificate is required during online registration.
              </p>
            </div>

            <div>
              <label for="pfg-a11y-disability-search" class="block text-xs font-bold uppercase tracking-wide text-[#202D59]">
                Search disabilities
              </label>
              <input
                id="pfg-a11y-disability-search"
                type="search"
                autocomplete="off"
                placeholder="Type to filter (e.g., Blindness, Hearing, Autism, Locomotor, Other)..."
                class="mt-1.5 w-full rounded-lg border-2 border-[#DCE5F7] bg-white px-3.5 py-2.5 text-sm text-[#202D59] placeholder:text-[#5C6689] focus:border-[#5B2A86] focus:outline-none"
              />
              <p id="pfg-a11y-search-status" role="status" aria-live="polite" class="mt-1 text-xs text-[#334068]">
                Showing all <?= (int)$totalChoices ?> options (21 RPwD categories + Other)
              </p>
            </div>

            <div id="pfg-a11y-disability-groups" class="space-y-4" data-field-wrap="disabilityCategoryCodes">
              <?php foreach ($disByGroup as $groupName => $groupItems): ?>
                <fieldset class="min-w-0 max-w-full rounded-lg border border-[#E6E0F5] bg-[#FAF9FF] p-3.5" data-disability-group="<?= $esc($groupName) ?>">
                  <legend class="px-1 text-xs font-bold uppercase tracking-wider text-[#5B2A86]">
                    <?= $esc($groupName) ?>
                  </legend>
                  <div class="mt-2 grid gap-2 sm:grid-cols-2">
                    <?php foreach ($groupItems as $dItem):
                        $dCode = $dItem['code'];
                        $dChecked = in_array($dCode, $selectedDisCodes, true);
                        $dId = 'pfg-dis-' . strtolower(preg_replace('/[^a-zA-Z0-9_-]/', '-', $dCode));
                        $searchText = strtolower($dItem['name'] . ' ' . $groupName . ' ' . $dCode);
                    ?>
                      <label
                        for="<?= $esc($dId) ?>"
                        data-disability-item="true"
                        data-search-text="<?= $esc($searchText) ?>"
                        class="touch-target flex cursor-pointer items-start gap-2.5 rounded-lg border border-[#DCE5F7] bg-white px-3 py-2.5 text-sm text-[#202D59] hover:border-[#5B2A86] has-[:checked]:border-[#5B2A86] has-[:checked]:bg-[#F2E9FE]"
                      >
                        <input
                          id="<?= $esc($dId) ?>"
                          type="checkbox"
                          name="disabilityCategoryCodes[]"
                          value="<?= $esc($dCode) ?>"
                          <?= $dChecked ? 'checked' : '' ?>
                          class="mt-0.5 h-4 w-4 shrink-0 accent-[#5B2A86]"
                        />
                        <span class="leading-snug"><?= $esc($dItem['name']) ?></span>
                      </label>
                    <?php endforeach; ?>
                  </div>
                </fieldset>
              <?php endforeach; ?>
            </div>

            <div data-field-wrap="disabilitySelfDescription">
              <label for="pfg-disability-self-desc" class="block text-sm font-semibold text-[#202D59]">
                Self-description or additional context (optional)
              </label>
              <p class="mt-0.5 text-xs text-[#334068]">
                If you selected “Other” or wish to share helpful context, you may describe it here (encrypted at rest).
              </p>
              <textarea
                id="pfg-disability-self-desc"
                name="disabilitySelfDescription"
                rows="3"
                maxlength="1000"
                class="mt-1.5 w-full rounded-lg border-2 border-[#DCE5F7] bg-white px-3.5 py-2.5 text-sm text-[#202D59] focus:border-[#5B2A86] focus:outline-none"
                placeholder="Optional self-description or context..."
              ><?= $esc($disSelfDesc) ?></textarea>
              <p class="mt-1 text-right text-xs text-[#334068]" aria-live="off">
                <span data-char-count-for="pfg-disability-self-desc"><?= strlen($disSelfDesc) ?></span> / 1000 characters
              </p>
            </div>
          </div>
          <?php endif; ?>
        </div>
        <?php
        return (string)ob_get_clean();
    }
}

if (!function_exists('pfgRenderEscortSection')) {
    /**
     * Renders ONLY the Personal Assistant / Escort checkbox + conditional escort name input.
     * Communication, format, mobility, and sensory accommodation request blocks are intentionally omitted.
     */
    function pfgRenderEscortSection(array $state = []): string
    {
        $esc = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
        $escortAccompanying = !empty($state['escortAccompanying']);
        $escortName = (string)($state['escortName'] ?? '');

        ob_start();
        ?>
        <section
          aria-labelledby="pfg-escort-heading"
          data-escort-section="true"
          class="space-y-4 rounded-xl border-2 border-[#DCE5F7] bg-[#FAF9FF] p-5"
        >
          <div>
            <h3 id="pfg-escort-heading" class="text-base font-bold text-[#202D59]">
              Personal Assistant / Escort
            </h3>
            <p class="mt-1 text-xs leading-relaxed text-[#334068]">
              Let us know if a personal assistant or escort will accompany you at the festival.
            </p>
          </div>

          <label
            for="pfg-escort-accompanying"
            class="touch-target flex cursor-pointer items-start gap-3 rounded-lg border-2 border-[#DCE5F7] bg-white px-4 py-3 text-sm font-semibold text-[#202D59] hover:border-[#5B2A86]"
          >
            <input
              id="pfg-escort-accompanying"
              type="checkbox"
              name="escortAccompanying"
              value="1"
              <?= $escortAccompanying ? 'checked' : '' ?>
              class="mt-0.5 h-5 w-5 shrink-0 accent-[#5B2A86]"
            />
            <span>A personal assistant or an escort will accompany me at the festival</span>
          </label>

          <div id="pfg-escort-name-wrap" class="pl-1" <?= $escortAccompanying ? '' : 'hidden' ?>>
            <label for="pfg-escort-name" class="block text-sm font-semibold text-[#202D59]">
              Personal Assistant / Escort Full Name (optional)
            </label>
            <input
              id="pfg-escort-name"
              type="text"
              name="escortName"
              maxlength="150"
              value="<?= $esc($escortName) ?>"
              placeholder="Enter full name of accompanying assistant or escort"
              class="mt-1.5 w-full max-w-md rounded-lg border-2 border-[#DCE5F7] bg-white px-3.5 py-2.5 text-sm text-[#202D59] focus:border-[#5B2A86] focus:outline-none"
            />
          </div>
        </section>
        <?php
        return (string)ob_get_clean();
    }
}

if (!function_exists('pfgRenderSharedAccessibilitySection')) {
    /**
     * Backward-compatible wrapper rendering disability identification + escort section only.
     */
    function pfgRenderSharedAccessibilitySection(?PDO $pdo = null, array $state = [], string $categoryContext = 'ATTENDEE'): string
    {
        return pfgRenderDisabilityIdentificationSection($pdo, $state)
            . "\n"
            . pfgRenderEscortSection($state);
    }
}
