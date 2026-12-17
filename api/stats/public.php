<?php
declare(strict_types=1);

/**
 * GET /api/stats/public
 * Public Aggregate-Only Totals API (Section C & E).
 *
 * Privacy Guarantee:
 * - Exposes ONLY aggregate numerical counts (zero PII, zero disability disclosures,
 *   zero emails, zero phone numbers, zero individual names or registration IDs).
 */

require_once dirname(__DIR__, 2) . '/includes/config.php';
require_once dirname(__DIR__, 2) . '/includes/database.php';
require_once dirname(__DIR__, 2) . '/includes/auth.php';

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
if ($method === 'OPTIONS') {
    http_response_code(204);
    exit;
}
if ($method !== 'GET') {
    jsonResponse(['error' => 'Method not allowed. Use GET.'], 405);
}

try {
    $pdo = getDb();
    $edition = getActiveEdition($pdo);
    $editionId = is_array($edition) ? (string)$edition['id'] : '';

    $totals = [
        'totalParticipants' => 0,
        'delegates'         => 0,
        'exhibitors'        => 0,
        'volunteers'        => 0,
        'interpreters'      => 0,
    ];

    if ($editionId !== '') {
        $stmt = $pdo->prepare("
            SELECT UPPER(category_code) AS cat, COUNT(*) AS cnt
            FROM registrations
            WHERE edition_id = :eid
              AND deleted_at IS NULL
              AND UPPER(status) IN ('CONFIRMED', 'APPROVED')
            GROUP BY UPPER(category_code)
        ");
        $stmt->execute([':eid' => $editionId]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $cat = (string)($row['cat'] ?? '');
            $cnt = (int)($row['cnt'] ?? 0);
            $totals['totalParticipants'] += $cnt;
            if ($cat === 'ATTENDEE' || $cat === 'DELEGATE') {
                $totals['delegates'] += $cnt;
            } elseif ($cat === 'EXHIBITOR') {
                $totals['exhibitors'] += $cnt;
            } elseif ($cat === 'VOLUNTEER') {
                $totals['volunteers'] += $cnt;
            } elseif ($cat === 'SLI') {
                $totals['interpreters'] += $cnt;
            }
        }
    }

    jsonResponse([
        'edition'    => FESTIVAL_EDITION_SLUG,
        'dates'      => FESTIVAL_DATES_DISPLAY,
        'aggregates' => $totals,
    ], 200);
} catch (Throwable $e) {
    error_log('[GET /api/stats/public] Error: ' . $e->getMessage());
    jsonResponse(['error' => 'Unable to load aggregate statistics.'], 500);
}
