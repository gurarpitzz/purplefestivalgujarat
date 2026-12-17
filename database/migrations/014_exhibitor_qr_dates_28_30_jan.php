<?php
declare(strict_types=1);

/**
 * Purple Festival Gujarat 2027 — Migration 014:
 *   - Updates canonical event dates from 21–23 January 2027 to 28–30 January 2027
 *   - Adds `exhibitor_applications` table (NGO / Assistive Technology / Startup stalls)
 *   - Makes `qr_credentials.user_id` and `checkins.user_id` nullable for accountless QR passes
 *   - Adds webhook idempotency index on `payment_transactions(webhook_event_id)`
 *   - Activates `EXHIBITOR` category, sets `ATTENDEE` display name to `Delegate`, and marks
 *     `VOLUNTEER` / `SLI` inactive for public Apply Now (preserving all historical records)
 *   - Temporarily disables public FAQs via `system_settings.public_faqs_enabled = 0` without deleting rows
 */

return static function (PDO $pdo): array {
    $changes = [
        'tablesCreated'   => [],
        'columnsModified' => [],
        'indexesAdded'    => [],
        'dataUpdated'     => [],
    ];
    $now = nowSql();

    // 1. Create exhibitor_applications table
    if (!pfgDbTableExists($pdo, 'exhibitor_applications')) {
        $pdo->exec("
            CREATE TABLE `exhibitor_applications` (
              `id` CHAR(36) NOT NULL,
              `registration_id` CHAR(36) NOT NULL,
              `stall_category` VARCHAR(64) NOT NULL,
              `exhibition_description` TEXT NOT NULL,
              `word_count` INT NOT NULL DEFAULT 0,
              `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
              `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              PRIMARY KEY (`id`),
              UNIQUE KEY `exhibitor_app_reg_unique` (`registration_id`),
              KEY `exhibitor_app_stall_cat_idx` (`stall_category`),
              CONSTRAINT `fk_exhibitor_app_reg` FOREIGN KEY (`registration_id`) REFERENCES `registrations` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
        $changes['tablesCreated'][] = 'exhibitor_applications';
    }

    // 2. Make qr_credentials.user_id and checkins.user_id nullable for accountless public QR issuance
    $makeNullableUserId = static function (string $table, string $fkName) use ($pdo, &$changes): void {
        if (!pfgDbTableExists($pdo, $table) || !pfgDbColumnExists($pdo, $table, 'user_id')) {
            return;
        }
        $st = $pdo->prepare(
            "SELECT IS_NULLABLE FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :tbl AND COLUMN_NAME = 'user_id' LIMIT 1"
        );
        $st->execute([':tbl' => $table]);
        if (strtoupper((string)$st->fetchColumn()) !== 'YES') {
            if (pfgDbForeignKeyExists($pdo, $table, $fkName)) {
                $pdo->exec(sprintf('ALTER TABLE `%s` DROP FOREIGN KEY `%s`', $table, $fkName));
            }
            $pdo->exec(sprintf('ALTER TABLE `%s` MODIFY COLUMN `user_id` CHAR(36) NULL DEFAULT NULL', $table));
            $changes['columnsModified'][] = "{$table}.user_id -> NULLABLE";
        }
        if (!pfgDbForeignKeyExists($pdo, $table, $fkName)) {
            pfgDbEnsureForeignKey($pdo, $table, $fkName, 'user_id', 'users', 'id', 'SET NULL', 'CASCADE');
        }
    };
    $makeNullableUserId('qr_credentials', 'fk_qr_cred_user');
    $makeNullableUserId('checkins', 'fk_checkins_user');

    // 3. Add webhook idempotency index on payment_transactions
    if (pfgDbTableExists($pdo, 'payment_transactions') && pfgDbColumnExists($pdo, 'payment_transactions', 'webhook_event_id')) {
        if (pfgDbEnsureIndex($pdo, 'payment_transactions', 'idx_payment_tx_webhook_event', '`webhook_event_id`', false)) {
            $changes['indexesAdded'][] = 'payment_transactions.idx_payment_tx_webhook_event';
        }
    }

    // 4. Update festival_editions dates (28–30 January 2027) & tagline
    if (pfgDbTableExists($pdo, 'festival_editions')) {
        $pdo->prepare("
            UPDATE festival_editions
            SET start_date = '2027-01-28 09:00:00',
                end_date = '2027-01-30 20:30:00',
                registration_closes_at = '2027-01-27 23:59:59',
                tagline = 'Celebrating Ability, Building an Inclusive Gujarat',
                updated_at = :now
            WHERE slug = :slug
        ")->execute([':now' => $now, ':slug' => FESTIVAL_EDITION_SLUG]);
        $changes['dataUpdated'][] = 'festival_editions dates -> 28-30 Jan 2027';
    }

    // 5. Ensure EXHIBITOR registration category exists & update public active set (ATTENDEE + EXHIBITOR)
    if (pfgDbTableExists($pdo, 'registration_categories')) {
        $edStmt = $pdo->prepare('SELECT id FROM festival_editions WHERE slug = :slug LIMIT 1');
        $edStmt->execute([':slug' => FESTIVAL_EDITION_SLUG]);
        $editionId = (string)($edStmt->fetchColumn() ?: '00000000-0000-4000-8000-000000002027');

        $exhCheck = $pdo->prepare("SELECT COUNT(*) FROM registration_categories WHERE edition_id = :eid AND UPPER(code) = 'EXHIBITOR'");
        $exhCheck->execute([':eid' => $editionId]);
        if ((int)$exhCheck->fetchColumn() === 0) {
            $hasTier = pfgDbColumnExists($pdo, 'registration_categories', 'category_tier');
            if ($hasTier) {
                $pdo->prepare("
                    INSERT INTO registration_categories
                    (id, edition_id, code, category_tier, name, description, requires_approval, requires_payment, fee_amount_inr, is_active, display_order, created_at)
                    VALUES (:id, :eid, 'EXHIBITOR', 'PRIMARY', 'Exhibitor', 'Exhibition stall registration for NGO, Assistive Technology, and Startup pavilions.', 0, 0, 0, 1, 2, :now)
                ")->execute([':id' => uuid4(), ':eid' => $editionId, ':now' => $now]);
            } else {
                $pdo->prepare("
                    INSERT INTO registration_categories
                    (id, edition_id, code, name, description, requires_approval, requires_payment, fee_amount_inr, is_active, display_order, created_at)
                    VALUES (:id, :eid, 'EXHIBITOR', 'Exhibitor', 'Exhibition stall registration for NGO, Assistive Technology, and Startup pavilions.', 0, 0, 0, 1, 2, :now)
                ")->execute([':id' => uuid4(), ':eid' => $editionId, ':now' => $now]);
            }
            $changes['dataUpdated'][] = 'registration_categories.EXHIBITOR inserted';
        } else {
            $pdo->prepare("UPDATE registration_categories SET is_active = 1 WHERE edition_id = :eid AND UPPER(code) = 'EXHIBITOR'")
                ->execute([':eid' => $editionId]);
        }

        $pdo->prepare("UPDATE registration_categories SET name = 'Delegate', is_active = 1 WHERE edition_id = :eid AND UPPER(code) = 'ATTENDEE'")
            ->execute([':eid' => $editionId]);
        $pdo->prepare("UPDATE registration_categories SET is_active = 0 WHERE edition_id = :eid AND UPPER(code) IN ('VOLUNTEER', 'SLI')")
            ->execute([':eid' => $editionId]);
        $changes['dataUpdated'][] = 'registration_categories public set -> ATTENDEE (Delegate) + EXHIBITOR';
    }

    // 6. Update system_settings for 28–30 Jan attendance dates & temporary public FAQ hide flag
    if (pfgDbTableExists($pdo, 'system_settings')) {
        $upsertSetting = static function (string $key, string $val) use ($pdo, $now): void {
            $chk = $pdo->prepare('SELECT COUNT(*) FROM system_settings WHERE `key` = :k');
            $chk->execute([':k' => $key]);
            if ((int)$chk->fetchColumn() > 0) {
                $pdo->prepare('UPDATE system_settings SET `value` = :v, updated_at = :now WHERE `key` = :k')
                    ->execute([':k' => $key, ':v' => $val, ':now' => $now]);
            } else {
                $pdo->prepare('INSERT INTO system_settings (id, `key`, `value`, updated_at) VALUES (:id, :k, :v, :now)')
                    ->execute([':id' => uuid4(), ':k' => $key, ':v' => $val, ':now' => $now]);
            }
        };
        $upsertSetting('attendance.festival_dates', jsonEncode(['dates' => ['2027-01-28', '2027-01-29', '2027-01-30']]));
        $upsertSetting('public_faqs_enabled', '0');
        $changes['dataUpdated'][] = 'system_settings attendance.festival_dates & public_faqs_enabled=0';
    }

    return $changes;
};
