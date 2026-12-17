<?php
declare(strict_types=1);

/**
 * POST /api/payments/razorpay-order
 * Creates (or retries) a server-side Razorpay order for an unpaid Exhibitor registration.
 * Strictly refuses to create orders when merchant credentials or category pricing are unset.
 */

require_once dirname(__DIR__, 2) . '/includes/config.php';
require_once dirname(__DIR__, 2) . '/includes/database.php';
require_once dirname(__DIR__, 2) . '/includes/auth.php';
require_once dirname(__DIR__, 2) . '/includes/razorpay-service.php';

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
if ($method === 'OPTIONS') {
    http_response_code(204);
    exit;
}
if ($method !== 'POST') {
    jsonResponse(['error' => 'Method not allowed. Use POST.'], 405);
}

try {
    $pdo = getDb();
    $clientIp = getClientIp() ?: 'unknown';
    pfgRequireRateLimit($pdo, 'razorpay_order_ip', $clientIp, 20, 900, 900);
    requireCsrfToken(null);

    $body = readRequestInput();
    $regId = trim((string)($body['registrationId'] ?? ''));
    $regCode = strtoupper(trim((string)($body['registrationCode'] ?? '')));

    if ($regId === '' || $regCode === '') {
        jsonResponse(['error' => 'Registration ID and Registration Code are required.'], 400);
    }

    $stmt = $pdo->prepare("
        SELECT r.*, e.stall_category
        FROM registrations r
        INNER JOIN exhibitor_applications e ON e.registration_id = r.id
        WHERE r.id = :rid
          AND UPPER(r.registration_code) = :rcode
          AND UPPER(r.category_code) = 'EXHIBITOR'
          AND r.deleted_at IS NULL
        LIMIT 1
    ");
    $stmt->execute([':rid' => $regId, ':rcode' => $regCode]);
    $reg = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$reg) {
        jsonResponse(['error' => 'Matching Exhibitor registration not found.'], 404);
    }
    if (strtoupper((string)$reg['payment_status']) === 'CAPTURED') {
        jsonResponse(['error' => 'Payment for this Exhibitor registration is already verified and captured.'], 409);
    }

    $orderRes = pfgCreateRazorpayOrder($pdo, $reg, (string)$reg['stall_category']);
    if (!empty($orderRes['deferred'])) {
        jsonResponse([
            'error'    => $orderRes['message'],
            'code'     => $orderRes['reason'],
            'deferred' => true,
        ], 503);
    }

    jsonResponse([
        'order' => [
            'orderId'         => $orderRes['orderId'],
            'providerOrderId' => $orderRes['providerOrderId'],
            'keyId'           => $orderRes['keyId'],
            'amountInr'       => $orderRes['amountInr'],
            'amountPaise'     => $orderRes['amountPaise'],
            'currency'        => $orderRes['currency'],
        ],
    ], 201);
} catch (Throwable $e) {
    error_log('[POST /api/payments/razorpay-order] Error: ' . $e->getMessage());
    jsonResponse(['error' => 'Unable to initialize payment order right now.'], 500);
}
