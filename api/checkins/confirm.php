<?php
declare(strict_types=1);

/**
 * POST /api/checkins/confirm (api/checkins/confirm.php)
 * Confirms an authenticated staff QR check-in atomically with duplicate-scan rejection (HTTP 409)
 * and synchronizes the check-in into `attendance_records` for unified desk reporting.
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
    $credentialId = trim((string)($body['credentialId'] ?? $body['credential_id'] ?? ''));
    $venueLabel = trim((string)($body['venueLabel'] ?? $body['venue_label'] ?? 'Main Registration Desk — Vadodara'));
    $stationId = !empty($body['stationId']) ? trim((string)$body['stationId']) : null;
    $scanMethod = strtoupper(trim((string)($body['method'] ?? 'QR_CAMERA')));
    if (!in_array($scanMethod, ['QR_CAMERA', 'USB_SCANNER', 'MANUAL_ID'], true)) {
        $scanMethod = 'QR_CAMERA';
    }
    $attendanceDate = isset($body['attendanceDate']) && is_string($body['attendanceDate']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', trim($body['attendanceDate'])) === 1
        ? trim($body['attendanceDate'])
        : getIstDateString();

    if ($credentialId === '') {
        jsonResponse(['success' => false, 'error' => 'Credential ID is required.'], 400);
    }

    $pdo = getDb();
    $res = confirmParticipantCheckin($pdo, [
        'credentialId'     => $credentialId,
        'operatorUserId'   => (string)$user['id'],
        'venueLabel'       => $venueLabel !== '' ? $venueLabel : 'Main Registration Desk — Vadodara',
        'stationId'        => $stationId,
        'method'           => $scanMethod,
        'entitlementScope' => $attendanceDate,
    ]);

    if (!empty($res['alreadyCheckedIn'])) {
        jsonResponse($res, 409);
    }
    if (empty($res['success'])) {
        jsonResponse($res, 400);
    }

    // Best-effort sync to unified `attendance_records` table so manual desk reflects QR check-in
    try {
        $credStmt = $pdo->prepare('SELECT registration_id, edition_id FROM qr_credentials WHERE id = :id LIMIT 1');
        $credStmt->execute([':id' => $credentialId]);
        $cred = $credStmt->fetch(PDO::FETCH_ASSOC);
        if ($cred) {
            $now = nowSql();
            $chkAr = $pdo->prepare("
                SELECT id FROM attendance_records
                WHERE registration_id = :rid AND attendance_date_ist = :dt AND attendance_scope = 'FESTIVAL_DAY'
                LIMIT 1
            ");
            $chkAr->execute([':rid' => $cred['registration_id'], ':dt' => $attendanceDate]);
            if (!$chkAr->fetchColumn()) {
                $pdo->prepare("
                    INSERT INTO attendance_records (
                        id, edition_id, registration_id, attendance_date_ist, attendance_scope,
                        status, marked_by_user_id, marked_at, station_id, venue_label, created_at, updated_at
                    ) VALUES (
                        :id, :eid, :rid, :dt, 'FESTIVAL_DAY',
                        'PRESENT', :op, :now, :station, :venue, :now, :now
                    )
                ")->execute([
                    ':id'      => uuid4(),
                    ':eid'     => (string)$cred['edition_id'],
                    ':rid'     => (string)$cred['registration_id'],
                    ':dt'      => $attendanceDate,
                    ':op'      => (string)$user['id'],
                    ':now'     => $now,
                    ':station' => $stationId,
                    ':venue'   => $venueLabel,
                ]);
            }
        }
    } catch (Throwable $syncErr) {
        error_log('[POST /api/checkins/confirm] attendance_records sync warning: ' . $syncErr->getMessage());
    }

    logAudit([
        'actorUserId'  => (string)$user['id'],
        'action'       => 'QR_CHECKIN_CONFIRMED',
        'resourceType' => 'checkin',
        'resourceId'   => (string)($res['checkin']['id'] ?? $credentialId),
        'metadata'     => ['method' => $scanMethod, 'attendanceDate' => $attendanceDate],
    ]);

    jsonResponse($res, 200);
} catch (Throwable $err) {
    error_log('[POST /api/checkins/confirm] Error: ' . $err->getMessage());
    jsonResponse(['success' => false, 'error' => 'Failed to confirm check-in.'], 500);
}
