<?php
declare(strict_types=1);

/**
 * Purple Festival Gujarat 2027 — Migration 016:
 *   - Preserves all scheduled events formerly linked to Sama Indoor Stadium / Sama University
 *     and updates their venue label to 'TBC (To Be Confirmed)' / 'MSU Baroda & TBC (To Be Confirmed)'
 *   - Adds GSFC University, Vadodara (official logo /assets/logos/gsfc-university.png) as a
 *     published Venue Partner and festival venue (100% idempotent across MySQL/MariaDB/SQLite).
 */

return static function (PDO $pdo): array {
    return pfgEnsureGsfcVenuePartner($pdo);
};
