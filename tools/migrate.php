<?php
// GIIN Ticketing System - CLI schema migration for upgrades.
// Usage: php tools/migrate.php
// Applies schema updates to an existing install without touching any
// data: it runs Schema::install(), which creates missing tables and
// adds missing columns, and never drops or rewrites anything. Safe to
// run twice. Run this after every code update on the live server,
// before the new code is used. CLI only.
// No em dashes or en dashes in this file.

declare(strict_types=1);

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit('The migration runs from the command line only.');
}

require __DIR__ . '/../src/bootstrap.php';

use GTS\Lib\Database;
use GTS\Lib\Schema;

$config = gts_config();
$driver = $config['db']['driver'] ?? 'sqlite';
try {
    Schema::install(Database::pdo(), $driver);
    echo "Migration done. Schema is up to date (" . count(Schema::tables()) . " tables).\n";
    exit(0);
} catch (\Throwable $e) {
    fwrite(STDERR, 'Migration failed: ' . $e->getMessage() . "\n");
    exit(1);
}
