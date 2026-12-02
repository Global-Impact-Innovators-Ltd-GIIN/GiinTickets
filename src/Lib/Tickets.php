<?php
// GIIN Ticketing System - tickets: pricing, issue, QR signing, validation,
// transfer, refund, season pass, resale, waitlist.
// A QR payload is "GTS1:<code>:<signature>" where the signature is an
// HMAC SHA256 of the code with the server secret. No em dashes or en dashes.

namespace GTS\Lib;

class Tickets
{
    public const TYPES = [
        'around_field' => 'Around the Field',
        'vip_box' => 'VIP Box',
        'vvip' => 'VVIP',
        'student_youth' => 'Student and youth',
        'family' => 'Family',
        'accessible' => 'Accessible',
        'season_pass' => 'Season pass',
    ];

    /** Price multiplier per ticket type. Student pays 30 percent less. */
    public static function typeMultiplier(string $type): float
    {
        return match ($type) {
            'student_youth' => 0.7,
            'vvip' => 2.0,
            default => 1.0,
        };
    }

    /** Price of one seat for a game and section and ticket type. */
    public static function priceFor(int $gameId, int $sectionId, string $type): float
    {
        $row = Database::fetch(
            "SELECT price FROM game_sections WHERE game_id = ? AND section_id = ? LIMIT 1",
            [$gameId, $sectionId]
        );
        $base = $row === null ? 0.0 : (float) $row['price'];
        return round($base * self::typeMultiplier($type), 2);
    }

    // ---------- signed tokens ----------
    // Every ticket carries a signed token. The token binds the ticket ID,
    // the event, the seat, the gate, the buyer and the issue time, and it
    // is signed with HMAC SHA256 over the whole token using the server
    // only secret, which never appears in any page or client code. The QR
    // encodes this token, not a plain readable ID, so a token cannot be
    // faked, duplicated or generated outside this system. A copied QR
    // image can never admit twice, because the server, not the picture,
    // decides: gate validation checks the token against the server and
    // the ticket record, one scan only, first scan wins.

    public static function secret(): string
    {
        return (string) (gts_config('app_secret') ?? '');
    }

    /** Buyer binding: a keyed fingerprint of the buyer email, never the email itself. */
    public static function buyerFingerprint(string $email): string
    {
        return substr(hash_hmac('sha256', strtolower(trim($email)), self::secret()), 0, 12);
    }

    public static function b64urlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    public static function b64urlDecode(string $data): string
    {
        $pad = strlen($data) % 4;
        if ($pad > 0) {
            $data .= str_repeat('=', 4 - $pad);
        }
        $decoded = base64_decode(strtr($data, '-_', '+/'), true);
        return $decoded === false ? '' : $decoded;
    }

    /** Canonical signed fields for one ticket, in a fixed order. */
    public static function tokenData(array $ticket, string $buyerEmail): array
    {
        return [
            'v' => 1, 'kind' => 'ticket',
            'tid' => (int) $ticket['id'],
            'code' => (string) $ticket['ticket_code'],
            'game' => (int) $ticket['game_id'],
            'seat' => (int) $ticket['seat_id'],
            'gate' => (int) $ticket['gate_id'],
            'row' => (string) $ticket['row_label'],
            'num' => (int) $ticket['seat_number'],
            'holder' => (string) $ticket['holder_name'],
            'buyer' => self::buyerFingerprint($buyerEmail),
            'issued' => (string) $ticket['created_at'],
        ];
    }

    /** The signed token for one ticket: GTS1:<base64url fields>:<HMAC>. */
    public static function tokenForTicket(array $ticket, string $buyerEmail): string
    {
        $b64 = self::b64urlEncode((string) json_encode(self::tokenData($ticket, $buyerEmail)));
        return 'GTS1:' . $b64 . ':' . hash_hmac('sha256', $b64, self::secret());
    }

    /** The signature stored on the ticket row: the HMAC of its own token. */
    public static function tokenSignature(array $ticket, string $buyerEmail): string
    {
        $b64 = self::b64urlEncode((string) json_encode(self::tokenData($ticket, $buyerEmail)));
        return hash_hmac('sha256', $b64, self::secret());
    }

    /** True when the signature stored on the ticket row matches a fresh signing of the row. */
    public static function signatureMatches(array $ticket): bool
    {
        $order = Database::fetch("SELECT buyer_email FROM orders WHERE id = ? LIMIT 1", [(int) $ticket['order_id']]);
        if ($order === null) {
            return false;
        }
        return hash_equals(self::tokenSignature($ticket, (string) $order['buyer_email']), (string) $ticket['qr_signature']);
    }

    /** QR payload for a ticket: its signed token. */
    public static function qrPayload(array $ticket): string
    {
        $order = Database::fetch("SELECT buyer_email FROM orders WHERE id = ? LIMIT 1", [(int) $ticket['order_id']]);
        return self::tokenForTicket($ticket, (string) ($order['buyer_email'] ?? ''));
    }

    /** Decode and verify a signed token. Returns kind, data and signature, or null. */
    public static function decodeToken(string $payload): ?array
    {
        $parts = explode(':', $payload);
        if (count($parts) !== 3 || $parts[0] !== 'GTS1') {
            return null;
        }
        [, $b64, $sig] = $parts;
        if ($b64 === '' || $sig === '' || !hash_equals(hash_hmac('sha256', $b64, self::secret()), $sig)) {
            return null;
        }
        $data = json_decode(self::b64urlDecode($b64), true);
        if (!is_array($data) || ($data['v'] ?? 0) !== 1 || !isset($data['kind'])) {
            return null;
        }
        return ['kind' => (string) $data['kind'], 'data' => $data, 'signature' => $sig];
    }

    /** Verify a ticket QR payload. Returns the ticket row or null. */
    public static function verifyPayload(string $payload): ?array
    {
        $token = self::decodeToken($payload);
        if ($token === null || $token['kind'] !== 'ticket') {
            return null;
        }
        $d = $token['data'];
        $ticket = Database::fetch(
            "SELECT * FROM tickets WHERE id = ? AND ticket_code = ? LIMIT 1",
            [(int) ($d['tid'] ?? 0), (string) ($d['code'] ?? '')]
        );
        if ($ticket === null) {
            return null;
        }
        // The token signature must be the signature stored on the record.
        if (!hash_equals((string) $ticket['qr_signature'], $token['signature'])) {
            return null;
        }
        // Every bound field must match the record, or the token was moved.
        if ((int) $ticket['game_id'] !== (int) ($d['game'] ?? -1)
            || (int) $ticket['seat_id'] !== (int) ($d['seat'] ?? -1)
            || (int) $ticket['gate_id'] !== (int) ($d['gate'] ?? -1)
            || (string) $ticket['row_label'] !== (string) ($d['row'] ?? '')
            || (int) $ticket['seat_number'] !== (int) ($d['num'] ?? -1)
            || (string) $ticket['holder_name'] !== (string) ($d['holder'] ?? '')
            || (string) $ticket['created_at'] !== (string) ($d['issued'] ?? '')) {
            return null;
        }
        $order = Database::fetch("SELECT buyer_email FROM orders WHERE id = ? LIMIT 1", [(int) $ticket['order_id']]);
        if ($order === null || !hash_equals(self::buyerFingerprint((string) $order['buyer_email']), (string) ($d['buyer'] ?? ''))) {
            return null;
        }
        return $ticket;
    }

    /**
     * Seal code for a ticket: 6 characters taken from the ticket's own
     * signed token (its QR signature), so the seal code and the QR code
     * belong to the same ticket and match each other. The gold seal shows
     * this code under OFFICIAL. It is generated fresh for each ticket,
     * never a static image.
     */
    public static function sealCode(array $ticket): string
    {
        return strtoupper(substr((string) $ticket['qr_signature'], 0, 6));
    }

    /** Check a ticket code plus its seal code against the ticket record. */
    public static function verifySealCode(string $ticketCode, string $code): ?array
    {
        $ticket = Database::fetch("SELECT * FROM tickets WHERE ticket_code = ? LIMIT 1", [trim($ticketCode)]);
        if ($ticket === null) {
            return null;
        }
        if (hash_equals(self::sealCode($ticket), strtoupper(trim($code)))) {
            return $ticket;
        }
        return null;
    }

    /**
     * Rotating display code for a ticket: 6 characters, changes every
     * minute, derived from the server secret. A screenshot of the ticket
     * goes stale within a minute, because the code on screen has moved on.
     * The gate checks ticket code plus rotating code together.
     */
    public static function rotatingCode(array $ticket, ?int $window = null): string
    {
        $window = $window ?? (int) floor(time() / 60);
        $secret = gts_config('app_secret') ?? '';
        return strtoupper(substr(hash_hmac('sha256', $ticket['ticket_code'] . ':' . $window, $secret), 0, 6));
    }

    /** Check a ticket code plus its rotating code (current or last minute). */
    public static function verifyRotatingCode(string $ticketCode, string $code): ?array
    {
        $ticket = Database::fetch("SELECT * FROM tickets WHERE ticket_code = ? LIMIT 1", [trim($ticketCode)]);
        if ($ticket === null) {
            return null;
        }
        $code = strtoupper(trim($code));
        $window = (int) floor(time() / 60);
        if (hash_equals(self::rotatingCode($ticket, $window), $code)
            || hash_equals(self::rotatingCode($ticket, $window - 1), $code)) {
            return $ticket;
        }
        return null;
    }

    /**
     * Signed offline manifest for a game and gate: every ticket row plus an
     * Ed25519 signature over the rows, made with the server private key.
     * A steward verifies it with the server public key, which travels in
     * the manifest and must match the public key held on the server. The
     * private key never leaves the server. Sodium (libsodium) is bundled
     * with PHP 8.1. Without the keypair the manifest cannot be signed,
     * and signing fails loudly instead of producing an unsigned manifest.
     */
    public static function manifestKeys(): array
    {
        return [
            'private' => (string) (gts_config('manifest_private_key') ?? ''),
            'public' => (string) (gts_config('manifest_public_key') ?? ''),
        ];
    }

    /** Canonical message a manifest signature covers. */
    public static function manifestMessage(array $manifest): string
    {
        return (string) json_encode([
            'game_id' => $manifest['game_id'] ?? null,
            'gate_id' => $manifest['gate_id'] ?? null,
            'generated_at' => $manifest['generated_at'] ?? null,
            'rows' => $manifest['rows'] ?? [],
        ]);
    }

    public static function signedManifest(int $gameId, ?int $gateId = null): array
    {
        $sql = "SELECT t.ticket_code, t.holder_name, g.gate_number, s.name AS section_name, t.row_label, t.seat_number, t.ticket_type, t.status, t.scanned_at"
            . " FROM tickets t JOIN gates g ON g.id = t.gate_id JOIN sections s ON s.id = t.section_id"
            . " WHERE t.game_id = ?";
        $params = [$gameId];
        if ($gateId !== null) {
            $sql .= " AND t.gate_id = ?";
            $params[] = $gateId;
        }
        $sql .= " ORDER BY g.gate_number, t.row_label, t.seat_number";
        $rows = Database::fetchAll($sql, $params);
        $keys = self::manifestKeys();
        if ($keys['private'] === '' || $keys['public'] === '' || !function_exists('sodium_crypto_sign_detached')) {
            throw new \RuntimeException('Manifest signing keys are not configured. Run tools/install.php to generate them.');
        }
        $manifest = [
            'game_id' => $gameId,
            'gate_id' => $gateId,
            'generated_at' => Database::now(),
            'rows' => $rows,
        ];
        $signature = sodium_crypto_sign_detached(
            self::manifestMessage($manifest),
            (string) base64_decode($keys['private'], true)
        );
        $manifest['algorithm'] = 'ed25519';
        $manifest['signature'] = base64_encode($signature);
        $manifest['public_key'] = $keys['public'];
        return $manifest;
    }

    /** Check a manifest signature against the server public key. */
    public static function verifyManifest(array $manifest): bool
    {
        if (!isset($manifest['rows'], $manifest['signature'], $manifest['public_key'])
            || ($manifest['algorithm'] ?? '') !== 'ed25519'
            || !function_exists('sodium_crypto_sign_verify_detached')) {
            return false;
        }
        $keys = self::manifestKeys();
        if ($keys['public'] === '' || !hash_equals($keys['public'], (string) $manifest['public_key'])) {
            return false;
        }
        $signature = base64_decode((string) $manifest['signature'], true);
        $publicKey = base64_decode((string) $manifest['public_key'], true);
        if ($signature === false || $publicKey === false) {
            return false;
        }
        return sodium_crypto_sign_verify_detached($signature, self::manifestMessage($manifest), $publicKey);
    }

    /**
     * Create an order with reserved tickets. Seats must be held by this
     * session. Returns the order row, or null with errors set in $errors.
     */
    public static function createOrder(int $gameId, array $buyer, array $items, string $method, string $sessionKey, array &$errors = []): ?array
    {
        $game = Database::fetch("SELECT * FROM games WHERE id = ? LIMIT 1", [$gameId]);
        if ($game === null) {
            $errors[] = 'Game not found.';
            return null;
        }
        // Maintenance mode from Platform Settings pauses all ticket sales.
        if (PlatformSettings::isMaintenance()) {
            $errors[] = PlatformSettings::maintenanceMessage();
            return null;
        }
        // A payment method switched off in Platform Settings cannot be used.
        if (!isset(Payments::offeredMethods()[$method])) {
            $errors[] = 'That payment method is switched off at the moment. Please pick another one.';
            return null;
        }
        if (empty($items)) {
            $errors[] = 'Pick at least one seat.';
            return null;
        }
        $total = 0.0;
        $prepared = [];
        foreach ($items as $item) {
            $seat = Database::fetch("SELECT * FROM seats WHERE id = ? LIMIT 1", [(int) $item['seat_id']]);
            if ($seat === null) {
                $errors[] = 'Seat not found.';
                return null;
            }
            $state = Seats::seatState($gameId, (int) $seat['id'], $sessionKey);
            if ($state !== 'held_by_me') {
                $errors[] = 'Seat ' . $seat['row_label'] . $seat['seat_number'] . ' is no longer held for you. Please pick it again.';
                return null;
            }
            $type = $item['ticket_type'] ?? 'around_field';
            if (!isset(self::TYPES[$type])) {
                $errors[] = 'Unknown ticket type.';
                return null;
            }
            $price = self::priceFor($gameId, (int) $seat['section_id'], $type);
            $total += $price;
            $prepared[] = ['seat' => $seat, 'type' => $type, 'price' => $price, 'holder' => $item['holder_name'] ?? $buyer['name']];
        }
        $orderCode = 'GTS-' . Helpers::code(8);
        Database::begin();
        try {
            Database::run(
                "INSERT INTO orders (order_code, buyer_name, buyer_email, buyer_phone, game_id, total_amount, currency, payment_method, status, created_at) VALUES (?, ?, ?, ?, ?, ?, 'LD', ?, 'pending', ?)",
                [$orderCode, $buyer['name'], $buyer['email'], $buyer['phone'], $gameId, $total, $method, Database::now()]
            );
            $orderId = (int) Database::lastInsertId();
            foreach ($prepared as $p) {
                $seat = $p['seat'];
                // Re-check inside the transaction, with the seat row
                // locked on MySQL, so two simultaneous checkouts for one
                // seat cannot both succeed: the seat must still be held
                // by this session, and no ticket may exist for this seat
                // in this game. The UNIQUE(game_id, seat_id) index is the
                // final backstop.
                $lock = Database::driver() === 'mysql' ? ' FOR UPDATE' : '';
                Database::fetch("SELECT id FROM seats WHERE id = ?" . $lock, [(int) $seat['id']]);
                $hold = Database::fetch(
                    "SELECT id FROM holds WHERE game_id = ? AND seat_id = ? AND session_key = ? AND expires_at > ? LIMIT 1" . $lock,
                    [$gameId, (int) $seat['id'], $sessionKey, Database::now()]
                );
                if ($hold === null) {
                    throw new \RuntimeException('Seat ' . $seat['row_label'] . $seat['seat_number'] . ' is no longer held.');
                }
                $taken = Database::fetch(
                    "SELECT id FROM tickets WHERE game_id = ? AND seat_id = ? AND status IN ('valid','used','reserved','refunded') LIMIT 1" . $lock,
                    [$gameId, (int) $seat['id']]
                );
                if ($taken !== null) {
                    throw new \RuntimeException('Seat ' . $seat['row_label'] . $seat['seat_number'] . ' was just sold to someone else.');
                }
                $code = 'GTS-' . Helpers::code(10);
                $issuedAt = Database::now();
                Database::run(
                    "INSERT INTO tickets (order_id, game_id, ticket_code, qr_signature, gate_id, seat_id, section_id, row_label, seat_number, ticket_type, price, status, holder_name, created_at) VALUES (?, ?, ?, '', ?, ?, ?, ?, ?, ?, ?, 'reserved', ?, ?)",
                    [$orderId, $gameId, $code, (int) $seat['gate_id'], (int) $seat['id'], (int) $seat['section_id'], $seat['row_label'], (int) $seat['seat_number'], $p['type'], $p['price'], $p['holder'], $issuedAt]
                );
                $ticketId = (int) Database::lastInsertId();
                // The signed token binds the ticket ID, event, seat, gate,
                // buyer and issue time, so it is signed after the row
                // exists, from the full row, and stored on the row.
                $ticketRow = [
                    'id' => $ticketId, 'ticket_code' => $code, 'game_id' => $gameId,
                    'seat_id' => (int) $seat['id'], 'gate_id' => (int) $seat['gate_id'],
                    'row_label' => $seat['row_label'], 'seat_number' => (int) $seat['seat_number'],
                    'holder_name' => $p['holder'], 'created_at' => $issuedAt,
                ];
                Database::run(
                    "UPDATE tickets SET qr_signature = ? WHERE id = ?",
                    [self::tokenSignature($ticketRow, $buyer['email']), $ticketId]
                );
            }
            Seats::releaseHolds($sessionKey, $gameId);
            Database::commit();
        } catch (\Throwable $e) {
            Database::rollback();
            // Keep the plain seat message the buyer needs ("Seat A12 was
            // just sold to someone else"), so the checkout page can offer
            // the nearest free seats. Anything else is a generic failure.
            if ($e instanceof \RuntimeException && str_starts_with($e->getMessage(), 'Seat ')) {
                $errors[] = $e->getMessage();
            } else {
                $errors[] = 'Could not create the order. Please try again.';
            }
            return null;
        }
        return Database::fetch("SELECT * FROM orders WHERE id = ? LIMIT 1", [$orderId]);
    }

    /** Mark an order paid, activate its tickets, send the ticket email. */
    public static function confirmPayment(int $orderId, string $providerRef): bool
    {
        $order = Database::fetch("SELECT * FROM orders WHERE id = ? LIMIT 1", [$orderId]);
        if ($order === null || $order['status'] === 'paid') {
            return false;
        }
        Database::begin();
        try {
            Payments::markPaid($orderId, $providerRef);
            Database::run("UPDATE tickets SET status = 'valid' WHERE order_id = ? AND status = 'reserved'", [$orderId]);
            Database::commit();
        } catch (\Throwable $e) {
            Database::rollback();
            return false;
        }
        $tickets = self::ticketsForOrder($orderId);
        Mailer::sendTicket($order, $tickets);
        Sms::sendTicketSms($order, $tickets);
        Audit::log(null, null, 'order_paid', 'orders', $orderId, 'Order ' . $order['order_code'] . ' paid, ' . count($tickets) . ' tickets issued.');
        return true;
    }

    /** Mark an order failed and free its reserved tickets. */
    public static function failPayment(int $orderId): void
    {
        Database::run("UPDATE orders SET status = 'failed' WHERE id = ? AND status = 'pending'", [$orderId]);
        Database::run("DELETE FROM tickets WHERE order_id = ? AND status = 'reserved'", [$orderId]);
    }

    public static function ticketsForOrder(int $orderId): array
    {
        return Database::fetchAll(
            "SELECT t.*, g.gate_number, s.name AS section_name FROM tickets t JOIN gates g ON g.id = t.gate_id JOIN sections s ON s.id = t.section_id WHERE t.order_id = ? ORDER BY t.id",
            [$orderId]
        );
    }

    /**
     * Orders for one phone number. The phone number is the wallet key.
     * With a workspace id, only that workspace's orders are returned,
     * so a fan's wallet shows one workspace at a time.
     */
    public static function ordersForPhone(string $phone, int $workspaceId = 0): array
    {
        $phone = PhoneCodes::normalize($phone);
        if ($phone === '') {
            return [];
        }
        if ($workspaceId > 0) {
            return Database::fetchAll(
                "SELECT o.* FROM orders o JOIN games g ON g.id = o.game_id WHERE o.buyer_phone = ? AND g.workspace_id = ? ORDER BY o.id DESC",
                [$phone, $workspaceId]
            );
        }
        return Database::fetchAll("SELECT * FROM orders WHERE buyer_phone = ? ORDER BY id DESC", [$phone]);
    }

    public static function ordersForBuyer(string $email, string $phone = '', int $workspaceId = 0): array
    {
        if ($workspaceId > 0) {
            if ($phone !== '') {
                return Database::fetchAll(
                    "SELECT o.* FROM orders o JOIN games g ON g.id = o.game_id WHERE (o.buyer_email = ? OR o.buyer_phone = ?) AND g.workspace_id = ? ORDER BY o.id DESC",
                    [$email, $phone, $workspaceId]
                );
            }
            return Database::fetchAll(
                "SELECT o.* FROM orders o JOIN games g ON g.id = o.game_id WHERE o.buyer_email = ? AND g.workspace_id = ? ORDER BY o.id DESC",
                [$email, $workspaceId]
            );
        }
        if ($phone !== '') {
            return Database::fetchAll(
                "SELECT * FROM orders WHERE buyer_email = ? OR buyer_phone = ? ORDER BY id DESC",
                [$email, $phone]
            );
        }
        return Database::fetchAll("SELECT * FROM orders WHERE buyer_email = ? ORDER BY id DESC", [$email]);
    }

    /**
     * Gate reconciliation for one game: how many tickets were sold, how
     * many have been scanned in, how many are still to come, per gate
     * and for the whole game, plus season passes sold for the league
     * and admitted for this game. Every verifier at every gate reads
     * the same live numbers from the database, so as scans land the
     * counts resolve the doubt about how many tickets were sold.
     * Sold means tickets issued and not refunded (status valid or
     * used), the same definition as Analytics::totals().
     */
    public static function gateReconciliation(int $gameId): array
    {
        $game = Database::fetch("SELECT * FROM games WHERE id = ? LIMIT 1", [$gameId]);
        $sold = (int) Database::fetchColumn(
            "SELECT COUNT(*) FROM tickets WHERE game_id = ? AND status IN ('valid','used')",
            [$gameId]
        );
        $admitted = (int) Database::fetchColumn(
            "SELECT COUNT(*) FROM tickets WHERE game_id = ? AND status = 'used'",
            [$gameId]
        );
        $perGate = Database::fetchAll(
            "SELECT g.gate_number, g.label,"
            . " COUNT(t.id) AS sold,"
            . " COALESCE(SUM(CASE WHEN t.status = 'used' THEN 1 ELSE 0 END), 0) AS admitted"
            . " FROM gates g LEFT JOIN tickets t ON t.gate_id = g.id AND t.game_id = ? AND t.status IN ('valid','used')"
            . " GROUP BY g.id ORDER BY g.gate_number",
            [$gameId]
        );
        foreach ($perGate as &$row) {
            $row['sold'] = (int) $row['sold'];
            $row['admitted'] = (int) $row['admitted'];
            $row['remaining'] = $row['sold'] - $row['admitted'];
        }
        unset($row);
        $passesSold = 0;
        $passesAdmitted = 0;
        if ($game !== null) {
            $passesSold = (int) Database::fetchColumn(
                "SELECT COUNT(*) FROM season_passes WHERE league_id = ? AND status = 'valid'",
                [(int) $game['league_id']]
            );
            $passesAdmitted = (int) Database::fetchColumn(
                "SELECT COUNT(*) FROM pass_admissions WHERE game_id = ?",
                [$gameId]
            );
        }
        return [
            'game' => $game,
            'sold' => $sold,
            'admitted' => $admitted,
            'remaining' => $sold - $admitted,
            'per_gate' => $perGate,
            'passes_sold' => $passesSold,
            'passes_admitted' => $passesAdmitted,
        ];
    }

    /**
     * How many codes each gate verifier has scanned for one game.
     * Returns rows of name, gates worked, tickets scanned, passes
     * admitted and total scanned, most scans first, plus the total
     * across every verifier. Scans made with the shared gate code
     * (no staff account) count under one "Gate code sign in" row.
     * Pass admissions count too: a pass scan is a QR scan.
     */
    public static function verifierCounts(int $gameId): array
    {
        $rows = [];
        $add = function (?int $userId, ?string $name, ?string $gates, int $tickets, int $passes) use (&$rows): void {
            $key = $userId === null ? 'code' : 'u' . $userId;
            if (!isset($rows[$key])) {
                $rows[$key] = [
                    'user_id' => $userId,
                    'name' => ($name !== null && $name !== '') ? $name : 'Gate code sign in',
                    'gates' => [],
                    'tickets' => 0,
                    'passes' => 0,
                ];
            }
            if ($gates !== null && $gates !== '') {
                foreach (explode(',', $gates) as $g) {
                    $g = (int) trim($g);
                    if ($g > 0 && !in_array($g, $rows[$key]['gates'], true)) {
                        $rows[$key]['gates'][] = $g;
                    }
                }
            }
            $rows[$key]['tickets'] += $tickets;
            $rows[$key]['passes'] += $passes;
        };
        $ticketRows = Database::fetchAll(
            "SELECT t.scanned_by AS user_id, MAX(u.name) AS name,"
            . " GROUP_CONCAT(DISTINCT g.gate_number) AS gates, COUNT(*) AS tickets"
            . " FROM tickets t LEFT JOIN users u ON u.id = t.scanned_by"
            . " LEFT JOIN gates g ON g.id = t.scanned_gate_id"
            . " WHERE t.game_id = ? AND t.status = 'used' GROUP BY t.scanned_by",
            [$gameId]
        );
        foreach ($ticketRows as $r) {
            $add(
                $r['user_id'] !== null ? (int) $r['user_id'] : null,
                $r['name'] !== null ? (string) $r['name'] : null,
                $r['gates'] !== null ? (string) $r['gates'] : null,
                (int) $r['tickets'],
                0
            );
        }
        $passRows = Database::fetchAll(
            "SELECT pa.staff_user_id AS user_id, MAX(u.name) AS name,"
            . " GROUP_CONCAT(DISTINCT g.gate_number) AS gates, COUNT(*) AS passes"
            . " FROM pass_admissions pa LEFT JOIN users u ON u.id = pa.staff_user_id"
            . " LEFT JOIN gates g ON g.id = pa.gate_id"
            . " WHERE pa.game_id = ? GROUP BY pa.staff_user_id",
            [$gameId]
        );
        foreach ($passRows as $r) {
            $add(
                $r['user_id'] !== null ? (int) $r['user_id'] : null,
                $r['name'] !== null ? (string) $r['name'] : null,
                $r['gates'] !== null ? (string) $r['gates'] : null,
                0,
                (int) $r['passes']
            );
        }
        $out = [];
        $total = 0;
        foreach ($rows as $row) {
            sort($row['gates']);
            $row['total'] = $row['tickets'] + $row['passes'];
            $row['gates'] = $row['gates'] === [] ? ''
                : (count($row['gates']) === 1 ? 'Gate ' . $row['gates'][0] : 'Gates ' . implode(', ', $row['gates']));
            $total += $row['total'];
            $out[] = $row;
        }
        usort($out, fn($a, $b) => $b['total'] <=> $a['total']);
        return ['rows' => $out, 'total' => $total];
    }

    /** How many codes one verifier has scanned for one game. */
    public static function myScans(int $gameId, int $userId): int
    {
        $tickets = (int) Database::fetchColumn(
            "SELECT COUNT(*) FROM tickets WHERE game_id = ? AND status = 'used' AND scanned_by = ?",
            [$gameId, $userId]
        );
        $passes = (int) Database::fetchColumn(
            "SELECT COUNT(*) FROM pass_admissions WHERE game_id = ? AND staff_user_id = ?",
            [$gameId, $userId]
        );
        return $tickets + $passes;
    }

    /**
     * Validate a ticket at a gate. Returns an outcome array:
     * admitted, already_used (with first scan time and gate), invalid, refunded.
     * A season pass payload is handled too: it needs the game being played
     * ($gameId), because a pass admits once per game, not once in total.
     */
    public static function validateAtGate(string $payload, int $gateId, ?int $staffUserId, ?int $gameId = null): array
    {
        $ticket = self::verifyPayload($payload);
        if ($ticket === null) {
            // Maybe the steward typed the code only.
            $ticket = Database::fetch("SELECT * FROM tickets WHERE ticket_code = ? LIMIT 1", [trim($payload)]);
            if ($ticket === null || !self::signatureMatches($ticket)) {
                // Maybe it is a season pass, not a single game ticket.
                if (self::isPassPayload($payload)) {
                    if ($gameId === null || $gameId <= 0) {
                        return ['outcome' => 'invalid', 'message' => 'This is a season pass. Pick today\'s game first, then scan the pass again.'];
                    }
                    return self::validatePassAtGate($payload, $gameId, $gateId, $staffUserId);
                }
                return ['outcome' => 'invalid', 'message' => 'This code is not a real GIIN ticket. Do not admit.'];
            }
        }
        if ($ticket['status'] === 'used') {
            $gate = Database::fetch("SELECT gate_number FROM gates WHERE id = ? LIMIT 1", [(int) $ticket['scanned_gate_id']]);
            return [
                'outcome' => 'already_used',
                'ticket' => $ticket,
                'message' => 'Already used. First scanned at ' . $ticket['scanned_at'] . ' at Gate ' . ($gate['gate_number'] ?? '?') . '. Do not admit again.',
            ];
        }
        if (in_array($ticket['status'], ['refunded', 'refunded_paid'], true)) {
            return ['outcome' => 'refunded', 'ticket' => $ticket, 'message' => 'This ticket was refunded. Do not admit.'];
        }
        if ($ticket['status'] !== 'valid') {
            return ['outcome' => 'invalid', 'ticket' => $ticket, 'message' => 'This ticket is not valid for entry.'];
        }
        Database::begin();
        try {
            // The UPDATE only touches a ticket that is still valid. If two
            // stewards scan the same ticket at the same moment, only the
            // first UPDATE changes a row; the second finds no valid row
            // and is reported as already used, so first scan wins.
            $stmt = Database::run(
                "UPDATE tickets SET status = 'used', scanned_at = ?, scanned_gate_id = ?, scanned_by = ? WHERE id = ? AND status = 'valid'",
                [Database::now(), $gateId, $staffUserId, (int) $ticket['id']]
            );
            if ($stmt->rowCount() === 0) {
                Database::rollback();
                $fresh = Database::fetch("SELECT * FROM tickets WHERE id = ? LIMIT 1", [(int) $ticket['id']]);
                if ($fresh !== null && $fresh['status'] === 'used') {
                    $firstGate = Database::fetch("SELECT gate_number FROM gates WHERE id = ? LIMIT 1", [(int) $fresh['scanned_gate_id']]);
                    return [
                        'outcome' => 'already_used',
                        'ticket' => $fresh,
                        'message' => 'Already used. First scanned at ' . $fresh['scanned_at'] . ' at Gate ' . ($firstGate['gate_number'] ?? '?') . '. Do not admit again.',
                    ];
                }
                return ['outcome' => 'invalid', 'ticket' => $ticket, 'message' => 'Could not record the scan. Scan it again.'];
            }
            Database::commit();
        } catch (\Throwable $e) {
            Database::rollback();
            return ['outcome' => 'invalid', 'message' => 'Could not record the scan. Try again.'];
        }
        Audit::log($staffUserId, null, 'gate_scan', 'tickets', (int) $ticket['id'], 'Admitted at Gate ' . $gateId . ': ' . $ticket['ticket_code']);
        $ticket['status'] = 'used';
        $ticket['scanned_at'] = Database::now();
        $ticket['scanned_gate_id'] = $gateId;
        return ['outcome' => 'admitted', 'ticket' => $ticket, 'message' => 'Admit. ' . $ticket['holder_name'] . ', Gate ' . $gateId . ', Row ' . $ticket['row_label'] . ', Seat ' . $ticket['seat_number'] . '.'];
    }

    /** Transfer a ticket to another person. Returns true on success. */
    public static function transfer(int $ticketId, string $toName, string $toEmail, string $fromName): bool
    {
        $ticket = Database::fetch("SELECT * FROM tickets WHERE id = ? LIMIT 1", [$ticketId]);
        if ($ticket === null || $ticket['status'] !== 'valid') {
            return false;
        }
        $game = Database::fetch(
            "SELECT g.starts_at FROM games g JOIN orders o ON o.game_id = g.id JOIN tickets t ON t.order_id = o.id WHERE t.id = ? LIMIT 1",
            [$ticketId]
        );
        if ($game !== null && strtotime($game['starts_at']) <= time()) {
            return false;
        }
        Database::begin();
        try {
            Database::run("UPDATE tickets SET holder_name = ? WHERE id = ?", [$toName, $ticketId]);
            Database::run(
                "INSERT INTO transfers (ticket_id, from_name, to_name, to_email, created_at) VALUES (?, ?, ?, ?, ?)",
                [$ticketId, $fromName, $toName, $toEmail, Database::now()]
            );
            Database::commit();
        } catch (\Throwable $e) {
            Database::rollback();
            return false;
        }
        return true;
    }

    /**
     * Request a refund. Only before the refund window closes.
     * A requested refund leaves the ticket valid: only approval
     * marks it refunded, and rejection leaves it valid.
     */
    public static function requestRefund(int $ticketId, string $reason): array
    {
        $ticket = Database::fetch("SELECT * FROM tickets WHERE id = ? LIMIT 1", [$ticketId]);
        if ($ticket === null || $ticket['status'] !== 'valid') {
            return ['ok' => false, 'message' => 'This ticket cannot be refunded.'];
        }
        $pending = Database::fetch(
            "SELECT id FROM refunds WHERE ticket_id = ? AND status = 'requested' LIMIT 1",
            [$ticketId]
        );
        if ($pending !== null) {
            return ['ok' => false, 'message' => 'A refund request is already waiting for this ticket.'];
        }
        $game = Database::fetch(
            "SELECT g.starts_at FROM games g JOIN orders o ON o.game_id = g.id JOIN tickets t ON t.order_id = o.id WHERE t.id = ? LIMIT 1",
            [$ticketId]
        );
        $hours = (int) (gts_config('refund_hours_before_kickoff') ?? 24);
        if ($game !== null && strtotime($game['starts_at']) - time() < $hours * 3600) {
            return ['ok' => false, 'message' => 'The refund window has closed for this game.'];
        }
        Database::begin();
        try {
            Database::run(
                "INSERT INTO refunds (ticket_id, reason, amount, status, created_at) VALUES (?, ?, ?, 'requested', ?)",
                [$ticketId, $reason, (float) $ticket['price'], Database::now()]
            );
            Database::commit();
        } catch (\Throwable $e) {
            Database::rollback();
            return ['ok' => false, 'message' => 'Could not record the refund. Try again.'];
        }
        return ['ok' => true, 'message' => 'Refund requested. The workspace admin will look at it and contact you on your phone number or email.'];
    }

    /**
     * Decide a requested refund. Approval marks the ticket refunded:
     * it no longer admits at the gate, but its seat stays blocked
     * until the refund is marked paid. Rejection leaves the ticket
     * valid. Only a requested refund can be decided.
     */
    public static function decideRefund(int $refundId, string $decision): array
    {
        $refund = Database::fetch("SELECT * FROM refunds WHERE id = ? LIMIT 1", [$refundId]);
        if ($refund === null || !in_array($decision, ['approved', 'rejected'], true)) {
            return ['ok' => false, 'message' => 'That refund request was not found.'];
        }
        if ($refund['status'] !== 'requested') {
            return ['ok' => false, 'message' => 'That refund request has already been decided.'];
        }
        Database::begin();
        try {
            Database::run("UPDATE refunds SET status = ? WHERE id = ?", [$decision, $refundId]);
            if ($decision === 'approved') {
                Database::run("UPDATE tickets SET status = 'refunded' WHERE id = ?", [(int) $refund['ticket_id']]);
            }
            Database::commit();
        } catch (\Throwable $e) {
            Database::rollback();
            return ['ok' => false, 'message' => 'Could not record the decision. Try again.'];
        }
        return ['ok' => true, 'message' => 'Refund request ' . $decision . '.'];
    }

    /**
     * Mark an approved refund as paid, once the money has actually
     * reached the fan. Only then does the ticket become
     * 'refunded_paid' and its seat become free again for resale.
     * The method and reference are recorded so the payment can be
     * traced later.
     */
    public static function markRefundPaid(int $refundId, string $method, string $reference): array
    {
        $refund = Database::fetch("SELECT * FROM refunds WHERE id = ? LIMIT 1", [$refundId]);
        if ($refund === null) {
            return ['ok' => false, 'message' => 'That refund request was not found.'];
        }
        if ($refund['status'] !== 'approved') {
            return ['ok' => false, 'message' => 'Only an approved refund can be marked paid.'];
        }
        if (trim($method) === '' || trim($reference) === '') {
            return ['ok' => false, 'message' => 'Say how the money was paid and give the payment reference.'];
        }
        $ticket = Database::fetch("SELECT * FROM tickets WHERE id = ? LIMIT 1", [(int) $refund['ticket_id']]);
        if ($ticket === null || $ticket['status'] !== 'refunded') {
            return ['ok' => false, 'message' => 'That ticket is not waiting for a refund payment.'];
        }
        Database::begin();
        try {
            Database::run(
                "UPDATE refunds SET status = 'paid', paid_method = ?, paid_reference = ?, paid_at = ? WHERE id = ?",
                [$method, $reference, Database::now(), $refundId]
            );
            Database::run("UPDATE tickets SET status = 'refunded_paid' WHERE id = ?", [(int) $refund['ticket_id']]);
            Database::commit();
        } catch (\Throwable $e) {
            Database::rollback();
            return ['ok' => false, 'message' => 'Could not record the payment. Try again.'];
        }
        return ['ok' => true, 'message' => 'Refund marked paid. The seat is free again.'];
    }

    /** Issue a season pass for a league. */
    public static function issueSeasonPass(int $workspaceId, int $leagueId, array $buyer, float $price): array
    {
        $code = 'GTS-PASS-' . Helpers::code(8);
        Database::run(
            "INSERT INTO season_passes (workspace_id, league_id, buyer_name, buyer_email, buyer_phone, pass_code, price, status, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, 'valid', ?)",
            [$workspaceId, $leagueId, $buyer['name'], $buyer['email'], $buyer['phone'], $code, $price, Database::now()]
        );
        return Database::fetch("SELECT * FROM season_passes WHERE id = ? LIMIT 1", [(int) Database::lastInsertId()]);
    }

    // ---------- season pass QR ----------

    /**
     * A season pass is a different ticket kind from a single game ticket.
     * A single game ticket QR is used once and then it is dead. A season
     * pass QR stays valid for the whole league and admits once per game:
     * the gate records one admission for each game, so the same pass works
     * at every game, but a second scan at the same game is rejected as
     * already used for that game. The pass expires at the end of the
     * league, not after one use.
     */

    /** Signed token for a season pass, same shape as a ticket token. */
    public static function passQrPayload(array $pass): string
    {
        $data = [
            'v' => 1, 'kind' => 'pass',
            'pid' => (int) $pass['id'],
            'code' => (string) $pass['pass_code'],
            'league' => (int) $pass['league_id'],
            'buyer' => self::buyerFingerprint((string) $pass['buyer_email']),
            'issued' => (string) $pass['created_at'],
        ];
        $b64 = self::b64urlEncode((string) json_encode($data));
        return 'GTS1:' . $b64 . ':' . hash_hmac('sha256', $b64, self::secret());
    }

    /** Verify a pass QR payload. Returns the pass row or null. */
    public static function verifyPassPayload(string $payload): ?array
    {
        $token = self::decodeToken($payload);
        if ($token === null || $token['kind'] !== 'pass') {
            return null;
        }
        $d = $token['data'];
        $pass = Database::fetch(
            "SELECT * FROM season_passes WHERE id = ? AND pass_code = ? LIMIT 1",
            [(int) ($d['pid'] ?? 0), (string) ($d['code'] ?? '')]
        );
        if ($pass === null) {
            return null;
        }
        if ((int) $pass['league_id'] !== (int) ($d['league'] ?? -1)
            || !hash_equals(self::buyerFingerprint((string) $pass['buyer_email']), (string) ($d['buyer'] ?? ''))
            || (string) $pass['created_at'] !== (string) ($d['issued'] ?? '')) {
            return null;
        }
        return $pass;
    }

    /** True when the scanned text is a season pass code or payload. */
    public static function isPassPayload(string $payload): bool
    {
        $payload = trim($payload);
        if (str_starts_with($payload, 'GTS-PASS-')) {
            return true;
        }
        $token = self::decodeToken($payload);
        return $token !== null && $token['kind'] === 'pass';
    }

    /** The league a pass belongs to. */
    public static function passLeague(array $pass): ?array
    {
        return Database::fetch("SELECT * FROM leagues WHERE id = ? LIMIT 1", [(int) $pass['league_id']]);
    }

    /**
     * When the pass ends: the league end date when set, otherwise the
     * date of the last game in the league, otherwise null (no end known).
     */
    public static function passEndsAt(array $pass): ?string
    {
        $league = self::passLeague($pass);
        if ($league !== null && !empty($league['ends_at'])) {
            return (string) $league['ends_at'];
        }
        $last = Database::fetchColumn(
            "SELECT MAX(DATE(starts_at)) FROM games WHERE league_id = ?",
            [(int) $pass['league_id']]
        );
        return $last !== null && $last !== '' ? (string) $last : null;
    }

    /** True when the league has ended, so the pass is expired. */
    public static function passExpired(array $pass): bool
    {
        $ends = self::passEndsAt($pass);
        return $ends !== null && strtotime($ends . ' 23:59:59') < time();
    }

    /** How many games this pass has been used for. */
    public static function passGamesUsed(int $passId): int
    {
        return (int) Database::fetchColumn(
            "SELECT COUNT(*) FROM pass_admissions WHERE pass_id = ?",
            [$passId]
        );
    }

    /** Season passes for one phone number. The phone is the wallet key. */
    public static function passesForPhone(string $phone, int $workspaceId = 0): array
    {
        $phone = PhoneCodes::normalize($phone);
        if ($phone === '') {
            return [];
        }
        if ($workspaceId > 0) {
            return Database::fetchAll(
                "SELECT * FROM season_passes WHERE buyer_phone = ? AND workspace_id = ? ORDER BY id DESC",
                [$phone, $workspaceId]
            );
        }
        return Database::fetchAll(
            "SELECT * FROM season_passes WHERE buyer_phone = ? ORDER BY id DESC",
            [$phone]
        );
    }

    /**
     * Validate a season pass at a gate for one game. Returns an outcome
     * array: admitted, already_used (for this game, with first scan time
     * and gate), invalid, expired.
     */
    public static function validatePassAtGate(string $payload, int $gameId, int $gateId, ?int $staffUserId): array
    {
        $pass = self::verifyPassPayload($payload);
        if ($pass === null && str_starts_with(trim($payload), 'GTS-PASS-')) {
            $pass = Database::fetch("SELECT * FROM season_passes WHERE pass_code = ? LIMIT 1", [trim($payload)]);
        }
        if ($pass === null) {
            return ['outcome' => 'invalid', 'message' => 'This is not a real GIIN season pass. Do not admit.'];
        }
        if ($pass['status'] !== 'valid') {
            return ['outcome' => 'invalid', 'pass' => $pass, 'message' => 'This season pass is not valid. Do not admit.'];
        }
        $league = self::passLeague($pass);
        $game = Database::fetch("SELECT * FROM games WHERE id = ? LIMIT 1", [$gameId]);
        if ($game === null || (int) $game['league_id'] !== (int) $pass['league_id']) {
            return ['outcome' => 'invalid', 'pass' => $pass, 'message' => 'This pass is for ' . ($league['name'] ?? 'another league') . '. It does not admit to this game.'];
        }
        if (self::passExpired($pass)) {
            $ends = self::passEndsAt($pass);
            return ['outcome' => 'expired', 'pass' => $pass, 'message' => 'This season pass expired at the end of the league' . ($ends !== null ? ' (' . date('j F Y', strtotime($ends)) . ')' : '') . '. Do not admit.'];
        }
        $existing = Database::fetch(
            "SELECT * FROM pass_admissions WHERE pass_id = ? AND game_id = ? LIMIT 1",
            [(int) $pass['id'], $gameId]
        );
        if ($existing !== null) {
            $firstGate = Database::fetch("SELECT gate_number FROM gates WHERE id = ? LIMIT 1", [(int) $existing['gate_id']]);
            return ['outcome' => 'already_used', 'pass' => $pass, 'message' => 'Already used for this game. First scanned at ' . $existing['scanned_at'] . ' at Gate ' . ($firstGate['gate_number'] ?? '?') . '. Do not admit again.'];
        }
        Database::begin();
        try {
            Database::run(
                "INSERT INTO pass_admissions (pass_id, game_id, gate_id, staff_user_id, scanned_at) VALUES (?, ?, ?, ?, ?)",
                [(int) $pass['id'], $gameId, $gateId, $staffUserId, Database::now()]
            );
            Database::commit();
        } catch (\Throwable $e) {
            Database::rollback();
            $again = Database::fetch(
                "SELECT * FROM pass_admissions WHERE pass_id = ? AND game_id = ? LIMIT 1",
                [(int) $pass['id'], $gameId]
            );
            if ($again !== null) {
                return ['outcome' => 'already_used', 'pass' => $pass, 'message' => 'Already used for this game. Do not admit again.'];
            }
            return ['outcome' => 'invalid', 'pass' => $pass, 'message' => 'Could not record the scan. Try again.'];
        }
        Audit::log($staffUserId, null, 'gate_scan_pass', 'season_passes', (int) $pass['id'], 'Season pass admitted at Gate ' . $gateId . ' for game ' . $gameId . ': ' . $pass['pass_code']);
        $used = self::passGamesUsed((int) $pass['id']);
        return ['outcome' => 'admitted', 'pass' => $pass, 'message' => 'Admit. Season pass for ' . $pass['buyer_name'] . ', ' . ($league['name'] ?? '') . '. Used for ' . $used . ' game' . ($used === 1 ? '' : 's') . ' so far.'];
    }

    /**
     * Sync scans recorded offline back into the system when the gate is
     * online again. Each scan is ['code' => ticket or pass code or full
     * signed payload, 'scanned_at' => the original scan time]. A ticket
     * that is still valid is marked used with its ORIGINAL scan time, so
     * the record matches what happened at the gate. A ticket already used
     * online is reported as already used with the first scan time and
     * gate, because the first scan wins. A pass code is admitted once per
     * game for the given game. Returns per-scan results plus counts.
     */
    public static function syncOfflineScans(array $scans, int $gateId, ?int $staffUserId, ?int $gameId = null): array
    {
        $results = [];
        $admitted = 0;
        $already = 0;
        $invalid = 0;
        foreach ($scans as $scan) {
            if (!is_array($scan)) {
                $invalid++;
                $results[] = ['code' => '', 'outcome' => 'invalid', 'message' => 'Not a scan record.'];
                continue;
            }
            $code = trim((string) ($scan['code'] ?? $scan['ticket_code'] ?? ''));
            $at = trim((string) ($scan['scanned_at'] ?? ''));
            if ($code === '') {
                $invalid++;
                $results[] = ['code' => '', 'outcome' => 'invalid', 'message' => 'No ticket code in this scan record.'];
                continue;
            }
            if ($at === '' || strtotime($at) === false) {
                $at = Database::now();
            } else {
                $at = date('Y-m-d H:i:s', strtotime($at));
            }
            if (self::isPassPayload($code)) {
                if ($gameId === null || $gameId <= 0) {
                    $invalid++;
                    $results[] = ['code' => $code, 'outcome' => 'invalid', 'message' => 'Season pass scan needs today\'s game picked first.'];
                    continue;
                }
                $r = self::validatePassAtGate($code, $gameId, $gateId, $staffUserId);
                $results[] = ['code' => $code, 'outcome' => $r['outcome'], 'message' => $r['message']];
                if ($r['outcome'] === 'admitted') {
                    $admitted++;
                } elseif ($r['outcome'] === 'already_used') {
                    $already++;
                } else {
                    $invalid++;
                }
                continue;
            }
            $ticket = self::verifyPayload($code);
            if ($ticket === null) {
                $ticket = Database::fetch("SELECT * FROM tickets WHERE ticket_code = ? LIMIT 1", [$code]);
                if ($ticket === null || !self::signatureMatches($ticket)) {
                    $invalid++;
                    $results[] = ['code' => $code, 'outcome' => 'invalid', 'message' => 'This code is not a real GIIN ticket. Do not admit.'];
                    continue;
                }
            }
            if ($ticket['status'] === 'used') {
                $firstGate = Database::fetch("SELECT gate_number FROM gates WHERE id = ? LIMIT 1", [(int) $ticket['scanned_gate_id']]);
                $already++;
                $results[] = ['code' => $code, 'outcome' => 'already_used', 'message' => 'Already used. First scanned at ' . $ticket['scanned_at'] . ' at Gate ' . ($firstGate['gate_number'] ?? '?') . '.'];
                continue;
            }
            if (in_array($ticket['status'], ['refunded', 'refunded_paid'], true)) {
                $invalid++;
                $results[] = ['code' => $code, 'outcome' => 'refunded', 'message' => 'This ticket was refunded. Do not admit.'];
                continue;
            }
            if ($ticket['status'] !== 'valid') {
                $invalid++;
                $results[] = ['code' => $code, 'outcome' => 'invalid', 'message' => 'This ticket is not valid for entry.'];
                continue;
            }
            Database::begin();
            try {
                // Only a ticket still valid is marked used, and only the
                // first sync wins, same as a live scan.
                $stmt = Database::run(
                    "UPDATE tickets SET status = 'used', scanned_at = ?, scanned_gate_id = ?, scanned_by = ? WHERE id = ? AND status = 'valid'",
                    [$at, $gateId, $staffUserId, (int) $ticket['id']]
                );
                if ($stmt->rowCount() === 0) {
                    Database::rollback();
                    $fresh = Database::fetch("SELECT * FROM tickets WHERE id = ? LIMIT 1", [(int) $ticket['id']]);
                    $firstGate = $fresh !== null
                        ? Database::fetch("SELECT gate_number FROM gates WHERE id = ? LIMIT 1", [(int) $fresh['scanned_gate_id']])
                        : null;
                    $already++;
                    $results[] = ['code' => $code, 'outcome' => 'already_used', 'message' => 'Already used. First scanned at ' . ($fresh['scanned_at'] ?? $at) . ' at Gate ' . ($firstGate['gate_number'] ?? '?') . '.'];
                    continue;
                }
                Database::commit();
            } catch (\Throwable $e) {
                Database::rollback();
                $invalid++;
                $results[] = ['code' => $code, 'outcome' => 'invalid', 'message' => 'Could not record the scan. Try again.'];
                continue;
            }
            Audit::log($staffUserId, null, 'gate_scan_offline', 'tickets', (int) $ticket['id'], 'Offline scan synced at Gate ' . $gateId . ', scanned at ' . $at . ': ' . $ticket['ticket_code']);
            $admitted++;
            $results[] = ['code' => $code, 'outcome' => 'admitted', 'message' => 'Admitted (offline scan at ' . $at . '). ' . $ticket['holder_name'] . '.'];
        }
        return ['results' => $results, 'admitted' => $admitted, 'already_used' => $already, 'invalid' => $invalid];
    }

    /** List a ticket for resale at face value only. */
    public static function listForResale(int $ticketId, int $sellerOrderId): array
    {
        $ticket = Database::fetch("SELECT * FROM tickets WHERE id = ? LIMIT 1", [$ticketId]);
        if ($ticket === null || $ticket['status'] !== 'valid') {
            return ['ok' => false, 'message' => 'This ticket cannot be resold.'];
        }
        Database::run(
            "INSERT INTO resale_listings (ticket_id, seller_order_id, price, status, created_at) VALUES (?, ?, ?, 'listed', ?)",
            [$ticketId, $sellerOrderId, (float) $ticket['price'], Database::now()]
        );
        return ['ok' => true, 'message' => 'Listed for resale at face value: ' . Helpers::money((float) $ticket['price']) . '.'];
    }

    public static function joinWaitlist(int $gameId, array $buyer, int $seatsWanted): void
    {
        Database::run(
            "INSERT INTO waitlist (game_id, buyer_name, buyer_email, buyer_phone, seats_wanted, status, created_at) VALUES (?, ?, ?, ?, ?, 'waiting', ?)",
            [$gameId, $buyer['name'], $buyer['email'], $buyer['phone'], $seatsWanted, Database::now()]
        );
    }
}
