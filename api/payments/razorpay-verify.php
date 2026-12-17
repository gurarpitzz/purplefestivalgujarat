<?php
declare(strict_types=1);

/**
 * POST /api/payments/razorpay-verify
 * Verifies Razorpay Checkout HMAC-SHA256 payment signature server-side,
 * atomically captures the payment order idempotently, issues QR & receipt.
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
    pfgRequireRateLimit($pdo, 'razorpay_verify_ip', $clientIp, 30, 900, 900);
    requireCsrfToken(null);

    if (pfgGetRazorpayKeySecret() === '') {
        jsonResponse(['error' => 'Razorpay merchant configuration is not active.'], 503);
    }

    $body = readRequestInput();
    $orderId = trim((string)($body['razorpay_order_id'] ?? $body['orderId'] ?? ''));
    $paymentId = trim((string)($body['razorpay_payment_id'] ?? $body['paymentId'] ?? ''));
    $signature = trim((string)($body['razorpay_signature'] ?? $body['signature'] ?? ''));

    if ($orderId === '' || $paymentId === '' || $signature === '') {
        jsonResponse(['error' => 'Incomplete payment verification payload.'], 400);
    }

    if (!pfgVerifyRazorpayCheckoutSignature($orderId, $paymentId, $signature)) {
        logAudit([
            'actorUserId'  => null,
            'action'       => 'RAZORPAY_SIGNATURE_REJECTED',
            'resourceType' => 'payment',
            'resourceId'   => $orderId,
            'metadata'     => ['providerOrderId' => $orderId],
        ]);
        jsonResponse(['verified' => false, 'error' => 'Payment signature verification failed.'], 400);
    }

    $res = pfgFinalizeVerifiedRazorpayPayment($pdo, [
        'providerOrderId'   => $orderId,
        'providerPaymentId' => $paymentId,
        'rawPayload'        => ['source' => 'checkout_callback', 'order_id' => $orderId, 'payment_id' => $paymentId],
    ]);

    if (empty($res['verified'])) {
        jsonResponse($res, 400);
    }

    logAudit([
        'actorUserId'  => null,
        'action'       => 'RAZORPAY_PAYMENT_VERIFIED',
        'resourceType' => 'payment',
        'resourceId'   => $paymentId,
        'metadata'     => [
            'providerOrderId'  => $orderId,
            'idempotentReplay' => !empty($res['idempotentReplay']),
        ],
    ]);

    jsonResponse($res, 200);
} catch (Throwable $e) {
    error_log('[POST /api/payments/razorpay-verify] Error: ' . $e->getMessage());
    jsonResponse(['verified' => false, 'error' => 'Unable to verify payment right now.'], 500);
}
