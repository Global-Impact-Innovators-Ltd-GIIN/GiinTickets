<?php
// GIIN Ticketing System - database schema.
// One definition drives both MySQL DDL (deploy) and SQLite DDL (smoke test).
// Column spec tokens: INT, BIGINT, TINYINT, VARCHAR(n), TEXT, DECIMAL(10,2),
// DATETIME, DATE, AUTO (autoincrement primary key), NOTNULL, NULL,
// DEFAULT <value>, GENERATED ALWAYS AS (<expression>) VIRTUAL (a generated
// column; the expression may only use other columns of the same row).
// Referential integrity is enforced by the application.
// No em dashes or en dashes in this file.

namespace GTS\Lib;

class Schema
{
    public static function tables(): array
    {
        return [
            'workspaces' => [
                'cols' => [
                    'id' => 'INT AUTO',
                    'name' => 'VARCHAR(200) NOTNULL',
                    'slug' => 'VARCHAR(100) NOTNULL',
                    'logo_path' => 'VARCHAR(255) NULL',
                    'plan' => 'VARCHAR(50) NOTNULL DEFAULT \'standard\'',
                    'status' => 'VARCHAR(20) NOTNULL DEFAULT \'active\'',
                    'contact_name' => 'VARCHAR(200) NULL',
                    'contact_email' => 'VARCHAR(200) NULL',
                    'contact_phone' => 'VARCHAR(50) NULL',
                    'created_at' => 'DATETIME NOTNULL',
                ],
                'unique' => [['slug']],
                'indexes' => [['status']],
            ],
            'users' => [
                'cols' => [
                    'id' => 'INT AUTO',
                    'workspace_id' => 'INT NULL',
                    'name' => 'VARCHAR(200) NOTNULL',
                    'email' => 'VARCHAR(200) NOTNULL',
                    'password_hash' => 'VARCHAR(255) NOTNULL',
                    'role' => 'VARCHAR(30) NOTNULL',
                    'status' => 'VARCHAR(20) NOTNULL DEFAULT \'active\'',
                    'last_login_at' => 'DATETIME NULL',
                    'created_at' => 'DATETIME NOTNULL',
                ],
                'unique' => [['email']],
                'indexes' => [['workspace_id'], ['role']],
            ],
            'venues' => [
                'cols' => [
                    'id' => 'INT AUTO',
                    'workspace_id' => 'INT NOTNULL',
                    'name' => 'VARCHAR(200) NOTNULL',
                    'city' => 'VARCHAR(100) NOTNULL',
                    'capacity' => 'INT NOTNULL DEFAULT 0',
                    'layout_note' => 'TEXT NULL',
                    'created_at' => 'DATETIME NOTNULL',
                ],
                'indexes' => [['workspace_id']],
            ],
            'sections' => [
                'cols' => [
                    'id' => 'INT AUTO',
                    'venue_id' => 'INT NOTNULL',
                    'name' => 'VARCHAR(100) NOTNULL',
                    'side' => 'VARCHAR(20) NOTNULL',
                    'sort' => 'INT NOTNULL DEFAULT 0',
                ],
                'indexes' => [['venue_id']],
            ],
            'gates' => [
                'cols' => [
                    'id' => 'INT AUTO',
                    'venue_id' => 'INT NOTNULL',
                    'section_id' => 'INT NOTNULL',
                    'gate_number' => 'INT NOTNULL',
                    'label' => 'VARCHAR(100) NOTNULL',
                    'side' => 'VARCHAR(20) NOTNULL',
                    'seat_count' => 'INT NOTNULL DEFAULT 0',
                    'rows_json' => 'TEXT NOTNULL DEFAULT \'[]\'',
                ],
                'unique' => [['venue_id', 'gate_number']],
                'indexes' => [['venue_id'], ['section_id']],
            ],
            'seats' => [
                'cols' => [
                    'id' => 'INT AUTO',
                    'gate_id' => 'INT NOTNULL',
                    'section_id' => 'INT NOTNULL',
                    'row_label' => 'VARCHAR(5) NOTNULL',
                    'seat_number' => 'INT NOTNULL',
                    'accessible' => 'TINYINT NOTNULL DEFAULT 0',
                ],
                'unique' => [['gate_id', 'row_label', 'seat_number']],
                'indexes' => [['gate_id'], ['section_id', 'row_label']],
            ],
            'leagues' => [
                'cols' => [
                    'id' => 'INT AUTO',
                    'workspace_id' => 'INT NOTNULL',
                    'name' => 'VARCHAR(200) NOTNULL',
                    'season' => 'VARCHAR(50) NOTNULL DEFAULT \'2026/27\'',
                    'status' => 'VARCHAR(20) NOTNULL DEFAULT \'hidden\'',
                    'starts_at' => 'DATE NULL',
                    'ends_at' => 'DATE NULL',
                    'created_at' => 'DATETIME NOTNULL',
                ],
                'indexes' => [['workspace_id'], ['status']],
            ],
            'games' => [
                'cols' => [
                    'id' => 'INT AUTO',
                    'league_id' => 'INT NOTNULL',
                    'workspace_id' => 'INT NOTNULL',
                    'venue_id' => 'INT NOTNULL',
                    'home_team' => 'VARCHAR(100) NOTNULL',
                    'away_team' => 'VARCHAR(100) NOTNULL',
                    'home_flag' => 'VARCHAR(10) NULL',
                    'away_flag' => 'VARCHAR(10) NULL',
                    'photo_path' => 'VARCHAR(255) NULL',
                    'starts_at' => 'DATETIME NOTNULL',
                    // Gates open time for the game, when the Ministry
                    // supplies one. NULL means the time is not known
                    // yet, and the event page shows no gates open chip
                    // rather than guessing a time.
                    'gates_open_at' => 'DATETIME NULL',
                    'stage' => 'VARCHAR(50) NOTNULL DEFAULT \'Group stage\'',
                    // Sport of the game: football or kickball. NULL
                    // for games imported before the sport was tracked.
                    // The events list filters on this column.
                    'sport' => 'VARCHAR(20) NULL',
                    'status' => 'VARCHAR(20) NOTNULL DEFAULT \'hidden\'',
                    'created_at' => 'DATETIME NOTNULL',
                ],
                'indexes' => [['league_id'], ['workspace_id'], ['starts_at'], ['status']],
            ],
            'game_sections' => [
                'cols' => [
                    'id' => 'INT AUTO',
                    'game_id' => 'INT NOTNULL',
                    'section_id' => 'INT NOTNULL',
                    'price' => 'DECIMAL(10,2) NOTNULL DEFAULT 0.00',
                    'currency' => 'VARCHAR(10) NOTNULL DEFAULT \'LD\'',
                ],
                'unique' => [['game_id', 'section_id']],
                'indexes' => [['game_id']],
            ],
            'orders' => [
                'cols' => [
                    'id' => 'INT AUTO',
                    'order_code' => 'VARCHAR(30) NOTNULL',
                    'buyer_name' => 'VARCHAR(200) NOTNULL',
                    'buyer_email' => 'VARCHAR(200) NOTNULL',
                    'buyer_phone' => 'VARCHAR(50) NOTNULL',
                    'game_id' => 'INT NOTNULL',
                    'total_amount' => 'DECIMAL(10,2) NOTNULL DEFAULT 0.00',
                    'currency' => 'VARCHAR(10) NOTNULL DEFAULT \'LD\'',
                    'payment_method' => 'VARCHAR(30) NOTNULL',
                    'payment_ref' => 'VARCHAR(100) NULL',
                    'status' => 'VARCHAR(20) NOTNULL DEFAULT \'pending\'',
                    'created_at' => 'DATETIME NOTNULL',
                ],
                'unique' => [['order_code']],
                'indexes' => [['game_id'], ['buyer_email'], ['status'], ['created_at']],
            ],
            'tickets' => [
                'cols' => [
                    'id' => 'INT AUTO',
                    'order_id' => 'INT NOTNULL',
                    'game_id' => 'INT NOTNULL',
                    'ticket_code' => 'VARCHAR(30) NOTNULL',
                    'qr_signature' => 'VARCHAR(128) NOTNULL',
                    'gate_id' => 'INT NOTNULL',
                    'seat_id' => 'INT NOTNULL',
                    'section_id' => 'INT NOTNULL',
                    'row_label' => 'VARCHAR(5) NOTNULL',
                    'seat_number' => 'INT NOTNULL',
                    'ticket_type' => 'VARCHAR(30) NOTNULL',
                    'price' => 'DECIMAL(10,2) NOTNULL DEFAULT 0.00',
                    'status' => 'VARCHAR(20) NOTNULL DEFAULT \'valid\'',
                    // seat_key is the seat a ticket occupies: the seat id
                    // while the ticket is valid, used, reserved or
                    // refunded, and NULL once the refund is paid. The
                    // unique index on (game_id, seat_key) is the
                    // double-booking backstop: two live tickets can never
                    // hold one seat, but a refunded and paid ticket frees
                    // its seat for resale, because NULL never collides.
                    'seat_key' => 'INT GENERATED ALWAYS AS (CASE WHEN status IN (\'valid\',\'used\',\'reserved\',\'refunded\') THEN seat_id ELSE NULL END) VIRTUAL',
                    'holder_name' => 'VARCHAR(200) NOTNULL',
                    'scanned_at' => 'DATETIME NULL',
                    'scanned_gate_id' => 'INT NULL',
                    'scanned_by' => 'INT NULL',
                    'created_at' => 'DATETIME NOTNULL',
                ],
                'unique' => [['ticket_code'], ['game_id', 'seat_key']],
                'indexes' => [['order_id'], ['game_id'], ['gate_id'], ['status'], ['scanned_at'], ['scanned_by']],
            ],
            'holds' => [
                'cols' => [
                    'id' => 'INT AUTO',
                    'session_key' => 'VARCHAR(64) NOTNULL',
                    'game_id' => 'INT NOTNULL',
                    'seat_id' => 'INT NOTNULL',
                    'expires_at' => 'DATETIME NOTNULL',
                    'created_at' => 'DATETIME NOTNULL',
                ],
                'unique' => [['game_id', 'seat_id']],
                'indexes' => [['session_key'], ['expires_at']],
            ],
            'payments' => [
                'cols' => [
                    'id' => 'INT AUTO',
                    'order_id' => 'INT NOTNULL',
                    'provider' => 'VARCHAR(30) NOTNULL',
                    'provider_ref' => 'VARCHAR(100) NULL',
                    'amount' => 'DECIMAL(10,2) NOTNULL DEFAULT 0.00',
                    'status' => 'VARCHAR(20) NOTNULL DEFAULT \'pending\'',
                    'raw_response' => 'TEXT NULL',
                    'created_at' => 'DATETIME NOTNULL',
                ],
                'indexes' => [['order_id'], ['provider'], ['status']],
            ],
            'resale_listings' => [
                'cols' => [
                    'id' => 'INT AUTO',
                    'ticket_id' => 'INT NOTNULL',
                    'seller_order_id' => 'INT NOTNULL',
                    'price' => 'DECIMAL(10,2) NOTNULL DEFAULT 0.00',
                    'status' => 'VARCHAR(20) NOTNULL DEFAULT \'listed\'',
                    'created_at' => 'DATETIME NOTNULL',
                ],
                'indexes' => [['ticket_id'], ['status']],
            ],
            'transfers' => [
                'cols' => [
                    'id' => 'INT AUTO',
                    'ticket_id' => 'INT NOTNULL',
                    'from_name' => 'VARCHAR(200) NOTNULL',
                    'to_name' => 'VARCHAR(200) NOTNULL',
                    'to_email' => 'VARCHAR(200) NOTNULL',
                    'created_at' => 'DATETIME NOTNULL',
                ],
                'indexes' => [['ticket_id']],
            ],
            'refunds' => [
                'cols' => [
                    'id' => 'INT AUTO',
                    'ticket_id' => 'INT NOTNULL',
                    'reason' => 'VARCHAR(255) NULL',
                    'amount' => 'DECIMAL(10,2) NOTNULL DEFAULT 0.00',
                    'status' => 'VARCHAR(20) NOTNULL DEFAULT \'requested\'',
                    // Paid step: how the money reached the fan, the
                    // payment reference, and when it was marked paid.
                    // Only set once the refund is paid.
                    'paid_method' => 'VARCHAR(50) NULL',
                    'paid_reference' => 'VARCHAR(100) NULL',
                    'paid_at' => 'DATETIME NULL',
                    'created_at' => 'DATETIME NOTNULL',
                ],
                'indexes' => [['ticket_id'], ['status']],
            ],
            'season_passes' => [
                'cols' => [
                    'id' => 'INT AUTO',
                    'workspace_id' => 'INT NOTNULL',
                    'league_id' => 'INT NOTNULL',
                    'buyer_name' => 'VARCHAR(200) NOTNULL',
                    'buyer_email' => 'VARCHAR(200) NOTNULL',
                    'buyer_phone' => 'VARCHAR(50) NOTNULL',
                    'pass_code' => 'VARCHAR(30) NOTNULL',
                    'price' => 'DECIMAL(10,2) NOTNULL DEFAULT 0.00',
                    'status' => 'VARCHAR(20) NOTNULL DEFAULT \'valid\'',
                    'created_at' => 'DATETIME NOTNULL',
                ],
                'unique' => [['pass_code']],
                'indexes' => [['league_id'], ['buyer_email']],
            ],
            'pass_admissions' => [
                'cols' => [
                    'id' => 'INT AUTO',
                    'pass_id' => 'INT NOTNULL',
                    'game_id' => 'INT NOTNULL',
                    'gate_id' => 'INT NOTNULL',
                    'staff_user_id' => 'INT NULL',
                    'scanned_at' => 'DATETIME NOTNULL',
                ],
                'unique' => [['pass_id', 'game_id']],
                'indexes' => [['game_id'], ['pass_id']],
            ],
            'waitlist' => [
                'cols' => [
                    'id' => 'INT AUTO',
                    'game_id' => 'INT NOTNULL',
                    'buyer_name' => 'VARCHAR(200) NOTNULL',
                    'buyer_email' => 'VARCHAR(200) NOTNULL',
                    'buyer_phone' => 'VARCHAR(50) NOTNULL',
                    'seats_wanted' => 'INT NOTNULL DEFAULT 1',
                    'status' => 'VARCHAR(20) NOTNULL DEFAULT \'waiting\'',
                    'created_at' => 'DATETIME NOTNULL',
                ],
                'indexes' => [['game_id'], ['status']],
            ],
            'fixture_imports' => [
                'cols' => [
                    'id' => 'INT AUTO',
                    'workspace_id' => 'INT NOTNULL',
                    'league_id' => 'INT NOTNULL',
                    'filename' => 'VARCHAR(255) NOTNULL',
                    'file_type' => 'VARCHAR(20) NOTNULL',
                    'raw_text' => 'TEXT NULL',
                    'parsed_json' => 'TEXT NULL',
                    'status' => 'VARCHAR(20) NOTNULL DEFAULT \'review\'',
                    'created_at' => 'DATETIME NOTNULL',
                ],
                'indexes' => [['workspace_id'], ['league_id']],
            ],
            'consent_requests' => [
                'cols' => [
                    'id' => 'INT AUTO',
                    'workspace_id' => 'INT NOTNULL',
                    'requested_by' => 'INT NULL',
                    'scope' => 'VARCHAR(100) NOTNULL',
                    'status' => 'VARCHAR(20) NOTNULL DEFAULT \'pending\'',
                    'decided_by' => 'INT NULL',
                    'decided_at' => 'DATETIME NULL',
                    'created_at' => 'DATETIME NOTNULL',
                ],
                'indexes' => [['workspace_id'], ['status']],
            ],
            'audit_log' => [
                'cols' => [
                    'id' => 'INT AUTO',
                    'user_id' => 'INT NULL',
                    'workspace_id' => 'INT NULL',
                    'action' => 'VARCHAR(100) NOTNULL',
                    'entity' => 'VARCHAR(50) NULL',
                    'entity_id' => 'INT NULL',
                    'ip' => 'VARCHAR(45) NULL',
                    'details' => 'TEXT NULL',
                    'created_at' => 'DATETIME NOTNULL',
                ],
                'indexes' => [['workspace_id'], ['user_id'], ['action'], ['created_at']],
            ],
            'settings' => [
                'cols' => [
                    'workspace_id' => 'INT NOTNULL',
                    'setting_key' => 'VARCHAR(100) NOTNULL',
                    'setting_value' => 'TEXT NULL',
                ],
                'unique' => [['workspace_id', 'setting_key']],
            ],
            'outbox' => [
                'cols' => [
                    'id' => 'INT AUTO',
                    'channel' => 'VARCHAR(20) NOTNULL',
                    'recipient' => 'VARCHAR(200) NOTNULL',
                    'subject' => 'VARCHAR(255) NULL',
                    'body' => 'TEXT NOTNULL',
                    'status' => 'VARCHAR(20) NOTNULL DEFAULT \'queued\'',
                    'created_at' => 'DATETIME NOTNULL',
                ],
                'indexes' => [['channel'], ['status'], ['recipient']],
            ],
            'phone_codes' => [
                'cols' => [
                    'id' => 'INT AUTO',
                    'phone' => 'VARCHAR(50) NOTNULL',
                    'purpose' => 'VARCHAR(30) NOTNULL DEFAULT \'wallet\'',
                    'code_hash' => 'VARCHAR(64) NOTNULL',
                    'expires_at' => 'DATETIME NOTNULL',
                    'attempts' => 'INT NOTNULL DEFAULT 0',
                    'used_at' => 'DATETIME NULL',
                    'created_at' => 'DATETIME NOTNULL',
                ],
                'indexes' => [['phone'], ['expires_at']],
            ],
            'email_codes' => [
                'cols' => [
                    'id' => 'INT AUTO',
                    'email' => 'VARCHAR(200) NOTNULL',
                    'purpose' => 'VARCHAR(30) NOTNULL DEFAULT \'wallet\'',
                    'code_hash' => 'VARCHAR(64) NOTNULL',
                    'expires_at' => 'DATETIME NOTNULL',
                    'attempts' => 'INT NOTNULL DEFAULT 0',
                    'used_at' => 'DATETIME NULL',
                    'created_at' => 'DATETIME NOTNULL',
                ],
                'indexes' => [['email'], ['expires_at']],
            ],
            'flags' => [
                'cols' => [
                    'id' => 'INT AUTO',
                    'code' => 'VARCHAR(10) NOTNULL',
                    'name' => 'VARCHAR(100) NOTNULL',
                    'image_path' => 'VARCHAR(255) NULL',
                    'created_at' => 'DATETIME NOTNULL',
                    'updated_at' => 'DATETIME NULL',
                ],
                'indexes' => [['code']],
                'unique' => [['code']],
            ],
        ];
    }

    /** Translate one column spec to the target driver. */
    private static function columnSql(string $name, string $spec, string $driver): string
    {
        $tokens = preg_split('/\s+/', trim($spec));
        $type = strtoupper(array_shift($tokens));
        $isAuto = in_array('AUTO', $tokens, true);
        $notNull = in_array('NOTNULL', $tokens, true);
        $isNull = in_array('NULL', $tokens, true);
        $default = null;
        foreach ($tokens as $i => $t) {
            if ($t === 'DEFAULT') {
                // The value is everything after DEFAULT, so a value with a
                // space in it (for example 'Group stage') stays whole.
                $default = implode(' ', array_slice($tokens, $i + 1));
                break;
            }
        }
        // A generated column: the spec is "<type> GENERATED ALWAYS AS
        // (<expression>) VIRTUAL". The expression is taken whole from
        // the spec, never re-split, because it holds spaces and quotes.
        if (preg_match('/^(\S+)\s+(GENERATED\s+.*)$/s', trim($spec), $gm)) {
            $genType = strtoupper($gm[1]);
            $genExpr = $gm[2];
            if ($driver === 'sqlite') {
                $genMap = ['INT' => 'INTEGER', 'BIGINT' => 'INTEGER', 'TINYINT' => 'INTEGER'];
                if (isset($genMap[$genType])) {
                    $genType = $genMap[$genType];
                }
                return '"' . $name . '" ' . $genType . ' ' . $genExpr;
            }
            return '`' . $name . '` ' . $genType . ' ' . $genExpr;
        }
        if ($driver === 'sqlite') {
            if ($isAuto) {
                return '"' . $name . '" INTEGER PRIMARY KEY AUTOINCREMENT';
            }
            $map = [
                'INT' => 'INTEGER', 'BIGINT' => 'INTEGER', 'TINYINT' => 'INTEGER',
                'DATETIME' => 'TEXT', 'DATE' => 'TEXT',
            ];
            if (isset($map[$type])) {
                $type = $map[$type];
            } elseif (strpos($type, 'DECIMAL') === 0) {
                $type = str_replace('DECIMAL', 'NUMERIC', $type);
            }
            $sql = '"' . $name . '" ' . $type;
            $sql .= $notNull ? ' NOT NULL' : ($isNull ? '' : ' NOT NULL');
            if ($default !== null) {
                $sql .= ' DEFAULT ' . $default;
            }
            return $sql;
        }
        // MySQL
        if ($isAuto) {
            return '`' . $name . '` INT NOT NULL AUTO_INCREMENT PRIMARY KEY';
        }
        $sql = '`' . $name . '` ' . $type;
        $sql .= $notNull ? ' NOT NULL' : ($isNull ? ' NULL' : ' NOT NULL');
        if ($default !== null) {
            $sql .= ' DEFAULT ' . $default;
        }
        return $sql;
    }

    /** Full DDL for one driver: mysql or sqlite. */
    public static function ddl(string $driver): array
    {
        $out = [];
        foreach (self::tables() as $table => $def) {
            $cols = [];
            foreach ($def['cols'] as $name => $spec) {
                $cols[] = '  ' . self::columnSql($name, $spec, $driver);
            }
            if ($driver === 'mysql') {
                $out[] = 'CREATE TABLE IF NOT EXISTS `' . $table . "` (\n" . implode(",\n", $cols) . "\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;";
            } else {
                $out[] = 'CREATE TABLE IF NOT EXISTS "' . $table . "\" (\n" . implode(",\n", $cols) . "\n);";
            }
            foreach ($def['unique'] ?? [] as $i => $colsU) {
                $idx = $table . '_uniq_' . $i;
                $list = implode(', ', array_map(fn($c) => $driver === 'mysql' ? '`' . $c . '`' : '"' . $c . '"', $colsU));
                $out[] = 'CREATE UNIQUE INDEX ' . $idx . ' ON ' . ($driver === 'mysql' ? '`' . $table . '`' : '"' . $table . '"') . ' (' . $list . ');';
            }
            foreach ($def['indexes'] ?? [] as $i => $colsI) {
                $idx = $table . '_idx_' . $i;
                $list = implode(', ', array_map(fn($c) => $driver === 'mysql' ? '`' . $c . '`' : '"' . $c . '"', $colsI));
                $out[] = 'CREATE INDEX ' . $idx . ' ON ' . ($driver === 'mysql' ? '`' . $table . '`' : '"' . $table . '"') . ' (' . $list . ');';
            }
        }
        return $out;
    }

    /** Create all tables on the given connection. Safe to run twice: tables
     * use IF NOT EXISTS and existing indexes are skipped. */
    public static function install(\PDO $pdo, string $driver): void
    {
        foreach (self::ddl($driver) as $sql) {
            if (preg_match('/^CREATE (?:UNIQUE )?INDEX (\S+) ON/i', $sql, $m)) {
                if (self::indexExists($pdo, $driver, $m[1])) {
                    continue;
                }
            }
            $pdo->exec($sql);
        }
        self::ensureAddedColumns($pdo, $driver);
        self::ensureTicketSeatKeyIndex($pdo, $driver);
    }

    /**
     * Columns added after the first install. CREATE TABLE IF NOT EXISTS
     * does not add a column to a table that already exists, so each
     * added column is checked and added here. Safe to run twice, and
     * safe on a live install: it only adds missing columns, never
     * drops or rewrites anything. tools/migrate.php runs this step
     * alone for upgrades.
     */
    private static function ensureAddedColumns(\PDO $pdo, string $driver): void
    {
        $added = [
            'games' => [
                'photo_path' => 'VARCHAR(255) NULL',
                'gates_open_at' => 'DATETIME NULL',
                'sport' => 'VARCHAR(20) NULL',
            ],
            'tickets' => [
                'scanned_by' => 'INT NULL',
                'seat_key' => 'INT GENERATED ALWAYS AS (CASE WHEN status IN (\'valid\',\'used\',\'reserved\',\'refunded\') THEN seat_id ELSE NULL END) VIRTUAL',
            ],
            'refunds' => [
                'paid_method' => 'VARCHAR(50) NULL',
                'paid_reference' => 'VARCHAR(100) NULL',
                'paid_at' => 'DATETIME NULL',
            ],
        ];
        foreach ($added as $table => $cols) {
            foreach ($cols as $name => $spec) {
                if (self::columnExists($pdo, $driver, $table, $name)) {
                    continue;
                }
                $col = self::columnSql($name, $spec, $driver);
                $q = $driver === 'mysql' ? '`' . $table . '`' : '"' . $table . '"';
                $pdo->exec('ALTER TABLE ' . $q . ' ADD COLUMN ' . $col);
            }
        }
    }

    /**
     * The tickets unique index changed from (game_id, seat_id) to
     * (game_id, seat_key): a refunded and paid ticket frees its seat,
     * so the old index would block every resale. The new index still
     * blocks two live tickets for one seat, because seat_key is the
     * seat id while the ticket occupies it and NULL once the refund
     * is paid. On a database built before this change, the old index
     * is dropped and the new one created. Safe to run twice, and it
     * cannot fail on existing data: the old index already forbade
     * two rows sharing one seat.
     */
    private static function ensureTicketSeatKeyIndex(\PDO $pdo, string $driver): void
    {
        if (!self::columnExists($pdo, $driver, 'tickets', 'seat_key')) {
            return;
        }
        $cols = self::indexColumns($pdo, $driver, 'tickets_uniq_1');
        if ($cols === ['game_id', 'seat_key']) {
            return;
        }
        if ($cols !== []) {
            if ($driver === 'mysql') {
                $pdo->exec('DROP INDEX `tickets_uniq_1` ON `tickets`');
            } else {
                $pdo->exec('DROP INDEX "tickets_uniq_1"');
            }
        }
        if ($driver === 'mysql') {
            $pdo->exec('CREATE UNIQUE INDEX `tickets_uniq_1` ON `tickets` (`game_id`, `seat_key`)');
        } else {
            $pdo->exec('CREATE UNIQUE INDEX "tickets_uniq_1" ON "tickets" ("game_id", "seat_key")');
        }
    }

    /** Column names of one index, in index order. Empty when missing. */
    private static function indexColumns(\PDO $pdo, string $driver, string $index): array
    {
        if ($driver === 'sqlite') {
            $rows = $pdo->query('PRAGMA index_info("' . $index . '")')->fetchAll();
            usort($rows, fn($a, $b) => (int) $a['seqno'] <=> (int) $b['seqno']);
            return array_map(fn($r) => (string) $r['name'], $rows);
        }
        $stmt = $pdo->prepare(
            "SELECT column_name FROM information_schema.statistics WHERE table_schema = DATABASE() AND index_name = ? ORDER BY seq_in_index"
        );
        $stmt->execute([$index]);
        return array_map(fn($r) => (string) $r['column_name'], $stmt->fetchAll());
    }

    private static function columnExists(\PDO $pdo, string $driver, string $table, string $column): bool
    {
        if ($driver === 'sqlite') {
            // table_xinfo, not table_info: table_info hides generated
            // columns, so a generated column such as seat_key would
            // look missing and the migration would try to add it twice.
            $rows = $pdo->query('PRAGMA table_xinfo("' . $table . '")')->fetchAll();
            foreach ($rows as $r) {
                if (($r['name'] ?? '') === $column) {
                    return true;
                }
            }
            return false;
        }
        $stmt = $pdo->prepare(
            "SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ? LIMIT 1"
        );
        $stmt->execute([$table, $column]);
        return $stmt->fetch() !== false;
    }

    private static function indexExists(\PDO $pdo, string $driver, string $index): bool
    {
        if ($driver === 'sqlite') {
            $row = $pdo->query(
                "SELECT 1 FROM sqlite_master WHERE type = 'index' AND name = " . $pdo->quote($index)
            )->fetch();
            return $row !== false;
        }
        $stmt = $pdo->prepare(
            "SELECT 1 FROM information_schema.statistics WHERE table_schema = DATABASE() AND index_name = ? LIMIT 1"
        );
        $stmt->execute([$index]);
        return $stmt->fetch() !== false;
    }

    /** SKD gate plan: gate number, section, side, seats. Sums to 22,000. */
    public static function skdGates(): array
    {
        return [
            ['gate' => 1,  'section' => 'Around the Field', 'side' => 'west',  'seats' => 1000],
            ['gate' => 2,  'section' => 'Around the Field', 'side' => 'west',  'seats' => 1000],
            ['gate' => 3,  'section' => 'Main Grandstand',  'side' => 'west',  'seats' => 1100],
            ['gate' => 4,  'section' => 'Main Grandstand',  'side' => 'west',  'seats' => 1100],
            ['gate' => 5,  'section' => 'Main Grandstand',  'side' => 'west',  'seats' => 1100],
            ['gate' => 6,  'section' => 'Main Grandstand',  'side' => 'west',  'seats' => 1100],
            ['gate' => 7,  'section' => 'Popular Stand',    'side' => 'east',  'seats' => 1500],
            ['gate' => 8,  'section' => 'Popular Stand',    'side' => 'east',  'seats' => 1500],
            ['gate' => 9,  'section' => 'Popular Stand',    'side' => 'east',  'seats' => 1500],
            ['gate' => 10, 'section' => 'Popular Stand',    'side' => 'east',  'seats' => 1500],
            ['gate' => 11, 'section' => 'Popular Stand',    'side' => 'east',  'seats' => 1500],
            ['gate' => 12, 'section' => 'Main Grandstand',  'side' => 'north', 'seats' => 1200],
            ['gate' => 13, 'section' => 'VIP Stand',        'side' => 'north', 'seats' => 600],
            ['gate' => 14, 'section' => 'VIP Stand',        'side' => 'north', 'seats' => 600],
            ['gate' => 15, 'section' => 'Main Grandstand',  'side' => 'north', 'seats' => 1200],
            ['gate' => 16, 'section' => 'Around the Field', 'side' => 'south', 'seats' => 1125],
            ['gate' => 17, 'section' => 'Around the Field', 'side' => 'south', 'seats' => 1125],
            ['gate' => 18, 'section' => 'Around the Field', 'side' => 'south', 'seats' => 1125],
            ['gate' => 19, 'section' => 'Around the Field', 'side' => 'south', 'seats' => 1125],
        ];
    }

    /** Rows A to H, seats spread evenly across the rows. */
    public static function rowsForGate(int $seatCount): array
    {
        $rows = ['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H'];
        $base = intdiv($seatCount, 8);
        $rem = $seatCount % 8;
        $out = [];
        foreach ($rows as $i => $r) {
            $out[$r] = $base + ($i < $rem ? 1 : 0);
        }
        return $out;
    }
}
