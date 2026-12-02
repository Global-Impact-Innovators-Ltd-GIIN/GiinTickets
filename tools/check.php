<?php
// GIIN Ticketing System - CLI health check.
// Usage: php tools/check.php
// Prints one line per check with PASS or FAIL and exits 0 only when
// every check passes. Checks: config present, database reachable, all
// tables exist, seat uniqueness is zero, QR renders to a temp file,
// mail test mode writes to the outbox, storage folders are writable.
// CLI only. No em dashes or en dashes in this file.

declare(strict_types=1);

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit('The health check runs from the command line only.');
}

$checks = [];
$failures = 0;

function gts_check(string $name, bool $ok, string $detail = ''): void
{
    global $checks, $failures;
    $checks[] = ($ok ? 'PASS' : 'FAIL') . ' - ' . $name . ($detail !== '' ? ' (' . $detail . ')' : '');
    if (!$ok) {
        $failures++;
    }
}

$configFile = __DIR__ . '/../config/config.php';
gts_check('config file present (config/config.php)', file_exists($configFile),
    file_exists($configFile) ? '' : 'copy config/config.example.php to config/config.php and fill it in');

if (!file_exists($configFile)) {
    foreach ($checks as $line) {
        echo $line . "\n";
    }
    echo "FAIL: cannot continue without config.\n";
    exit(1);
}

try {
    require __DIR__ . '/../src/bootstrap.php';
} catch (\Throwable $e) {
    gts_check('database reachable', false, $e->getMessage());
    foreach ($checks as $line) {
        echo $line . "\n";
    }
    echo "Result: FAIL (" . $failures . " failed check(s)).\n";
    exit(1);
}

use GTS\Lib\Database;
use GTS\Lib\Mailer;
use GTS\Lib\Qr;
use GTS\Lib\Schema;
use GTS\Lib\Seats;

// Config values that must not be left on their example values.
$secret = (string) (gts_config('app_secret') ?? '');
gts_check('app_secret is set (not the example value)', $secret !== '' && $secret !== 'CHANGE_ME_TO_A_LONG_RANDOM_STRING');

// Database reachable.
$dbOk = false;
try {
    Database::fetchColumn('SELECT 1');
    $dbOk = true;
} catch (\Throwable $e) {
    $dbOk = false;
}
gts_check('database reachable', $dbOk, $dbOk ? (string) gts_config('db')['driver'] : 'check the db values in config/config.php');

if ($dbOk) {
    // All tables exist.
    $driver = Database::driver();
    $missing = [];
    foreach (array_keys(Schema::tables()) as $table) {
        try {
            if ($driver === 'sqlite') {
                $found = Database::fetchColumn("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = ?", [$table]);
            } else {
                $found = Database::fetchColumn("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?", [$table]);
            }
            if ((int) $found === 0) {
                $missing[] = $table;
            }
        } catch (\Throwable $e) {
            $missing[] = $table;
        }
    }
    gts_check('all tables exist (' . count(Schema::tables()) . ' expected)', count($missing) === 0,
        count($missing) === 0 ? '' : 'missing: ' . implode(', ', $missing) . '. Run php tools/install.php.');

    // Seat uniqueness is zero for every venue.
    if (count($missing) === 0) {
        $venues = Database::fetchAll('SELECT id, name FROM venues');
        $worst = 0;
        $worstName = '';
        foreach ($venues as $venue) {
            $dups = Seats::checkUniqueness((int) $venue['id']);
            if ($dups > $worst) {
                $worst = $dups;
                $worstName = (string) $venue['name'];
            }
        }
        gts_check('seat uniqueness is zero (no duplicate gate, row, seat)', $worst === 0,
            $worst === 0 ? count($venues) . ' venue(s) checked' : $worst . ' duplicate(s) in ' . $worstName);
    } else {
        gts_check('seat uniqueness is zero (no duplicate gate, row, seat)', false, 'skipped, tables are missing');
    }
} else {
    gts_check('all tables exist', false, 'skipped, database is not reachable');
    gts_check('seat uniqueness is zero (no duplicate gate, row, seat)', false, 'skipped, database is not reachable');
}

// QR renders to a temp file.
$qrOk = false;
$qrPath = sys_get_temp_dir() . '/gts_check_qr_' . getmypid() . '.png';
try {
    $qrOk = Qr::toFile('GTS1:HEALTHCHECK:' . hash_hmac('sha256', 'HEALTHCHECK', $secret), $qrPath);
} catch (\Throwable $e) {
    $qrOk = false;
}
if (file_exists($qrPath)) {
    @unlink($qrPath);
}
gts_check('QR code renders to a file', $qrOk);

// Mail test mode writes to the outbox.
$mail = gts_config('mail') ?? [];
$mailMode = (string) ($mail['mode'] ?? 'test');
if ($mailMode === 'test') {
    $mailOk = false;
    try {
        $before = (int) Database::fetchColumn("SELECT COUNT(*) FROM outbox WHERE recipient = 'healthcheck@example.test'");
        Mailer::send('healthcheck@example.test', 'GIIN Tickets health check', '<p>Health check message.</p>');
        $after = (int) Database::fetchColumn("SELECT COUNT(*) FROM outbox WHERE recipient = 'healthcheck@example.test'");
        $mailOk = $after > $before;
    } catch (\Throwable $e) {
        $mailOk = false;
    }
    gts_check('mail test mode writes to the outbox', $mailOk, 'mode=test, no real mail is sent');
} else {
    $host = (string) ($mail['host'] ?? '');
    gts_check('mail is configured for live mode (no test send made)', $host !== '', 'mode=' . $mailMode . ', host ' . ($host === '' ? 'is empty' : 'is set'));
}

// Storage folders exist and are writable.
$storageOk = true;
$storageBad = [];
foreach (['storage/outbox', 'storage/uploads', 'storage/logs'] as $dir) {
    $full = __DIR__ . '/../' . $dir;
    if (!is_dir($full)) {
        mkdir($full, 0770, true);
    }
    if (!is_writable($full)) {
        $storageOk = false;
        $storageBad[] = $dir;
    }
}
gts_check('storage folders are writable (outbox, uploads, logs)', $storageOk,
    $storageOk ? '' : 'not writable: ' . implode(', ', $storageBad));

foreach ($checks as $line) {
    echo $line . "\n";
}
if ($failures === 0) {
    echo "Result: PASS, all checks passed.\n";
    exit(0);
}
echo 'Result: FAIL (' . $failures . ' failed check(s)).' . "\n";
exit(1);
