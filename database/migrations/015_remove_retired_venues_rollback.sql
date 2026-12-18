-- Rollback for 015_remove_retired_venues.php
-- Data cleanup of retired festival venues is intentionally non-reversible;
-- restore from pre-migration backup if historical retired venue rows are needed.
SELECT 1;
