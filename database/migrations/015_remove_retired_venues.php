<?php
declare(strict_types=1);

/**
 * Purple Festival Gujarat 2027 — Migration 015:
 *   - Removes retired venue rows matching `/sama\s+indoor/i` from `venues`
 *   - Safely detaches FK references and re-links seeded check-in stations to MSU Baroda
 *   - Replaces retired venue text in `programme_items`, `festival_sessions`, `checkins`,
 *     `attendance_records`, `volunteer_applications`, `sli_applications`, `cms_sections`,
 *     `faq_items`, `announcements`, and optional `programme_sessions` / `event_passes`
 *
 * 100% idempotent across MySQL 8.0, MariaDB 10.4+, and SQLite.
 */

return static function (PDO $pdo): array {
    return pfgCleanupRemovedVenues($pdo);
};
