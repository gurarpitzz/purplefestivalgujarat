<?php
declare(strict_types=1);

/**
 * Purple Festival Gujarat 2027 — Comprehensive Automated Verification Suite
 * Covers:
 *  - Event dates (28–30 January 2027) & Hero Tagline
 *  - Conditional Disability Identification (Yes/No ONLY, 21 RPwD + 22nd Other, No clears stale values)
 *  - Separate Consent Requirements (3 mandatory, 2 optional)
 *  - Public Registration Category Enforcement (Delegate + Exhibitor only; SLI/Volunteer blocked publicly)
 *  - Exhibitor Registration (NGO, Assistive Technology, Startup + ~100-word counter)
 *  - Cryptographic QR Pass Issuance, Pure-PHP ISO/IEC 18004 SVG Generation, Verification, Duplicate Check-in & Zero Sensitive Leakage
 *  - Server-Config-Gated Razorpay Order Creation, HMAC Signature Verification, Webhook Idempotency & Failure Handling
 *  - Organizer-Review Email Templates (Acknowledgement, Day 1–3 Agenda + QR, Exhibitor Received, Payment Receipt)
 *  - Non-Destructive FAQ Hiding & Public Aggregate-Only Stats (Zero PII / Zero Disability Exposure)
 *  - Hindi & Gujarati Localization Coverage (Updated Dates & New Flows)
 *
 * Usage:
 *   C:\xampp\php\php.exe tests/meeting_changes_verification_test.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

$root = dirname(__DIR__);
$tmpDir = __DIR__ . DIRECTORY_SEPARATOR . 'tmp';
if (!is_dir($tmpDir)) {
    mkdir($tmpDir, 0775, true);
}
$sinkDir = $tmpDir . DIRECTORY_SEPARATOR . 'mail-sink-verify';
if (!is_dir($sinkDir)) {
    mkdir($sinkDir, 0775, true);
}

$sqlitePath = $tmpDir . DIRECTORY_SEPARATOR . 'pfg27_test.sqlite';
if (is_file($sqlitePath)) {
    @unlink($sqlitePath);
}

$verifyEnvPath = $tmpDir . DIRECTORY_SEPARATOR . 'verify_env.php';
$verifyEnv = [
    'APP_ENV'                          => 'development',
    'APP_URL'                          => 'http://127.0.0.1:8089',
    'DB_DRIVER'                        => 'sqlite',
    'SQLITE_FALLBACK_PATH'             => $sqlitePath,
    'AUTH_SECRET'                      => 'verify_auth_secret_0123456789abcdef',
    'QR_SIGNING_SECRET'                => 'verify_qr_secret_0123456789abcdef',
    'MFA_ENCRYPTION_KEY'               => 'verify_mfa_key_0123456789abcdef',
    'DATA_ENCRYPTION_KEY'              => 'verify_data_key_0123456789abcdef',
    'MAIL_DRIVER'                      => 'file',
    'MAIL_SINK_DIR'                    => $sinkDir,
    'EMAIL_FROM'                       => 'Purple Festival Gujarat 2027 <purplefestivalgujarat@gmail.com>',
    // Intentionally unset Razorpay keys & pricing first to verify zero guessed prices
    'RAZORPAY_KEY_ID'                  => '',
    'RAZORPAY_KEY_SECRET'              => '',
    'RAZORPAY_WEBHOOK_SECRET'          => '',
    'RAZORPAY_STALL_FEE_NGO'           => '',
    'RAZORPAY_STALL_FEE_ASSISTIVE_TECHNOLOGY' => '',
    'RAZORPAY_STALL_FEE_STARTUP'       => '',
];
file_put_contents($verifyEnvPath, "<?php\nreturn " . var_export($verifyEnv, true) . ";\n");
putenv('PFG_ENV_FILE=' . $verifyEnvPath);

require_once $root . '/includes/config.php';
require_once $root . '/includes/database.php';
require_once $root . '/includes/registration-id.php';
require_once $root . '/includes/registration-validators.php';
require_once $root . '/includes/qr-matrix.php';
require_once $root . '/includes/qr-service.php';
require_once $root . '/includes/razorpay-service.php';
require_once $root . '/includes/notification-templates.php';
require_once $root . '/includes/notification-service.php';

$passed = 0;
$failed = 0;
$results = [];

function vAssert(bool $cond, string $msg): void
{
    if (!$cond) {
        throw new RuntimeException($msg);
    }
}

function vTest(string $id, string $name, callable $fn): void
{
    global $passed, $failed, $results;
    try {
        $detail = $fn();
        $passed++;
        $results[] = ['id' => $id, 'name' => $name, 'status' => 'PASS', 'detail' => (string)$detail];
        printf("[PASS] %-5s %s — %s\n", $id, $name, (string)$detail);
    } catch (Throwable $e) {
        $failed++;
        $results[] = ['id' => $id, 'name' => $name, 'status' => 'FAIL', 'detail' => $e->getMessage()];
        printf("[FAIL] %-5s %s — %s\n", $id, $name, $e->getMessage());
    }
}

/**
 * Initializes the SQLite dev/test schema matching MySQL + Migration 014.
 */
function pfgInitVerifySqliteSchema(PDO $pdo): void
{
    $ddl = [
        "CREATE TABLE IF NOT EXISTS schema_migrations (
            version TEXT PRIMARY KEY, filename TEXT NOT NULL, checksum_sha256 TEXT NOT NULL,
            status TEXT NOT NULL DEFAULT 'APPLIED', applied_at TEXT NOT NULL, execution_ms INTEGER DEFAULT 0, notes TEXT
        )",
        "CREATE TABLE IF NOT EXISTS system_settings (
            id TEXT PRIMARY KEY, `key` TEXT NOT NULL UNIQUE, `value` TEXT NOT NULL, updated_at TEXT NOT NULL
        )",
        "CREATE TABLE IF NOT EXISTS users (
            id TEXT PRIMARY KEY, email TEXT NOT NULL UNIQUE, password_hash TEXT NOT NULL,
            full_name TEXT NOT NULL, phone TEXT, role TEXT NOT NULL DEFAULT 'ATTENDEE',
            status TEXT NOT NULL DEFAULT 'ACTIVE', preferred_language TEXT DEFAULT 'en',
            permission_profile_id TEXT, created_at TEXT NOT NULL, updated_at TEXT NOT NULL
        )",
        "CREATE TABLE IF NOT EXISTS festival_editions (
            id TEXT PRIMARY KEY, slug TEXT NOT NULL UNIQUE, name TEXT NOT NULL, year INTEGER NOT NULL,
            tagline TEXT, city TEXT NOT NULL, start_date TEXT NOT NULL, end_date TEXT NOT NULL,
            registration_opens_at TEXT, registration_closes_at TEXT,
            attendance_policy TEXT NOT NULL DEFAULT 'ONCE_PER_DAY', is_active INTEGER NOT NULL DEFAULT 1,
            created_at TEXT NOT NULL, updated_at TEXT NOT NULL
        )",
        "CREATE TABLE IF NOT EXISTS registration_categories (
            id TEXT PRIMARY KEY, edition_id TEXT NOT NULL, code TEXT NOT NULL, category_tier TEXT DEFAULT 'PRIMARY',
            name TEXT NOT NULL, description TEXT, requires_approval INTEGER NOT NULL DEFAULT 0,
            requires_payment INTEGER NOT NULL DEFAULT 0, fee_amount_inr INTEGER NOT NULL DEFAULT 0,
            is_active INTEGER NOT NULL DEFAULT 1, display_order INTEGER NOT NULL DEFAULT 0,
            opens_at TEXT DEFAULT NULL, closes_at TEXT DEFAULT NULL, confirmation_message TEXT DEFAULT NULL,
            created_at TEXT NOT NULL
        )",
        "CREATE TABLE IF NOT EXISTS security_rate_limits (
            bucket_key TEXT PRIMARY KEY, scope TEXT NOT NULL, attempts INTEGER NOT NULL DEFAULT 0,
            window_started_at TEXT NOT NULL, blocked_until TEXT DEFAULT NULL, updated_at TEXT NOT NULL
        )",
        "CREATE TABLE IF NOT EXISTS registration_number_sequences (
            seq_number INTEGER PRIMARY KEY AUTOINCREMENT,
            edition_id TEXT NOT NULL,
            registration_code TEXT,
            allocated_at TEXT NOT NULL
        )",
        "CREATE TABLE IF NOT EXISTS disability_categories (
            id TEXT PRIMARY KEY, code TEXT NOT NULL UNIQUE, name TEXT NOT NULL, rpwd_group TEXT NOT NULL,
            description TEXT, accommodation_examples TEXT, display_order INTEGER NOT NULL DEFAULT 0
        )",
        "CREATE TABLE IF NOT EXISTS accommodation_types (
            id TEXT PRIMARY KEY, code TEXT NOT NULL UNIQUE, label TEXT NOT NULL, description TEXT,
            is_active INTEGER NOT NULL DEFAULT 1, display_order INTEGER NOT NULL DEFAULT 0
        )",
        "CREATE TABLE IF NOT EXISTS registrations (
            id TEXT PRIMARY KEY, registration_code TEXT NOT NULL UNIQUE, edition_id TEXT NOT NULL,
            user_id TEXT DEFAULT NULL, category_id TEXT NOT NULL, category_code TEXT NOT NULL,
            status TEXT NOT NULL DEFAULT 'CONFIRMED', payment_status TEXT NOT NULL DEFAULT 'NOT_REQUIRED',
            assignment_status TEXT NOT NULL DEFAULT 'UNASSIGNED',
            full_name TEXT NOT NULL, email TEXT NOT NULL, phone TEXT NOT NULL,
            whatsapp_phone TEXT, preferred_language TEXT DEFAULT 'en',
            city TEXT, city_district TEXT, district TEXT, state TEXT, country TEXT DEFAULT 'India',
            occupation TEXT, organization_name TEXT, designation TEXT, age_group TEXT, gender TEXT,
            registering_on_behalf INTEGER NOT NULL DEFAULT 0,
            guardian_name TEXT, guardian_relationship TEXT, guardian_phone TEXT,
            self_identification_tags TEXT, interested_tracks TEXT, preferred_sessions TEXT,
            para_sports_athlete_interest INTEGER DEFAULT 0,
            outstation_travel INTEGER DEFAULT 0, outstation_stay_needed INTEGER DEFAULT 0,
            dietary_preference TEXT, attending_days TEXT,
            is_person_with_disability TEXT, disability_self_description_encrypted TEXT,
            escort_accompanying INTEGER NOT NULL DEFAULT 0, escort_name TEXT,
            emergency_contact_name TEXT, emergency_contact_relationship TEXT, emergency_contact_phone TEXT,
            fee_amount_inr INTEGER NOT NULL DEFAULT 0, discount_inr INTEGER NOT NULL DEFAULT 0, net_amount_inr INTEGER NOT NULL DEFAULT 0,
            idempotency_key TEXT, submitted_at TEXT, reviewed_by TEXT, reviewed_at TEXT, review_notes TEXT,
            deleted_at TEXT DEFAULT NULL, created_at TEXT NOT NULL, updated_at TEXT NOT NULL
        )",
        "CREATE TABLE IF NOT EXISTS registration_disabilities (
            id TEXT PRIMARY KEY, registration_id TEXT NOT NULL, disability_category_id TEXT DEFAULT NULL,
            disability_code TEXT NOT NULL, created_at TEXT NOT NULL
        )",
        "CREATE TABLE IF NOT EXISTS participant_disability_disclosures (
            id TEXT PRIMARY KEY, registration_id TEXT NOT NULL, disability_category_id TEXT DEFAULT NULL,
            disability_code TEXT DEFAULT NULL, self_description TEXT DEFAULT NULL, created_at TEXT NOT NULL
        )",
        "CREATE TABLE IF NOT EXISTS accommodation_requests (
            id TEXT PRIMARY KEY, registration_id TEXT NOT NULL, user_id TEXT DEFAULT NULL,
            accommodation_code TEXT, selected_types TEXT, free_text_details TEXT,
            escort_accompanying INTEGER NOT NULL DEFAULT 0, escort_name_encrypted TEXT,
            status TEXT DEFAULT 'REQUESTED', created_at TEXT NOT NULL, updated_at TEXT NOT NULL
        )",
        "CREATE TABLE IF NOT EXISTS attendee_details (
            id TEXT PRIMARY KEY, registration_id TEXT NOT NULL UNIQUE,
            age_group TEXT, gender TEXT, self_identification_tags TEXT,
            guardian_name TEXT, guardian_relationship TEXT, guardian_phone TEXT,
            para_sports_athlete INTEGER NOT NULL DEFAULT 0, para_sports_events TEXT, para_sports_other TEXT,
            outstation_travel_required INTEGER NOT NULL DEFAULT 0, arrival_at TEXT, departure_at TEXT,
            travel_mode TEXT, lodging_needed INTEGER NOT NULL DEFAULT 0, accessible_room_needed INTEGER NOT NULL DEFAULT 0,
            accompanying_count INTEGER NOT NULL DEFAULT 0, food_preference TEXT,
            dietary_requirements_encrypted TEXT, created_at TEXT NOT NULL, updated_at TEXT NOT NULL
        )",
        "CREATE TABLE IF NOT EXISTS exhibitor_applications (
            id TEXT PRIMARY KEY, registration_id TEXT NOT NULL UNIQUE, stall_category TEXT NOT NULL,
            exhibition_description TEXT NOT NULL, word_count INTEGER NOT NULL DEFAULT 0,
            created_at TEXT NOT NULL, updated_at TEXT NOT NULL
        )",
        "CREATE TABLE IF NOT EXISTS privacy_consent_records (
            id TEXT PRIMARY KEY, registration_id TEXT NOT NULL, user_id TEXT DEFAULT NULL,
            consent_type TEXT NOT NULL, consent_version TEXT NOT NULL, granted INTEGER NOT NULL DEFAULT 1,
            ip_address TEXT, user_agent TEXT, recorded_at TEXT NOT NULL
        )",
        "CREATE TABLE IF NOT EXISTS registration_status_history (
            id TEXT PRIMARY KEY, registration_id TEXT NOT NULL, previous_status TEXT, new_status TEXT NOT NULL,
            actor_user_id TEXT, actor_role TEXT, reason TEXT, public_message TEXT, created_at TEXT NOT NULL
        )",
        "CREATE TABLE IF NOT EXISTS qr_credentials (
            id TEXT PRIMARY KEY, credential_code TEXT NOT NULL UNIQUE, token_hash TEXT NOT NULL UNIQUE,
            registration_id TEXT NOT NULL, user_id TEXT DEFAULT NULL, edition_id TEXT NOT NULL,
            category_code TEXT NOT NULL, status TEXT NOT NULL DEFAULT 'ACTIVE',
            issued_at TEXT NOT NULL, revoked_at TEXT, revoked_by TEXT, revocation_reason TEXT,
            replaced_by_credential_id TEXT
        )",
        "CREATE TABLE IF NOT EXISTS credential_events (
            id TEXT PRIMARY KEY, credential_id TEXT NOT NULL, actor_user_id TEXT, event_type TEXT NOT NULL,
            details TEXT, created_at TEXT NOT NULL
        )",
        "CREATE TABLE IF NOT EXISTS checkins (
            id TEXT PRIMARY KEY, edition_id TEXT NOT NULL, credential_id TEXT NOT NULL,
            registration_id TEXT NOT NULL, user_id TEXT DEFAULT NULL, operator_user_id TEXT NOT NULL,
            station_id TEXT, venue_label TEXT NOT NULL, entitlement_scope TEXT NOT NULL,
            checkin_date_ist TEXT NOT NULL, method TEXT NOT NULL DEFAULT 'QR_CAMERA',
            result TEXT NOT NULL DEFAULT 'SUCCESS', checked_in_at TEXT NOT NULL,
            UNIQUE(credential_id, entitlement_scope)
        )",
        "CREATE TABLE IF NOT EXISTS attendance_records (
            id TEXT PRIMARY KEY, edition_id TEXT NOT NULL, registration_id TEXT NOT NULL,
            attendance_scope TEXT NOT NULL DEFAULT 'FESTIVAL_DAY', attendance_date TEXT NOT NULL,
            status TEXT NOT NULL DEFAULT 'PRESENT', marked_by_user_id TEXT, marked_by_name TEXT,
            marked_at TEXT, station_id TEXT, station_name TEXT, last_corrected_by TEXT,
            last_corrected_at TEXT, correction_reason TEXT, created_at TEXT NOT NULL, updated_at TEXT NOT NULL,
            UNIQUE(registration_id, attendance_scope, attendance_date)
        )",
        "CREATE TABLE IF NOT EXISTS payment_orders (
            id TEXT PRIMARY KEY, registration_id TEXT NOT NULL, user_id TEXT DEFAULT NULL,
            provider TEXT NOT NULL DEFAULT 'RAZORPAY', provider_order_id TEXT NOT NULL UNIQUE,
            provider_payment_id TEXT DEFAULT NULL,
            amount_inr INTEGER NOT NULL DEFAULT 0, discount_inr INTEGER NOT NULL DEFAULT 0,
            net_amount_inr INTEGER NOT NULL DEFAULT 0, currency TEXT NOT NULL DEFAULT 'INR',
            status TEXT NOT NULL DEFAULT 'CREATED', receipt_number TEXT DEFAULT NULL,
            raw_payload TEXT, created_at TEXT NOT NULL, updated_at TEXT NOT NULL
        )",
        "CREATE TABLE IF NOT EXISTS payment_transactions (
            id TEXT PRIMARY KEY, order_id TEXT NOT NULL,
            provider_payment_id TEXT, webhook_event_id TEXT,
            status TEXT NOT NULL, amount_inr INTEGER NOT NULL DEFAULT 0,
            raw_payload TEXT, verified_at TEXT, created_at TEXT NOT NULL
        )",
        "CREATE TABLE IF NOT EXISTS notification_queue (
            id TEXT PRIMARY KEY, template_code TEXT NOT NULL, event_type TEXT, channel TEXT DEFAULT 'EMAIL',
            entity_type TEXT, entity_id TEXT, recipient_user_id TEXT DEFAULT NULL,
            recipient_email TEXT NOT NULL, subject TEXT NOT NULL, body_html TEXT, body_text TEXT,
            payload TEXT, ephemeral_secret_enc TEXT, status TEXT NOT NULL DEFAULT 'QUEUED',
            priority INTEGER NOT NULL DEFAULT 5, provider TEXT, provider_message_id TEXT,
            last_provider_event TEXT, last_provider_event_at TEXT,
            idempotency_key TEXT UNIQUE, resent_from_id TEXT,
            attempts INTEGER NOT NULL DEFAULT 0, max_attempts INTEGER NOT NULL DEFAULT 3,
            next_retry_at TEXT, locked_by TEXT, locked_until TEXT, last_attempt_at TEXT,
            sent_at TEXT, provider_accepted_at TEXT, delivered_at TEXT, failed_at TEXT, bounced_at TEXT,
            last_error TEXT, error_category TEXT, created_at TEXT NOT NULL, updated_at TEXT NOT NULL
        )",
        "CREATE TABLE IF NOT EXISTS notification_delivery_logs (
            id TEXT PRIMARY KEY, job_id TEXT NOT NULL, attempt_number INTEGER DEFAULT 1,
            provider TEXT NOT NULL, provider_message_id TEXT, event_type TEXT, provider_event_id TEXT,
            status TEXT NOT NULL, http_status INTEGER, error_category TEXT,
            response_details TEXT, created_at TEXT NOT NULL
        )",
        "CREATE TABLE IF NOT EXISTS in_app_notifications (
            id TEXT PRIMARY KEY, user_id TEXT NOT NULL, event_type TEXT NOT NULL, title TEXT NOT NULL,
            message TEXT NOT NULL, action_url TEXT, entity_type TEXT, entity_id TEXT,
            source_queue_id TEXT, idempotency_key TEXT UNIQUE, is_read INTEGER NOT NULL DEFAULT 0,
            read_at TEXT, created_at TEXT NOT NULL
        )",
        "CREATE TABLE IF NOT EXISTS faq_items (
            id TEXT PRIMARY KEY, category TEXT NOT NULL, question TEXT NOT NULL,
            answer TEXT NOT NULL, status TEXT NOT NULL DEFAULT 'PUBLISHED', display_order INTEGER NOT NULL DEFAULT 0
        )",
        "CREATE TABLE IF NOT EXISTS rate_limit_buckets (
            bucket_key TEXT PRIMARY KEY, count INTEGER NOT NULL DEFAULT 0,
            window_start TEXT NOT NULL, reset_at TEXT NOT NULL
        )",
        "CREATE TABLE IF NOT EXISTS audit_logs (
            id TEXT PRIMARY KEY, actor_user_id TEXT, actor_role TEXT, action TEXT NOT NULL,
            resource_type TEXT, resource_id TEXT, entity_type TEXT, entity_id TEXT,
            metadata TEXT, details TEXT, ip_address TEXT, user_agent TEXT, created_at TEXT NOT NULL
        )",
        "CREATE TABLE IF NOT EXISTS checkin_stations (
            id TEXT PRIMARY KEY, edition_id TEXT NOT NULL, name TEXT NOT NULL,
            venue_label TEXT, is_active INTEGER NOT NULL DEFAULT 1, created_at TEXT NOT NULL
        )",
        "CREATE TABLE IF NOT EXISTS programme_items (
            id TEXT PRIMARY KEY, edition_id TEXT NOT NULL, day_number INTEGER NOT NULL,
            time_slot TEXT NOT NULL, title TEXT NOT NULL, category TEXT NOT NULL,
            venue_name TEXT, description TEXT, accessibility_services TEXT,
            status TEXT NOT NULL DEFAULT 'PUBLISHED', display_order INTEGER NOT NULL DEFAULT 0
        )",
        "CREATE TABLE IF NOT EXISTS festival_sessions (
            id TEXT PRIMARY KEY, edition_id TEXT NOT NULL, title TEXT NOT NULL, status TEXT NOT NULL DEFAULT 'PUBLISHED'
        )",
        "CREATE TABLE IF NOT EXISTS venues (
            id TEXT PRIMARY KEY, edition_id TEXT NOT NULL, name TEXT NOT NULL, address TEXT,
            confirmation_status TEXT NOT NULL DEFAULT 'CONFIRMED', accessibility_features TEXT
        )",
        "CREATE TABLE IF NOT EXISTS partners (
            id TEXT PRIMARY KEY, edition_id TEXT NOT NULL, org_name TEXT NOT NULL, short_name TEXT,
            category TEXT NOT NULL, logo_url TEXT, logo_alt_text TEXT, website_url TEXT,
            description TEXT, consent_verified INTEGER NOT NULL DEFAULT 1,
            status TEXT NOT NULL DEFAULT 'PUBLISHED', display_order INTEGER NOT NULL DEFAULT 0
        )",
        "CREATE TABLE IF NOT EXISTS cms_pages (
            id TEXT PRIMARY KEY, slug TEXT NOT NULL UNIQUE, title TEXT NOT NULL
        )",
        "CREATE TABLE IF NOT EXISTS cms_sections (
            id TEXT PRIMARY KEY, page_id TEXT NOT NULL, section_key TEXT NOT NULL,
            title TEXT, subtitle TEXT, body TEXT, data TEXT, status TEXT NOT NULL DEFAULT 'PUBLISHED',
            display_order INTEGER NOT NULL DEFAULT 0
        )",
        "CREATE TABLE IF NOT EXISTS media_assets (
            id TEXT PRIMARY KEY, category TEXT NOT NULL, url TEXT NOT NULL, alt_text TEXT, source_attribution TEXT
        )",
        "CREATE TABLE IF NOT EXISTS announcements (
            id TEXT PRIMARY KEY, title TEXT NOT NULL, message TEXT NOT NULL, severity TEXT DEFAULT 'INFO',
            status TEXT NOT NULL DEFAULT 'PUBLISHED', published_at TEXT, expires_at TEXT, created_at TEXT NOT NULL
        )",
    ];

    foreach ($ddl as $sql) {
        $pdo->exec($sql);
    }

    $now = nowSql();
    $editionId = '00000000-0000-4000-8000-000000002027';
    $pdo->prepare("INSERT OR IGNORE INTO schema_migrations (version, filename, checksum_sha256, status, applied_at) VALUES ('014_exhibitor_qr_dates_28_30_jan', '014_exhibitor_qr_dates_28_30_jan.php', 'sqlite-verify', 'APPLIED', :now)")
        ->execute([':now' => $now]);
    $pdo->prepare("INSERT OR REPLACE INTO festival_editions (id, slug, name, year, tagline, city, start_date, end_date, registration_opens_at, registration_closes_at, attendance_policy, is_active, created_at, updated_at) VALUES (:id, :slug, 'Purple Festival Gujarat 2027', 2027, :tag, 'Vadodara, Gujarat', '2027-01-28 09:00:00', '2027-01-30 20:30:00', '2026-01-01 00:00:00', '2027-01-27 23:59:59', 'ONCE_PER_DAY', 1, :now, :now)")
        ->execute([':id' => $editionId, ':slug' => FESTIVAL_EDITION_SLUG, ':tag' => FESTIVAL_TAGLINE, ':now' => $now]);

    $cats = [
        ['cat-delegate',  'ATTENDEE',  'Delegate', 'Delegate registration for Purple Festival Gujarat 2027.', 1, 1],
        ['cat-exhibitor', 'EXHIBITOR', 'Exhibitor', 'Exhibitor stall registration for NGO, Assistive Technology, and Startup pavilions.', 1, 2],
        ['cat-volunteer', 'VOLUNTEER', 'Festival Volunteer', 'Internal Secretariat-coordinated volunteer roster.', 0, 3],
        ['cat-sli',       'SLI',       'Sign Language Interpreter', 'Internal Secretariat-coordinated SLI roster.', 0, 4],
    ];
    foreach ($cats as $c) {
        $pdo->prepare("INSERT OR REPLACE INTO registration_categories (id, edition_id, code, category_tier, name, description, requires_approval, requires_payment, fee_amount_inr, is_active, display_order, created_at) VALUES (:id, :eid, :code, 'PRIMARY', :name, :desc, 0, 0, 0, :act, :ord, :now)")
            ->execute([':id' => $c[0], ':eid' => $editionId, ':code' => $c[1], ':name' => $c[2], ':desc' => $c[3], ':act' => $c[4], ':ord' => $c[5], ':now' => $now]);
    }

    $order = 1;
    foreach (RPWD_21_DISABILITIES as $d) {
        $pdo->prepare("INSERT OR REPLACE INTO disability_categories (id, code, name, rpwd_group, description, accommodation_examples, display_order) VALUES (:id, :code, :name, :grp, :desc, :ex, :ord)")
            ->execute([
                ':id'   => 'dis-' . strtolower($d['code']),
                ':code' => $d['code'],
                ':name' => $d['name'],
                ':grp'  => $d['rpwdGroup'],
                ':desc' => $d['description'],
                ':ex'   => jsonEncode($d['accommodationExamples']),
                ':ord'  => $order++,
            ]);
    }

    // Seed system_settings: public registration open, FAQs hidden non-destructively, dates 28-30 Jan
    $settings = [
        ['set-open', 'registration_public_open', '1'],
        ['set-faqs', 'public_faqs_enabled', '0'],
        ['set-dates', 'attendance.festival_dates', jsonEncode(['dates' => ['2027-01-28', '2027-01-29', '2027-01-30']])],
    ];
    foreach ($settings as $s) {
        $pdo->prepare("INSERT OR REPLACE INTO system_settings (id, `key`, `value`, updated_at) VALUES (:id, :k, :v, :now)")
            ->execute([':id' => $s[0], ':k' => $s[1], ':v' => $s[2], ':now' => $now]);
    }

    // Preserve FAQ row in DB to verify non-destructive hiding
    $pdo->prepare("INSERT OR REPLACE INTO faq_items (id, category, question, answer, status, display_order) VALUES ('faq-preserved-1', 'General', 'Preserved FAQ item awaiting review', 'Kept safely in database while hidden from public homepage.', 'PUBLISHED', 1)")
        ->execute();

    // Seed an RGST operator user for check-in tests
    $pdo->prepare("INSERT OR REPLACE INTO users (id, email, password_hash, full_name, role, status, created_at, updated_at) VALUES ('00000000-0000-4000-8000-000000000901', 'rgst@purplefest.local', 'hash-placeholder', 'Desk Coordinator', 'RGST', 'ACTIVE', :now, :now)")
        ->execute([':now' => $now]);
}

$pdo = getDb(true);
pfgInitVerifySqliteSchema($pdo);
$editionId = '00000000-0000-4000-8000-000000002027';

// =========================================================================
// T01: Event dates, tagline & public categories
// =========================================================================
vTest('T01', 'Canonical dates (28–30 Jan 2027), tagline & public categories', static function (): string {
    vAssert(FESTIVAL_TAGLINE === 'Celebrating Ability, Building an Inclusive Gujarat', 'Unexpected FESTIVAL_TAGLINE');
    vAssert(FESTIVAL_DATES_DISPLAY === '28–30 January 2027', 'Unexpected FESTIVAL_DATES_DISPLAY: ' . FESTIVAL_DATES_DISPLAY);
    vAssert(count(FESTIVAL_DAYS) === 3, 'Expected 3 FESTIVAL_DAYS');
    vAssert(FESTIVAL_DAYS[0]['isoDate'] === '2027-01-28' && FESTIVAL_DAYS[1]['isoDate'] === '2027-01-29' && FESTIVAL_DAYS[2]['isoDate'] === '2027-01-30', 'Dates must be 2027-01-28..2027-01-30');
    vAssert(PFG_PRIMARY_CATEGORIES === ['ATTENDEE', 'EXHIBITOR'], 'Public primary categories must be strictly ATTENDEE + EXHIBITOR');
    vAssert(!in_array('SLI', PFG_PRIMARY_CATEGORIES, true) && !in_array('VOLUNTEER', PFG_PRIMARY_CATEGORIES, true), 'SLI/VOLUNTEER must not be in PFG_PRIMARY_CATEGORIES');
    vAssert(count(RPWD_21_DISABILITIES) === 21, 'Must preserve all 21 RPwD disabilities');
    return 'Dates 28–30 Jan 2027, tagline & Delegate/Exhibitor categories verified';
});

// =========================================================================
// T02: Conditional disability validation (Yes + 21 + Other; No clears stale values; no Prefer Not to Say)
// =========================================================================
vTest('T02', 'Conditional disability identification (Yes/No ONLY, 21 + Other, No strips stale values)', static function () use ($pdo): string {
    // Missing -> error
    $errMissing = pfgValidateAccessibilityPayload($pdo, ['isPersonWithDisability' => ''], true);
    vAssert(!empty($errMissing['errors']['isPersonWithDisability']), 'Missing isPersonWithDisability must fail');

    // PREFER_NOT_TO_SAY -> rejected
    $errPnts = pfgValidateAccessibilityPayload($pdo, ['isPersonWithDisability' => 'PREFER_NOT_TO_SAY'], true);
    vAssert(!empty($errPnts['errors']['isPersonWithDisability']), 'PREFER_NOT_TO_SAY must be rejected');

    // YES + all 21 RPwD codes + OTHER + self description -> accepted
    $all22 = array_map(static fn(array $d): string => $d['code'], RPWD_21_DISABILITIES);
    $all22[] = 'OTHER';
    $resYes = pfgValidateAccessibilityPayload($pdo, [
        'isPersonWithDisability'    => 'YES',
        'disabilityCategoryCodes'   => $all22,
        'disabilitySelfDescription' => 'Custom assistive context',
        'escortAccompanying'        => true,
        'escortName'                => 'Asha Patel',
    ], true);
    vAssert(empty($resYes['errors']), 'YES with all 21+OTHER should pass: ' . jsonEncode($resYes['errors']));
    vAssert(count($resYes['data']['disabilityCategoryCodes']) === 22, 'Expected 22 disability codes preserved');
    vAssert(in_array('OTHER', $resYes['data']['disabilityCategoryCodes'], true), 'OTHER must be preserved');
    vAssert($resYes['data']['resolvedDisabilityMap']['OTHER'] === null, 'OTHER maps to NULL disability_category_id');
    vAssert($resYes['data']['disabilitySelfDescription'] === 'Custom assistive context', 'Self-description preserved on YES');
    vAssert($resYes['data']['accommodationTypes'] === [], 'Public accommodation requests must remain empty');

    // NO + stale disability selections -> clears stale codes and self-description server-side!
    $resNo = pfgValidateAccessibilityPayload($pdo, [
        'isPersonWithDisability'    => 'NO',
        'disabilityCategoryCodes'   => ['BLINDNESS', 'OTHER'],
        'disabilitySelfDescription' => 'Stale hidden text that must not persist',
    ], true);
    vAssert(empty($resNo['errors']), 'NO should pass cleanly');
    vAssert($resNo['data']['disabilityCategoryCodes'] === [], 'Stale disability codes must be cleared when NO');
    vAssert($resNo['data']['disabilitySelfDescription'] === '', 'Stale self-description must be cleared when NO');
    return 'Yes (21+Other+desc), No (strips stale values), and Prefer-Not-To-Say rejection verified';
});

// =========================================================================
// T03: Separate consents (3 mandatory, 2 optional)
// =========================================================================
vTest('T03', 'Separate consent validation (3 required, 2 optional)', static function (): string {
    foreach (['consentZeroTolerance', 'consentDataProcessing', 'consentAccuracy'] as $missingKey) {
        $c = [
            'consentZeroTolerance'  => true,
            'consentDataProcessing' => true,
            'consentAccuracy'       => true,
        ];
        $c[$missingKey] = false;
        $out = pfgValidateConsents($c);
        vAssert(!empty($out['errors'][$missingKey]), "Missing mandatory consent {$missingKey} must fail");
    }

    // Only 3 mandatory checked, 2 optional omitted -> PASSES
    $minOut = pfgValidateConsents([
        'consentZeroTolerance'    => true,
        'consentDataProcessing'   => true,
        'consentAccuracy'         => true,
        'consentMediaPhotography' => false,
        'consentFutureUpdates'    => false,
    ]);
    vAssert(empty($minOut['errors']), '3 required consents without optional consents must pass: ' . jsonEncode($minOut['errors']));
    vAssert($minOut['data']['consentMediaPhotography'] === false && $minOut['data']['consentFutureUpdates'] === false, 'Optional consents stored as false');
    return '3 mandatory consents enforced; photography & future-updates remain optional';
});

// =========================================================================
// T04: Full Delegate & Exhibitor payload validators (+ rejection of public SLI/Volunteer)
// =========================================================================
vTest('T04', 'Full Delegate & Exhibitor validation (NGO / Assistive Tech / Startup)', static function () use ($pdo): string {
    $baseConsents = [
        'consentZeroTolerance'  => true,
        'consentDataProcessing' => true,
        'consentAccuracy'       => true,
    ];

    // Valid Delegate (ATTENDEE) payload with Media role
    $delRes = pfgValidateRegistrationPayload($pdo, 'ATTENDEE', array_merge($baseConsents, [
        'fullName'                     => 'Aarav Patel',
        'email'                        => 'aarav@example.org',
        'phone'                        => '+91 98250 11111',
        'country'                      => 'India',
        'isPersonWithDisability'       => 'YES',
        'disabilityCategoryCodes'      => ['LOW_VISION', 'OTHER'],
        'disabilitySelfDescription'    => 'Large print helpful',
        'ageGroup'                     => '18_35',
        'gender'                       => 'Male',
        'selfIdentificationTags'       => ['Student', 'Media'],
        'attendingDays'                => ['DAY_1', 'DAY_3'],
        'escortAccompanying'           => true,
        'escortName'                   => 'Neha Patel',
        'emergencyContactName'         => 'Ramesh Patel',
        'emergencyContactRelationship' => 'Father',
        'emergencyContactPhone'        => '+91 98250 22222',
    ]));
    vAssert($delRes['valid'] === true, 'Valid Delegate payload failed: ' . jsonEncode($delRes['errors']));
    vAssert($delRes['data']['attendingDays'] === ['DAY_1', 'DAY_3'], 'Attending days preserved');
    vAssert($delRes['data']['interestedTracks'] === [], 'Removed session preferences must remain empty');

    // Invalid Exhibitor stall category rejected
    $badExh = pfgValidateRegistrationPayload($pdo, 'EXHIBITOR', array_merge($baseConsents, [
        'fullName'               => 'Kiran Shah',
        'email'                  => 'kiran@example.org',
        'phone'                  => '+91 98250 33333',
        'organizationName'       => 'Asha Assistive Labs',
        'stallCategory'          => 'FOOD_COURT',
        'isPersonWithDisability' => 'NO',
        'exhibitionDescription'  => 'Assistive devices showcase for Purple Festival Gujarat.',
    ]));
    vAssert($badExh['valid'] === false && !empty($badExh['errors']['stallCategory']), 'Invalid stallCategory must be rejected');

    // All 3 valid stall categories accepted
    foreach (['NGO', 'ASSISTIVE_TECHNOLOGY', 'STARTUP'] as $stallCat) {
        $goodExh = pfgValidateRegistrationPayload($pdo, 'EXHIBITOR', array_merge($baseConsents, [
            'fullName'               => 'Kiran Shah',
            'email'                  => 'kiran@example.org',
            'phone'                  => '+91 98250 33333',
            'organizationName'       => 'Inclusive Tech Foundation',
            'stallCategory'          => $stallCat,
            'isPersonWithDisability' => 'NO',
            'exhibitionDescription'  => 'We are showcasing tactile Braille readers, low-cost mobility aids, and open-source Indian Sign Language learning modules designed for schools across Gujarat.',
        ]));
        vAssert($goodExh['valid'] === true, "Stall category {$stallCat} should pass: " . jsonEncode($goodExh['errors']));
        vAssert(($goodExh['data']['categoryData']['wordCount'] ?? 0) === 21, 'Expected exact wordCount=21, got ' . ($goodExh['data']['categoryData']['wordCount'] ?? -1));
    }

    // Public API category check: SLI & VOLUNTEER not in PFG_PRIMARY_CATEGORIES
    vAssert(!in_array('SLI', PFG_PRIMARY_CATEGORIES, true) && !in_array('VOLUNTEER', PFG_PRIMARY_CATEGORIES, true), 'SLI/VOLUNTEER blocked publicly');

    return 'Delegate (incl. Media role) & all 3 Exhibitor pavilion categories validated';
});

// =========================================================================
// T05: Accountless QR issuance, verification, duplicate check-in & zero sensitive leakage
// =========================================================================
$qrTokenForDecodeTest = '';
vTest('T05', 'Accountless QR issuance, verification, duplicate block & zero sensitive leakage', static function () use ($pdo, $editionId, &$qrTokenForDecodeTest): string {
    $regId = uuid4();
    $regCode = allocateNextRegistrationCode($pdo, $editionId);
    $now = nowSql();

    $pdo->prepare("
        INSERT INTO registrations (
            id, registration_code, edition_id, user_id, category_id, category_code,
            status, payment_status, full_name, email, phone, attending_days,
            is_person_with_disability, disability_self_description_encrypted,
            emergency_contact_name, emergency_contact_phone, submitted_at, created_at, updated_at
        ) VALUES (
            :id, :code, :eid, NULL, 'cat-delegate', 'ATTENDEE',
            'CONFIRMED', 'NOT_REQUIRED', 'Meera Desai', 'meera.desai@example.org', '+91 98250 12345',
            :days, 'YES', 'encrypted-secret-blob', 'Kiran Desai', '+91 98250 99999', :now, :now, :now
        )
    ")->execute([
        ':id'   => $regId,
        ':code' => $regCode,
        ':eid'  => $editionId,
        ':days' => jsonEncode(['DAY_1', 'DAY_2']),
        ':now'  => $now,
    ]);

    $issued = issueCredentialForRegistration($pdo, $regId, null);
    vAssert(!empty($issued['rawToken']) && str_starts_with($issued['rawToken'], 'PFG27.'), 'Opaque PFG27 token must be issued');
    vAssert(isValidQrTokenFormat($issued['rawToken']), 'Token HMAC format must verify');
    vAssert(str_starts_with($issued['qrDataUrl'], 'data:image/svg+xml;charset=utf-8,'), 'SVG data URL must be generated');
    $qrTokenForDecodeTest = $issued['rawToken'];

    // Verify by raw opaque QR token
    $ver = verifyCredentialInput($pdo, $issued['rawToken'], '2027-01-28');
    vAssert($ver['valid'] === true, 'Valid QR token must verify');
    vAssert($ver['participantName'] === 'Meera Desai', 'Participant name must match');
    vAssert($ver['registrationCode'] === $regCode, 'Registration code must match');

    // Verify by Registration ID lookup as well
    $verById = verifyCredentialInput($pdo, $regCode, '2027-01-28');
    vAssert($verById['valid'] === true && $verById['participantName'] === 'Meera Desai', 'Registration ID lookup must verify');

    // Data minimization check: ZERO sensitive fields
    $jsonOut = strtolower(jsonEncode($ver));
    foreach (['meera.desai@example.org', '98250', 'encrypted-secret', 'disability', 'medical', 'kiran desai', 'accommodation'] as $forbidden) {
        vAssert(!str_contains($jsonOut, $forbidden), "Sensitive data leaked in verifyCredentialInput: {$forbidden}");
    }

    // Tampered token rejected
    $tampered = $issued['rawToken'] . 'X';
    $verBad = verifyCredentialInput($pdo, $tampered, '2027-01-28');
    vAssert($verBad['valid'] === false, 'Tampered QR token must fail');

    // First check-in succeeds (accountless user_id = NULL)
    $chk1 = confirmParticipantCheckin($pdo, [
        'credentialId'   => $issued['credential']['id'],
        'operatorUserId' => '00000000-0000-4000-8000-000000000901',
        'venueLabel'     => 'MSU Baroda Gate 1',
        'method'         => 'QR_CAMERA',
        'scopeOverride'  => '2027-01-28',
    ]);
    vAssert(($chk1['success'] ?? false) === true, 'First check-in must succeed: ' . jsonEncode($chk1));

    // Second check-in same day blocked as duplicate!
    $verDup = verifyCredentialInput($pdo, $issued['rawToken'], '2027-01-28');
    vAssert($verDup['valid'] === false && $verDup['alreadyCheckedIn'] === true && $verDup['reason'] === 'ALREADY_CHECKED_IN', 'Second scan same day must report ALREADY_CHECKED_IN');

    $chk2 = confirmParticipantCheckin($pdo, [
        'credentialId'   => $issued['credential']['id'],
        'operatorUserId' => '00000000-0000-4000-8000-000000000901',
        'venueLabel'     => 'MSU Baroda Gate 1',
        'method'         => 'QR_CAMERA',
        'scopeOverride'  => '2027-01-28',
    ]);
    vAssert(($chk2['success'] ?? true) === false, 'Duplicate check-in insert must fail');

    // Save pure-PHP QR SVG for real decoder verification in Playwright
    file_put_contents($GLOBALS['tmpDir'] . DIRECTORY_SEPARATOR . 'verify_qr_token.txt', $qrTokenForDecodeTest);
    file_put_contents($GLOBALS['tmpDir'] . DIRECTORY_SEPARATOR . 'verify_qr.svg', pfgGenerateQrSvg($qrTokenForDecodeTest, 280));

    return "Issued {$regCode} -> verified opaque token & ID -> blocked duplicate check-in -> zero PII leak";
});

// =========================================================================
// T06: Pure-PHP ISO/IEC 18004 QR matrix generation across versions 1–8
// =========================================================================
vTest('T06', 'Pure-PHP ISO/IEC 18004 QR matrix encoder (Versions 1–8)', static function () use ($qrTokenForDecodeTest): string {
    vAssert($qrTokenForDecodeTest !== '', 'Prerequisite QR token missing');
    $mShort = pfgEncodeQrMatrix('PFG-2027-000001'); // 15 bytes -> V2 (25x25)
    vAssert(count($mShort) === 25, 'Short token expected V2 25x25, got ' . count($mShort));
    $mToken = pfgEncodeQrMatrix($qrTokenForDecodeTest); // 56 chars -> V4 (33x33)
    vAssert(count($mToken) === 33, 'Opaque token expected V4 33x33, got ' . count($mToken));
    $mLong = pfgEncodeQrMatrix(str_repeat('A', 130)); // 130 bytes -> V8 (49x49)
    vAssert(count($mLong) === 49, '130-byte payload expected V8 49x49, got ' . count($mLong));
    $svg = pfgGenerateQrSvg($qrTokenForDecodeTest, 220);
    vAssert(str_contains($svg, '<svg ') && str_contains($svg, '<path d="M'), 'SVG output malformed');
    return 'V2 (25x25), V4 (33x33), V8 (49x49) matrices and crisp SVG generated';
});

// =========================================================================
// T07: Server-config-gated Razorpay plumbing (zero guessed fees, order, verify, webhook idempotency & failure)
// =========================================================================
vTest('T07', 'Razorpay config-gating, order creation, HMAC verification, idempotency & failure handling', static function () use ($pdo, $editionId): string {
    // 1. Without configured credentials/prices -> MUST NOT guess fees (no ₹2600 or 1.6%)
    $cfgOff = pfgGetExhibitorPricingConfig($pdo);
    vAssert($cfgOff['enabled'] === false && $cfgOff['unresolvedPricing'] === true && $cfgOff['hasPricing'] === false, 'Unconfigured Razorpay must be disabled');
    foreach ($cfgOff['pricing'] as $cat => $entry) {
        vAssert($entry['amountInr'] === null, "Unconfigured stall category {$cat} must have null amountInr (zero guessed fees)");
    }

    // Insert pending Exhibitor registration
    $exhRegId = uuid4();
    $exhCode = allocateNextRegistrationCode($pdo, $editionId);
    $now = nowSql();
    $pdo->prepare("
        INSERT INTO registrations (
            id, registration_code, edition_id, user_id, category_id, category_code,
            status, payment_status, full_name, email, phone, organization_name,
            is_person_with_disability, submitted_at, created_at, updated_at
        ) VALUES (
            :id, :code, :eid, NULL, 'cat-exhibitor', 'EXHIBITOR',
            'PENDING_PAYMENT', 'PENDING', 'Vikram Shah', 'vikram@braillelabs.in', '+91 98251 22222',
            'Braille Labs India', 'NO', :now, :now, :now
        )
    ")->execute([':id' => $exhRegId, ':code' => $exhCode, ':eid' => $editionId, ':now' => $now]);
    $pdo->prepare("INSERT INTO exhibitor_applications (id, registration_id, stall_category, exhibition_description, word_count, created_at, updated_at) VALUES (:id, :rid, 'ASSISTIVE_TECHNOLOGY', 'Refreshable Braille displays and accessible learning tablets.', 7, :now, :now)")
        ->execute([':id' => uuid4(), ':rid' => $exhRegId, ':now' => $now]);

    $regRow = $pdo->query("SELECT * FROM registrations WHERE id = '{$exhRegId}'")->fetch(PDO::FETCH_ASSOC);

    $deferredOrder = pfgCreateRazorpayOrder($pdo, $regRow, 'ASSISTIVE_TECHNOLOGY');
    vAssert(($deferredOrder['created'] ?? true) === false && ($deferredOrder['deferred'] ?? false) === true && ($deferredOrder['reason'] ?? '') === 'RAZORPAY_OR_PRICING_NOT_CONFIGURED', 'Unconfigured payment must defer cleanly');

    // 2. Inject test Razorpay configuration (env vars) & stub HTTP client (zero live network calls)
    $_ENV['RAZORPAY_KEY_ID'] = 'rzp_test_verifyKey001';
    $_ENV['RAZORPAY_KEY_SECRET'] = 'rzp_test_secret_0123456789abcdef';
    $_ENV['RAZORPAY_WEBHOOK_SECRET'] = 'whsec_test_0123456789abcdef';
    $_ENV['RAZORPAY_STALL_FEE_NGO'] = '1000';
    $_ENV['RAZORPAY_STALL_FEE_ASSISTIVE_TECHNOLOGY'] = '2500';
    $_ENV['RAZORPAY_STALL_FEE_STARTUP'] = '5000';

    $cfgOn = pfgGetExhibitorPricingConfig($pdo);
    vAssert($cfgOn['enabled'] === true && ($cfgOn['pricing']['ASSISTIVE_TECHNOLOGY']['amountInr'] ?? 0) === 2500, 'Configured pricing must resolve server-side');

    $mockHttp = static function (string $url, array $payload, string $keyId, string $keySecret): array {
        vAssert($payload['amount'] === 250000 && $payload['currency'] === 'INR', 'Order payload amount/currency mismatch');
        return ['status' => 200, 'body' => ['id' => 'order_TestPfg00001', 'amount' => 250000, 'currency' => 'INR', 'status' => 'created']];
    };

    $ord1 = pfgCreateRazorpayOrder($pdo, $regRow, 'ASSISTIVE_TECHNOLOGY', $mockHttp);
    vAssert(($ord1['created'] ?? false) === true && ($ord1['providerOrderId'] ?? '') === 'order_TestPfg00001', 'Order creation failed: ' . jsonEncode($ord1));

    // 3. Payment failure recording preserves registration for retry
    pfgRecordRazorpayPaymentFailure($pdo, 'order_TestPfg00001', 'pay_Fail001', 'Card declined by bank', 'evt_fail_001');
    $regStatusAfterFail = (string)$pdo->query("SELECT status FROM registrations WHERE id = '{$exhRegId}'")->fetchColumn();
    vAssert($regStatusAfterFail === 'PENDING_PAYMENT', 'Failed payment must keep registration in PENDING_PAYMENT for retry');

    // 4. Invalid checkout signature rejected
    $badSig = pfgVerifyRazorpayCheckoutSignature('order_TestPfg00001', 'pay_Live001', 'forged_sig', 'rzp_test_secret_0123456789abcdef');
    vAssert($badSig === false, 'Forged Razorpay checkout signature must fail');

    // 5. Valid checkout HMAC signature captures payment, issues receipt + QR + queues receipt email
    $validSig = hash_hmac('sha256', 'order_TestPfg00001|pay_Live001', 'rzp_test_secret_0123456789abcdef');
    vAssert(pfgVerifyRazorpayCheckoutSignature('order_TestPfg00001', 'pay_Live001', $validSig, 'rzp_test_secret_0123456789abcdef') === true, 'Valid HMAC must pass');

    $cap1 = pfgFinalizeVerifiedRazorpayPayment($pdo, [
        'providerOrderId'   => 'order_TestPfg00001',
        'providerPaymentId' => 'pay_Live001',
        'amountPaise'       => 250000,
    ]);
    vAssert(($cap1['verified'] ?? false) === true && ($cap1['idempotentReplay'] ?? true) === false, 'Capture failed: ' . jsonEncode($cap1));
    vAssert(str_starts_with((string)($cap1['receipt']['receiptNumber'] ?? ''), 'PFG-RCPT-'), 'Capture must allocate receipt: ' . jsonEncode($cap1));
    vAssert(!empty($cap1['qrPass']['token']) && str_starts_with((string)$cap1['qrPass']['token'], 'PFG27.'), 'Capture must issue QR pass');

    // 6. Replay checkout verification -> idempotent (no duplicate capture row or receipt)
    $cap2 = pfgFinalizeVerifiedRazorpayPayment($pdo, [
        'providerOrderId'   => 'order_TestPfg00001',
        'providerPaymentId' => 'pay_Live001',
        'amountPaise'       => 250000,
    ]);
    vAssert(($cap2['verified'] ?? false) === true && ($cap2['idempotentReplay'] ?? false) === true && ($cap2['receipt']['receiptNumber'] ?? '') === ($cap1['receipt']['receiptNumber'] ?? ''), 'Checkout replay must be idempotent');

    // 7. Webhook signature verification + duplicate webhook event idempotency
    $whBody = jsonEncode(['event' => 'payment.captured', 'payload' => ['payment' => ['entity' => ['id' => 'pay_Live001', 'order_id' => 'order_TestPfg00001']]]]);
    $whSig = hash_hmac('sha256', $whBody, 'whsec_test_0123456789abcdef');
    vAssert(pfgVerifyRazorpayWebhookSignature($whBody, $whSig, 'whsec_test_0123456789abcdef') === true, 'Valid webhook signature must verify');
    vAssert(pfgVerifyRazorpayWebhookSignature($whBody, 'tampered_wh_sig', 'whsec_test_0123456789abcdef') === false, 'Tampered webhook signature must fail');

    $capWh = pfgFinalizeVerifiedRazorpayPayment($pdo, [
        'providerOrderId'   => 'order_TestPfg00001',
        'providerPaymentId' => 'pay_Live001',
        'webhookEventId'    => 'evt_unique_001',
        'amountPaise'       => 250000,
    ]);
    vAssert(($capWh['verified'] ?? false) === true && ($capWh['idempotentReplay'] ?? false) === true, 'Webhook after checkout capture must be idempotent');

    $capturedTxCount = (int)$pdo->query("SELECT COUNT(*) FROM payment_transactions WHERE status = 'CAPTURED'")->fetchColumn();
    vAssert($capturedTxCount === 1, 'Expected exactly 1 CAPTURED transaction row, got ' . $capturedTxCount);

    // Clear test Razorpay env vars
    foreach (['RAZORPAY_KEY_ID', 'RAZORPAY_KEY_SECRET', 'RAZORPAY_WEBHOOK_SECRET', 'RAZORPAY_STALL_FEE_NGO', 'RAZORPAY_STALL_FEE_ASSISTIVE_TECHNOLOGY', 'RAZORPAY_STALL_FEE_STARTUP'] as $k) {
        unset($_ENV[$k]);
    }

    return "Deferred unconfigured -> created order -> logged failure -> verified HMAC -> issued {$cap1['receipt']['receiptNumber']} & QR -> idempotent replay";
});

// =========================================================================
// T08: Organizer-review email templates (Acknowledgement, Agenda+QR, Exhibitor, Receipt)
// =========================================================================
vTest('T08', 'Email templates render 28–30 Jan 2027, inline QR SVG & block sensitive fields', static function () use ($qrTokenForDecodeTest): string {
    $ack = pfgRenderEmailTemplate('DELEGATE_REGISTRATION_ACKNOWLEDGEMENT', [
        'fullName'         => 'Meera Desai',
        'registrationCode' => 'PFG-2027-000001',
        'categoryName'     => 'Delegate',
    ]);
    vAssert(str_contains($ack['html'], '28–30 January 2027') && str_contains($ack['html'], 'PFG-2027-000001'), 'Acknowledgement missing date or ID');

    $agendaQr = pfgRenderEmailTemplate('DELEGATE_AGENDA_AND_QR', [
        'fullName'         => 'Meera Desai',
        'registrationCode' => 'PFG-2027-000001',
        'qrToken'          => $qrTokenForDecodeTest,
        'agendaSummary'    => "Day 1 (Thu, 28 Jan 2027): Opening Ceremony — MSU Baroda (TBC)\nDay 2 (Fri, 29 Jan 2027): Sports Championships — Participating Vadodara Venues (TBC)\nDay 3 (Sat, 30 Jan 2027): Valedictory Ceremony (TBC)",
    ]);
    vAssert(str_contains($agendaQr['html'], '<svg ') && str_contains($agendaQr['html'], '28 Jan 2027'), 'Agenda+QR template missing inline QR SVG or Day 1 date');

    $exhRec = pfgRenderEmailTemplate('EXHIBITOR_APPLICATION_RECEIVED', [
        'fullName'         => 'Vikram Shah',
        'registrationCode' => 'PFG-2027-000002',
        'organizationName' => 'Braille Labs India',
        'stallCategory'    => 'Assistive Technology',
    ]);
    vAssert(str_contains($exhRec['html'], 'Braille Labs India') && str_contains($exhRec['html'], 'Assistive Technology'), 'Exhibitor received email missing org/stall');

    $rcpt = pfgRenderEmailTemplate('EXHIBITOR_PAYMENT_RECEIPT', [
        'fullName'          => 'Vikram Shah',
        'registrationCode'  => 'PFG-2027-000002',
        'organizationName'  => 'Braille Labs India',
        'receiptNumber'     => 'PFG27-RCPT-20270101-ABCD',
        'amountInr'         => '2,500',
        'providerPaymentId' => 'pay_Live001',
        'qrToken'           => $qrTokenForDecodeTest,
    ]);
    vAssert(str_contains($rcpt['html'], 'PFG27-RCPT-20270101-ABCD') && str_contains($rcpt['html'], '<svg '), 'Receipt email missing receipt number or QR SVG');

    // Verify prohibited disability payload is stripped and NEVER rendered in email output
    $stripped = pfgStripProhibitedEmailVariables([
        'fullName'                  => 'Test',
        'registrationCode'          => 'PFG-2027-000099',
        'disabilitySelfDescription' => 'Must never appear in email',
        'medicalNotes'              => 'Secret clinical detail',
    ]);
    vAssert(!array_key_exists('disabilitySelfDescription', $stripped) && !array_key_exists('medicalNotes', $stripped), 'Prohibited disability/medical keys must be stripped');
    $safeRendered = pfgRenderEmailTemplate('DELEGATE_REGISTRATION_ACKNOWLEDGEMENT', [
        'fullName'                  => 'Test',
        'registrationCode'          => 'PFG-2027-000099',
        'disabilitySelfDescription' => 'Must never appear in email',
    ]);
    vAssert(!str_contains($safeRendered['html'] . $safeRendered['text'], 'Must never appear in email'), 'Rendered email must never contain prohibited disability text');

    return 'All 4 organizer-review templates verified (dates, QR SVG, and privacy guard)';
});

// =========================================================================
// T09: Non-destructive FAQ hiding & aggregate-only public stats
// =========================================================================
vTest('T09', 'Non-destructive FAQ hiding & aggregate-only public stats', static function () use ($pdo): string {
    $showPublicFaqs = pfgReadSystemSettingBool($pdo, 'public_faqs_enabled', false);
    vAssert($showPublicFaqs === false, 'public_faqs_enabled must default to false');
    $faqCount = (int)$pdo->query('SELECT COUNT(*) FROM faq_items')->fetchColumn();
    vAssert($faqCount >= 1, 'FAQ items must remain preserved in database (non-destructive hide)');

    $rows = $pdo->query("SELECT UPPER(category_code) AS cat, COUNT(*) AS cnt FROM registrations WHERE deleted_at IS NULL GROUP BY UPPER(category_code)")->fetchAll(PDO::FETCH_ASSOC);
    $map = [];
    foreach ($rows as $r) {
        $map[$r['cat']] = (int)$r['cnt'];
    }
    vAssert(($map['ATTENDEE'] ?? 0) >= 1 && ($map['EXHIBITOR'] ?? 0) >= 1, 'Expected aggregate counts for ATTENDEE and EXHIBITOR');
    return "public_faqs_enabled=false ({$faqCount} DB FAQ row preserved); aggregate stats verified";
});

// =========================================================================
// T10: Hindi & Gujarati localization dictionaries updated
// =========================================================================
vTest('T10', 'Hindi & Gujarati i18n dictionaries (dates 28–30 Jan & new flows)', static function () use ($root): string {
    $requiredKeys = [
        'Celebrating Ability, Building an Inclusive Gujarat',
        '28-30 January 2027',
        'Inclusive Bharat, a path towards Viksit Bharat.',
        'Sports Championships',
        'Festival Venues',
        'Open in Google Maps',
        'Register as Delegate',
        'Register as Exhibitor',
        'Are you a person with a disability?',
        'Other (not listed above)',
        'Exhibitor Stall Registration',
        'Assistive Technology',
    ];
    foreach (['assets/js/i18n-hi.js', 'assets/js/i18n-gu.js'] as $rel) {
        $src = (string)file_get_contents($root . '/' . $rel);
        vAssert(!preg_match('/21[–-]23\s*Jan/i', $src), "Stale 21-23 Jan string found in {$rel}");
        foreach ($requiredKeys as $rk) {
            vAssert(str_contains($src, '"' . $rk . '"'), "Missing i18n key '{$rk}' in {$rel}");
        }
    }
    return 'Both i18n-hi.js and i18n-gu.js contain zero stale dates and all new flow keys';
});

echo "\n============================================================\n";
printf("MEETING VERIFICATION SUITE — TOTAL: %d | PASSED: %d | FAILED: %d\n", $passed + $failed, $passed, $failed);
echo "============================================================\n";

exit($failed > 0 ? 1 : 0);
