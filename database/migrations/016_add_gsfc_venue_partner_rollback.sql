-- Rollback for Migration 016 (GSFC University Venue Partner & TBC venue updates)
DELETE FROM `partners` WHERE `id` = '61000000-0000-4000-8000-000000000012';
DELETE FROM `organizations` WHERE `id` = '60000000-0000-4000-8000-000000000012';
DELETE FROM `venues` WHERE `id` = '30000000-0000-4000-8000-000000000004';
