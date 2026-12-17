<?php
declare(strict_types=1);

/**
 * Purple Festival Gujarat 2027 — Server-Config-Gated Razorpay Exhibitor Payment Service
 *
 * Security & Business-Rule Guarantees:
 * - ZERO hardcoded merchant keys, secrets, stall fees, GST rates, or transaction percentages.
 * - Reads RAZORPAY_KEY_ID, RAZORPAY_KEY_SECRET, RAZORPAY_WEBHOOK_SECRET strictly from server env.
 * - Reads exhibitor category prices strictly from server env or `system_settings` (`exhibitor_pricing_config`).
 * - Never marks any registration or payment `CAPTURED` without server-side HMAC-SHA256 verification.
 * - Enforces idempotency across Checkout verify + Razorpay webhooks (`provider_payment_id` & `webhook_event_id`).
 * - Never leaks `RAZORPAY_KEY_SECRET` or `RAZORPAY_WEBHOOK_SECRET` to client responses or audit logs.
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/qr-service.php';
require_once __DIR__ . '/notification-service.php';

if (!defined('PFG_EXHIBITOR_STALL_CATEGORIES')) {
    define('PFG_EXHIBITOR_STALL_CATEGORIES', [
        'NGO'                  => 'NGO',
        'ASSISTIVE_TECHNOLOGY' => 'Assistive Technology',
        'STARTUP'              => 'Startup',
    ]);
}

if (!function_exists('pfgGetRazorpayKeyId')) {
    function pfgGetRazorpayKeyId(): string
    {
        return trim(pfgEnv('RAZORPAY_KEY_ID', ''));
    }
}

if (!function_exists('pfgGetRazorpayKeySecret')) {
    function pfgGetRazorpayKeySecret(): string
    {
        return trim(pfgEnv('RAZORPAY_KEY_SECRET', ''));
    }
}

if (!function_exists('pfgGetRazorpayWebhookSecret')) {
    function pfgGetRazorpayWebhookSecret(): string
    {
        return trim(pfgEnv('RAZORPAY_WEBHOOK_SECRET', ''));
    }
}

if (!function_exists('pfgGetExhibitorPricingConfig')) {
    /**
     * Loads server-configured exhibitor category fees & Razorpay readiness.
     * Returns ZERO guessed prices when organizer amounts have not been configured.
     */
    function pfgGetExhibitorPricingConfig(?PDO $pdo = null): array
    {
        $keyId = pfgGetRazorpayKeyId();
        $keySecret = pfgGetRazorpayKeySecret();
        $hasKeys = ($keyId !== '' && $keySecret !== '');

        $pricing = [];
        foreach (array_keys(PFG_EXHIBITOR_STALL_CATEGORIES) as $catCode) {
            $envVal = trim(pfgEnv('RAZORPAY_STALL_FEE_' . $catCode, ''));
            $amt = ($envVal !== '' && is_numeric($envVal) && (int)$envVal > 0) ? (int)$envVal : null;
            $pricing[$catCode] = [
                'amountInr' => $amt,
                'taxNote'   => trim(pfgEnv('RAZORPAY_TAX_NOTE', '')),
            ];
        }

        // Optional override via system_settings JSON (`exhibitor_pricing_config`)
        if ($pdo instanceof PDO) {
            try {
                $stmt = $pdo->prepare("SELECT `value` FROM system_settings WHERE `key` = 'exhibitor_pricing_config' LIMIT 1");
                $stmt->execute();
                $raw = $stmt->fetchColumn();
                if (is_string($raw) && trim($raw) !== '') {
                    $decoded = json_decode($raw, true);
                    if (is_array($decoded)) {
                        foreach (array_keys(PFG_EXHIBITOR_STALL_CATEGORIES) as $catCode) {
                            if (isset($decoded[$catCode]) && is_array($decoded[$catCode])) {
                                $vAmt = $decoded[$catCode]['amountInr'] ?? null;
                                if ($vAmt !== null && is_numeric($vAmt) && (int)$vAmt > 0) {
                                    $pricing[$catCode]['amountInr'] = (int)$vAmt;
                                }
                                if (isset($decoded[$catCode]['taxNote']) && is_string($decoded[$catCode]['taxNote'])) {
                                    $pricing[$catCode]['taxNote'] = trim($decoded[$catCode]['taxNote']);
                                }
                            }
                        }
                    }
                }
            } catch (Throwable $e) {
                // Fall back safely when settings table unavailable
            }
        }

        $anyPriceConfigured = false;
        foreach ($pricing as $entry) {
            if ($entry['amountInr'] !== null && (int)$entry['amountInr'] > 0) {
                $anyPriceConfigured = true;
                break;
            }
        }

        return [
            'enabled'           => ($hasKeys && $anyPriceConfigured),
            'hasCredentials'    => $hasKeys,
            'hasPricing'        => $anyPriceConfigured,
            'unresolvedPricing' => !($hasKeys && $anyPriceConfigured),
            'keyId'             => $hasKeys ? $keyId : '',
            'pricing'           => $pricing,
        ];
    }
}

if (!function_exists('pfgVerifyRazorpayCheckoutSignature')) {
    /**
     * Verifies Razorpay Checkout signature: HMAC-SHA256("{order_id}|{payment_id}", key_secret).
     */
    function pfgVerifyRazorpayCheckoutSignature(
        string $orderId,
        string $paymentId,
        string $signature,
        ?string $secretOverride = null
    ): bool {
        $secret = $secretOverride !== null ? trim($secretOverride) : pfgGetRazorpayKeySecret();
        if ($secret === '' || trim($orderId) === '' || trim($paymentId) === '' || trim($signature) === '') {
            return false;
        }
        $expected = hash_hmac('sha256', trim($orderId) . '|' . trim($paymentId), $secret);
        return hash_equals($expected, strtolower(trim($signature)));
    }
}

if (!function_exists('pfgVerifyRazorpayWebhookSignature')) {
    /**
     * Verifies Razorpay webhook header `X-Razorpay-Signature`: HMAC-SHA256($rawBody, webhook_secret).
     */
    function pfgVerifyRazorpayWebhookSignature(
        string $rawBody,
        string $signatureHeader,
        ?string $secretOverride = null
    ): bool {
        $secret = $secretOverride !== null ? trim($secretOverride) : pfgGetRazorpayWebhookSecret();
        if ($secret === '' || $rawBody === '' || trim($signatureHeader) === '') {
            return false;
        }
        $expected = hash_hmac('sha256', $rawBody, $secret);
        return hash_equals($expected, strtolower(trim($signatureHeader)));
    }
}

if (!function_exists('pfgAllocateExhibitorReceiptNumber')) {
    function pfgAllocateExhibitorReceiptNumber(PDO $pdo, string $registrationCode): string
    {
        $suffix = preg_replace('/[^A-Z0-9]/', '', strtoupper($registrationCode)) ?? '';
        if ($suffix === '') {
            $suffix = strtoupper(bin2hex(random_bytes(4)));
        }
        return 'PFG-RCPT-' . $suffix;
    }
}

if (!function_exists('pfgCreateRazorpayOrder')) {
    /**
     * Creates a server-side Razorpay Order for an Exhibitor registration when pricing & credentials are active.
     *
     * @param callable|null $httpClient Optional test transport fn(string $url, array $payload, string $keyId, string $keySecret): array{status:int, body:array}
     */
    function pfgCreateRazorpayOrder(
        PDO $pdo,
        array $registration,
        string $stallCategory,
        ?callable $httpClient = null
    ): array {
        $cat = strtoupper(trim($stallCategory));
        $cfg = pfgGetExhibitorPricingConfig($pdo);

        if (!$cfg['enabled'] || empty($cfg['pricing'][$cat]['amountInr'])) {
            return [
                'created'  => false,
                'deferred' => true,
                'reason'   => 'RAZORPAY_OR_PRICING_NOT_CONFIGURED',
                'message'  => 'Exhibitor stall fee schedule and Razorpay payment gateway are pending final organizer confirmation.',
            ];
        }

        $amountInr = (int)$cfg['pricing'][$cat]['amountInr'];
        $amountPaise = $amountInr * 100;
        $regId = (string)$registration['id'];
        $regCode = (string)$registration['registration_code'];

        $orderPayload = [
            'amount'   => $amountPaise,
            'currency' => 'INR',
            'receipt'  => substr($regCode, 0, 40),
            'notes'    => [
                'registration_id'   => $regId,
                'registration_code' => $regCode,
                'stall_category'    => $cat,
            ],
        ];

        $keyId = pfgGetRazorpayKeyId();
        $keySecret = pfgGetRazorpayKeySecret();

        if ($httpClient !== null) {
            $resp = $httpClient('https://api.razorpay.com/v1/orders', $orderPayload, $keyId, $keySecret);
            $httpCode = (int)($resp['status'] ?? 0);
            $decoded = is_array($resp['body'] ?? null) ? $resp['body'] : [];
        } else {
            if (!function_exists('curl_init')) {
                throw new RuntimeException('cURL extension is required for Razorpay server integration.');
            }
            $ch = curl_init('https://api.razorpay.com/v1/orders');
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST           => true,
                CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
                CURLOPT_USERPWD        => $keyId . ':' . $keySecret,
                CURLOPT_POSTFIELDS     => jsonEncode($orderPayload),
                CURLOPT_TIMEOUT        => 15,
                CURLOPT_CONNECTTIMEOUT => 8,
            ]);
            $rawResp = curl_exec($ch);
            $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            $decoded = is_string($rawResp) ? (json_decode($rawResp, true) ?: []) : [];
        }

        if ($httpCode < 200 || $httpCode >= 300 || empty($decoded['id'])) {
            throw new RuntimeException('Failed to create Razorpay payment order (HTTP ' . $httpCode . ').');
        }

        $providerOrderId = (string)$decoded['id'];
        $localOrderId = uuid4();
        $now = nowSql();

        $pdo->prepare("
            INSERT INTO payment_orders (
                id, registration_id, user_id, provider, provider_order_id,
                amount_inr, discount_inr, net_amount_inr, currency, status,
                raw_payload, created_at, updated_at
            ) VALUES (
                :id, :rid, NULL, 'RAZORPAY', :poid,
                :amt, 0, :amt, 'INR', 'CREATED',
                :raw, :now, :now
            )
        ")->execute([
            ':id'   => $localOrderId,
            ':rid'  => $regId,
            ':poid' => $providerOrderId,
            ':amt'  => $amountInr,
            ':raw'  => jsonEncode(['id' => $providerOrderId, 'amount' => $amountPaise, 'currency' => 'INR', 'status' => $decoded['status'] ?? 'created']),
            ':now'  => $now,
        ]);

        $pdo->prepare("
            UPDATE registrations
            SET payment_status = 'PENDING',
                fee_amount_inr = :amt,
                net_amount_inr = :amt,
                updated_at = :now
            WHERE id = :rid
        ")->execute([
            ':amt' => $amountInr,
            ':now' => $now,
            ':rid' => $regId,
        ]);

        return [
            'created'         => true,
            'deferred'        => false,
            'orderId'         => $localOrderId,
            'providerOrderId' => $providerOrderId,
            'keyId'           => $keyId,
            'amountInr'       => $amountInr,
            'amountPaise'     => $amountPaise,
            'currency'        => 'INR',
        ];
    }
}

if (!function_exists('pfgFinalizeVerifiedRazorpayPayment')) {
    /**
     * Atomically and idempotently marks a Razorpay payment CAPTURED ONLY after signature verification,
     * issues a receipt number + QR credential, and queues the payment receipt email.
     */
    function pfgFinalizeVerifiedRazorpayPayment(PDO $pdo, array $params): array
    {
        $providerOrderId = trim((string)($params['providerOrderId'] ?? ''));
        $providerPaymentId = trim((string)($params['providerPaymentId'] ?? ''));
        $webhookEventId = !empty($params['webhookEventId']) ? trim((string)$params['webhookEventId']) : null;
        $verifiedAmountPaise = isset($params['amountPaise']) ? (int)$params['amountPaise'] : null;
        $rawPayload = is_array($params['rawPayload'] ?? null) ? $params['rawPayload'] : [];

        if ($providerOrderId === '' || $providerPaymentId === '') {
            return ['verified' => false, 'error' => 'Order ID and Payment ID are required.'];
        }

        // 1. Idempotency check by webhook_event_id or provider_payment_id
        if ($webhookEventId !== null) {
            $evStmt = $pdo->prepare('SELECT id, order_id, status FROM payment_transactions WHERE webhook_event_id = :ev LIMIT 1');
            $evStmt->execute([':ev' => $webhookEventId]);
            if ($evStmt->fetch(PDO::FETCH_ASSOC)) {
                return ['verified' => true, 'idempotentReplay' => true];
            }
        }

        $txStmt = $pdo->prepare('SELECT id, order_id, status FROM payment_transactions WHERE provider_payment_id = :pid LIMIT 1');
        $txStmt->execute([':pid' => $providerPaymentId]);
        $existingTx = $txStmt->fetch(PDO::FETCH_ASSOC);

        $ordStmt = $pdo->prepare('SELECT * FROM payment_orders WHERE provider_order_id = :poid LIMIT 1');
        $ordStmt->execute([':poid' => $providerOrderId]);
        $order = $ordStmt->fetch(PDO::FETCH_ASSOC);
        if (!$order) {
            return ['verified' => false, 'error' => 'Matching payment order not found.'];
        }

        $regStmt = $pdo->prepare('SELECT * FROM registrations WHERE id = :rid AND deleted_at IS NULL LIMIT 1');
        $regStmt->execute([':rid' => $order['registration_id']]);
        $reg = $regStmt->fetch(PDO::FETCH_ASSOC);
        if (!$reg) {
            return ['verified' => false, 'error' => 'Associated registration record not found.'];
        }

        if ($existingTx || strtoupper((string)$order['status']) === 'CAPTURED') {
            $receiptNo = (string)($order['receipt_number'] ?: pfgAllocateExhibitorReceiptNumber($pdo, (string)$reg['registration_code']));
            return [
                'verified'         => true,
                'idempotentReplay' => true,
                'registration'     => [
                    'id'               => (string)$reg['id'],
                    'registrationCode' => (string)$reg['registration_code'],
                    'categoryCode'     => strtoupper((string)$reg['category_code']),
                    'categoryName'     => 'Exhibitor',
                    'status'           => strtoupper((string)$reg['status']),
                    'paymentStatus'    => 'CAPTURED',
                    'attendingDays'    => jsonDecode($reg['attending_days'] ?? '[]', []),
                ],
                'receipt'          => [
                    'receiptNumber'     => $receiptNo,
                    'amountInr'         => (int)$order['net_amount_inr'],
                    'providerPaymentId' => $providerPaymentId,
                ],
            ];
        }

        // Amount guard when webhook provides exact amount in paise
        $expectedPaise = ((int)$order['net_amount_inr']) * 100;
        if ($verifiedAmountPaise !== null && $verifiedAmountPaise > 0 && $verifiedAmountPaise !== $expectedPaise) {
            return ['verified' => false, 'error' => 'Payment amount mismatch against server order total.'];
        }

        $now = nowSql();
        $receiptNumber = pfgAllocateExhibitorReceiptNumber($pdo, (string)$reg['registration_code']);
        $qrResult = null;
        $queueId = '';

        $startedTx = !$pdo->inTransaction();
        if ($startedTx) {
            $pdo->beginTransaction();
        }
        try {
            $pdo->prepare("
                INSERT INTO payment_transactions (
                    id, order_id, provider_payment_id, webhook_event_id, status,
                    amount_inr, raw_payload, verified_at, created_at
                ) VALUES (
                    :id, :oid, :pid, :wev, 'CAPTURED',
                    :amt, :raw, :now, :now
                )
            ")->execute([
                ':id'  => uuid4(),
                ':oid' => (string)$order['id'],
                ':pid' => $providerPaymentId,
                ':wev' => $webhookEventId,
                ':amt' => (int)$order['net_amount_inr'],
                ':raw' => jsonEncode(pfgScrubSensitiveArray($rawPayload)),
                ':now' => $now,
            ]);

            $pdo->prepare("
                UPDATE payment_orders
                SET status = 'CAPTURED',
                    provider_payment_id = :pid,
                    receipt_number = :rcpt,
                    updated_at = :now
                WHERE id = :oid
            ")->execute([
                ':pid'  => $providerPaymentId,
                ':rcpt' => $receiptNumber,
                ':now'  => $now,
                ':oid'  => (string)$order['id'],
            ]);

            $pdo->prepare("
                UPDATE registrations
                SET status = 'CONFIRMED',
                    payment_status = 'CAPTURED',
                    updated_at = :now
                WHERE id = :rid
            ")->execute([
                ':now' => $now,
                ':rid' => (string)$reg['id'],
            ]);

            // Issue cryptographic QR credential now that payment is server-verified CAPTURED
            try {
                $qrResult = issueCredentialForRegistration($pdo, (string)$reg['id'], null);
            } catch (Throwable $qrErr) {
                error_log('[razorpay-service] QR issuance warning: ' . $qrErr->getMessage());
            }

            // Queue payment receipt email
            $qRes = pfgEnqueueNotification($pdo, [
                'to'              => (string)$reg['email'],
                'templateCode'    => 'EXHIBITOR_PAYMENT_RECEIPT',
                'variables'       => [
                    'fullName'          => (string)$reg['full_name'],
                    'registrationCode'  => (string)$reg['registration_code'],
                    'organizationName'  => (string)($reg['organization_name'] ?? ''),
                    'receiptNumber'     => $receiptNumber,
                    'amountInr'         => (string)((int)$order['net_amount_inr']),
                    'providerPaymentId' => $providerPaymentId,
                    'qrToken'           => is_array($qrResult) ? (string)($qrResult['rawToken'] ?? '') : '',
                ],
                'recipientUserId' => null,
                'entityType'      => 'registration',
                'entityId'        => (string)$reg['id'],
                'idempotencyKey'  => 'exh-receipt:' . $providerPaymentId,
                'createInApp'     => false,
            ]);
            $queueId = (string)($qRes['queueId'] ?? '');

            if ($startedTx) {
                $pdo->commit();
            }
        } catch (Throwable $e) {
            if ($startedTx && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        if ($queueId !== '' && defined('MAIL_DRIVER') && MAIL_DRIVER === 'file') {
            try {
                pfgDispatchQueuedIdNow($pdo, $queueId);
            } catch (Throwable $mailErr) {
                error_log('[razorpay-service] local receipt mail warning: ' . $mailErr->getMessage());
            }
        }

        return [
            'verified'         => true,
            'idempotentReplay' => false,
            'registration'     => [
                'id'               => (string)$reg['id'],
                'registrationCode' => (string)$reg['registration_code'],
                'categoryCode'     => strtoupper((string)$reg['category_code']),
                'categoryName'     => 'Exhibitor',
                'status'           => 'CONFIRMED',
                'paymentStatus'    => 'CAPTURED',
                'attendingDays'    => jsonDecode($reg['attending_days'] ?? '[]', []),
            ],
            'receipt'          => [
                'receiptNumber'     => $receiptNumber,
                'amountInr'         => (int)$order['net_amount_inr'],
                'providerPaymentId' => $providerPaymentId,
            ],
            'qrPass'           => is_array($qrResult) ? [
                'credentialCode' => (string)$qrResult['credentialCode'],
                'token'          => (string)$qrResult['rawToken'],
            ] : null,
        ];
    }
}

if (!function_exists('pfgRecordRazorpayPaymentFailure')) {
    function pfgRecordRazorpayPaymentFailure(
        PDO $pdo,
        string $providerOrderId,
        ?string $providerPaymentId,
        string $reason,
        ?string $webhookEventId = null
    ): void {
        $ordStmt = $pdo->prepare('SELECT id, registration_id, status FROM payment_orders WHERE provider_order_id = :poid LIMIT 1');
        $ordStmt->execute([':poid' => $providerOrderId]);
        $order = $ordStmt->fetch(PDO::FETCH_ASSOC);
        if (!$order || strtoupper((string)$order['status']) === 'CAPTURED') {
            return;
        }
        $now = nowSql();
        $pdo->prepare("
            UPDATE payment_orders
            SET status = 'FAILED', updated_at = :now
            WHERE id = :oid AND status != 'CAPTURED'
        ")->execute([':now' => $now, ':oid' => (string)$order['id']]);

        if ($providerPaymentId !== null && $providerPaymentId !== '') {
            try {
                $pdo->prepare("
                    INSERT IGNORE INTO payment_transactions (
                        id, order_id, provider_payment_id, webhook_event_id, status,
                        amount_inr, raw_payload, verified_at, created_at
                    ) VALUES (
                        :id, :oid, :pid, :wev, 'FAILED',
                        0, :raw, :now, :now
                    )
                ")->execute([
                    ':id'  => uuid4(),
                    ':oid' => (string)$order['id'],
                    ':pid' => $providerPaymentId,
                    ':wev' => $webhookEventId,
                    ':raw' => jsonEncode(['reason' => $reason]),
                    ':now' => $now,
                ]);
            } catch (Throwable $e) {
                // Ignore duplicate failure event
            }
        }
    }
}
