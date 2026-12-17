<?php
declare(strict_types=1);

/**
 * POST /api/qr/verify (api/qr/verify.php)
 * Staff QR & Credential Check-In Verification API (Section C).
 *
 * Security & Privacy Guarantees:
 * - Strictly requires authenticated RGST, ADMIN, or SUPERADMIN + CSRF token.
 * - Verifies opaque HMAC-SHA256 QR token (`PFG27.<nonce>.<sig>`) OR Registration ID.
 * - Cross-checks BOTH `checkins` and `attendance_records` for duplicate-scan protection.
 * - Data minimization: NEVER returns disability disclosures, medical notes, email, or phone number.
 */

require_once dirname(__DIR__, 2) . '/includes/config.php';
require_once dirname(__DIR__, 2) . '/includes/database.php';
require_once dirname(__DIR__, 2) . '/includes/auth.php';
require_once dirname(__DIR__, 2) . '/includes/qr-service.php';

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
if ($method === 'OPTIONS') {
    http_response_code(204);
    exit;
}
if ($method !== 'POST') {
    jsonResponse(['error' => 'Method not allowed. Use POST.'], 405);
}

try {
    $user = requireRole(['RGST', 'ADMIN', 'SUPERADMIN']);
    requireCsrfToken($user);

    $body = readRequestInput();
    $scanInput = trim((string)($body['token'] ?? $body['qrToken'] ?? $body['code'] ?? $body['input'] ?? ''));
    $scopeOverride = isset($body['attendanceDate']) && is_string($body['attendanceDate']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($body['attendanceDate'])) === 1
        ? trim($body['attendanceDate'])
        : null;

    if ($scanInput === '') {
        jsonResponse([
            'valid'   => false,
            'reason'  => 'EMPTY_INPUT',
            'message' => 'Please scan a QR code or enter a Registration ID.',
        ], 400);
    }

    $pdo = getDb();
    $result = verifyCredentialInput($pdo, $scanInput, $scopeOverride);

    // Cross-check unified manual desk `attendance_records` for duplicate protection
    if (!empty($result['valid']) && !empty($result['registrationId'])) {
        $checkDate = $scopeOverride ?: getIstDateString();
        try {
            $arStmt = $pdo->prepare("
                SELECT id, marked_at, venue_label, attendance_date_ist
                FROM attendance_records
                WHERE registration_id = :rid
                  AND attendance_date_ist = :dt
                  AND UPPER(status) = 'PRESENT'
                LIMIT 1
            ");
            $arStmt->execute([':rid' => $result['registrationId'], ':dt' => $checkDate]);
            $existingAr = $arStmt->fetch(PDO::FETCH_ASSOC);
            if ($existingAr) {
                $result['valid'] = false;
                $result['reason'] = 'ALREADY_CHECKED_IN';
                $result['message'] = 'ALREADY CHECKED IN for ' . $checkDate . '.';
                $result['alreadyCheckedIn'] = true;
                $result['attendanceStatus'] = 'ALREADY_CHECKED_IN';
                $result['existingCheckin'] = [
                    'checkedInAt'    => (string)$existingAr['marked_at'],
                    'checkedInAtIst' => formatIstTimestamp($existingAr['marked_at']),
                    'venueLabel'     => (string)($existingAr['venue_label'] ?? 'Registration Desk'),
                    'checkinDateIst' => (string)$existingAr['attendance_date_ist'],
                ];
            }
        } catch (Throwable $e) {
            // attendance_records check optional when table absent
        }
    }

    // Strict output allowlist (double defense against any PII or disability leakage)
    $safeOut = [
        'valid'              => (bool)($result['valid'] ?? false),
        'reason'             => (string)($result['reason'] ?? 'UNKNOWN'),
        'message'            => (string)($result['message'] ?? ''),
        'credentialId'       => $result['credentialId'] ?? null,
        'credentialCode'     => $result['credentialCode'] ?? null,
        'registrationId'     => $result['registrationId'] ?? null,
        'registrationCode'   => $result['registrationCode'] ?? null,
        'participantName'    => $result['participantName'] ?? null,
        'categoryCode'       => $result['categoryCode'] ?? null,
        'categoryName'       => $result['categoryName'] ?? null,
        'registrationStatus' => $result['registrationStatus'] ?? null,
        'credentialStatus'   => $result['credentialStatus'] ?? null,
        'attendingDays'      => is_array($result['attendingDays'] ?? null) ? $result['attendingDays'] : [],
        'alreadyCheckedIn'   => (bool)($result['alreadyCheckedIn'] ?? false),
        'attendanceStatus'   => (string)($result['attendanceStatus'] ?? 'INELIGIBLE'),
        'entitlementScope'   => $result['entitlementScope'] ?? null,
        'existingCheckin'    => $result['existingCheckin'] ?? null,
    ];

    jsonResponse($safeOut, 200);
} catch (Throwable $err) {
    error_log('[POST /api/qr/verify] Error: ' . $err->getMessage());
    jsonResponse(['valid' => false, 'error' => 'Failed to verify QR credential.'], 500);
}
