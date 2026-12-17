<?php
declare(strict_types=1);

/**
 * POST /api/webhooks/razorpay
 * Verified, idempotent Razorpay Webhook Receiver (`payment.captured`, `order.paid`, `payment.failed`).
 * Strictly verifies `X-Razorpay-Signature` with `RAZORPAY_WEBHOOK_SECRET` before modifying any state.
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
    if (pfgGetRazorpayWebhookSecret() === '') {
        jsonResponse(['error' => 'Razorpay webhook secret is not configured.'], 503);
    }

    $rawBody = file_get_contents('php://input');
    if (!is_string($rawBody) || $rawBody === '') {
        jsonResponse(['error' => 'Empty webhook payload.'], 400);
    }

    $signature = (string)($_SERVER['HTTP_X_RAZORPAY_SIGNATURE'] ?? '');
    if (!pfgVerifyRazorpayWebhookSignature($rawBody, $signature)) {
        logAudit([
            'actorUserId'  => null,
            'action'       => 'RAZORPAY_WEBHOOK_REJECTED',
            'resourceType' => 'webhook',
            'resourceId'   => 'razorpay',
            'metadata'     => ['reason' => 'invalid_signature'],
        ]);
        jsonResponse(['error' => 'Invalid webhook signature.'], 401);
    }

    $payload = json_decode($rawBody, true);
    if (!is_array($payload)) {
        jsonResponse(['error' => 'Invalid JSON payload.'], 400);
    }

    $event = (string)($payload['event'] ?? '');
    $eventId = trim((string)($_SERVER['HTTP_X_RAZORPAY_EVENT_ID'] ?? ($payload['id'] ?? '')));
    $paymentEntity = $payload['payload']['payment']['entity'] ?? [];
    $orderEntity = $payload['payload']['order']['entity'] ?? [];

    $providerOrderId = trim((string)($paymentEntity['order_id'] ?? $orderEntity['id'] ?? ''));
    $providerPaymentId = trim((string)($paymentEntity['id'] ?? ''));
    $amountPaise = isset($paymentEntity['amount']) ? (int)$paymentEntity['amount'] : (isset($orderEntity['amount']) ? (int)$orderEntity['amount'] : null);

    $pdo = getDb();

    if (in_array($event, ['payment.captured', 'order.paid'], true)) {
        if ($providerOrderId === '' || $providerPaymentId === '') {
            jsonResponse(['received' => true, 'ignored' => true], 200);
        }
        $res = pfgFinalizeVerifiedRazorpayPayment($pdo, [
            'providerOrderId'   => $providerOrderId,
            'providerPaymentId' => $providerPaymentId,
            'webhookEventId'    => $eventId !== '' ? $eventId : null,
            'amountPaise'       => $amountPaise,
            'rawPayload'        => ['event' => $event, 'eventId' => $eventId, 'order_id' => $providerOrderId, 'payment_id' => $providerPaymentId],
        ]);
        jsonResponse(['received' => true, 'event' => $event, 'result' => $res], 200);
    }

    if ($event === 'payment.failed' && $providerOrderId !== '') {
        $reason = (string)($paymentEntity['error_description'] ?? $paymentEntity['error_reason'] ?? 'payment_failed');
        pfgRecordRazorpayPaymentFailure(
            $pdo,
            $providerOrderId,
            $providerPaymentId !== '' ? $providerPaymentId : null,
            $reason,
            $eventId !== '' ? $eventId : null
        );
        jsonResponse(['received' => true, 'event' => $event, 'recordedFailure' => true], 200);
    }

    jsonResponse(['received' => true, 'event' => $event, 'ignored' => true], 200);
} catch (Throwable $e) {
    error_log('[POST /api/webhooks/razorpay] Error: ' . $e->getMessage());
    jsonResponse(['error' => 'Webhook processing error.'], 500);
}
