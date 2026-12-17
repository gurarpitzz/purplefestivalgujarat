-- Rollback for 014_exhibitor_qr_dates_28_30_jan.php
-- Note: Preserves exhibitor_applications data unless explicitly dropped by DBA.
UPDATE `festival_editions`
SET `start_date` = '2027-01-21 09:00:00',
    `end_date` = '2027-01-23 20:30:00',
    `registration_closes_at` = '2027-01-20 23:59:59'
WHERE `slug` = 'gujarat-2027';

UPDATE `system_settings`
SET `value` = '1'
WHERE `key` = 'public_faqs_enabled';
