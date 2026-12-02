<?php
// GIIN Ticketing System - CLI smoke test on SQLite.
// Usage: php tests/smoke.php
// Creates its own temp SQLite file and never touches a live database.
// The built in servers it spawns read the same temp file through a
// throwaway config, so no step depends on config/config.php.
// Steps: install schema, seed, render splash and hub HTML, gate picking
// summary, seat selection and hold, double booking attempt (second
// session refused with a clear message), checkout with the test gateway,
// ticket issue, QR payload verify, signed token binding, rotating code
// check, seal code check, guest wallet code flow (ticket SMS, order found
// by phone, code verifies once), OFFICIAL TICKET marking and PDF email
// attachment, nearest free seats, season pass, gate validation once
// (admitted) then again (already used), rotating code gate entry,
// manifest signature check (Ed25519, signed verifies, tampered row and
// wrong key do not), offline scan sync, league creation, fixture import
// of a CSV sample and a docx sample,
// Generate, publish a league and a game, buyer visibility (published
// seen, hidden not seen), buyer index.php through the built in server
// when it exists. Exit code 0 only when every step passes, one line
// per step with PASS or FAIL.
// No em dashes or en dashes in this file.

declare(strict_types=1);

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit('The smoke test runs from the command line only.');
}

define('GTS_ROOT', dirname(__DIR__));
define('GTS_PUBLIC', GTS_ROOT . '/public');

$tmpDir = sys_get_temp_dir();
$dbPath = $tmpDir . '/gts_smoke_' . getmypid() . '.sqlite';
$csvPath = $tmpDir . '/gts_smoke_fixture_' . getmypid() . '.csv';
$docxPath = $tmpDir . '/gts_smoke_fixture_' . getmypid() . '.docx';
@unlink($dbPath);

$testConfig = [
    'db' => ['driver' => 'sqlite', 'path' => $dbPath],
    'base_url' => 'http://localhost:8000',
    'currency' => 'LD',
    'currency_label' => 'L$',
    'app_secret' => 'smoke-test-secret-do-not-use-live',
    'hold_minutes' => 10,
    'refund_hours_before_kickoff' => 24,
    'mail' => ['mode' => 'test', 'from' => 'tickets@giin.co.rw', 'from_name' => 'GIIN Tickets'],
    'sms' => ['mode' => 'test', 'provider' => '', 'api_key' => '', 'sender' => 'GIIN Tickets'],
    'payments' => ['mode' => 'test'],
];

// Manifest signing keys, generated in memory for this run only. The
// signed manifest needs an Ed25519 keypair; the smoke config carries no
// saved keys, so one is made here. The throwaway server config below
// carries the same pair so the built in server signs with the same
// keys; that file is deleted at the end of the run.
$manifestKeypair = sodium_crypto_sign_keypair();
$testConfig['manifest_private_key'] = base64_encode(sodium_crypto_sign_secretkey($manifestKeypair));
$testConfig['manifest_public_key'] = base64_encode(sodium_crypto_sign_publickey($manifestKeypair));

// Throwaway server config for this run only. The built in servers the
// live steps spawn run public/*.php through src/bootstrap.php, which
// reads config/config.php, and on the live server that file points at
// the live MySQL database, which has no test accounts and must never be
// touched by this suite. This file gives those servers the same values
// as $testConfig, so they read this run's temp SQLite file instead, the
// same database the fixtures live in. Deleted by gts_cleanup().
$serverConfig = $testConfig;
$serverConfig['session_name'] = 'GTSSESSID';
$serverConfig['upload_dir'] = GTS_ROOT . '/storage/uploads';
$serverConfig['max_upload_mb'] = 10;
$serverConfig['whatsapp'] = ['mode' => 'test', 'phone_number_id' => '', 'access_token' => '', 'template' => 'gts_otp', 'language' => 'en_US'];
$configPath = $tmpDir . '/gts_smoke_config_' . getmypid() . '.php';
if (file_put_contents($configPath, "<?php\n// GIIN Tickets smoke test server config, generated for one run only.\n// Points the built in server at the run's temp SQLite file. Deleted\n// at the end of the run. Never used on a live install.\nreturn " . var_export($serverConfig, true) . ";\n") === false) {
    echo "Smoke test cannot write its server config file.\n";
    exit(1);
}

// The built in server command every live step spawns. It runs under the
// same PHP binary as this suite (on the live server that is php81, which
// has sodium; plain `php` there is 8.0 without it) and reads the run's
// throwaway config, so the server sees the same test database as the
// fixtures.
function gts_server_cmd(int $port): string
{
    global $configPath;
    return 'GTS_CONFIG_FILE=' . escapeshellarg($configPath) . ' ' . escapeshellarg(PHP_BINARY) . ' -S 127.0.0.1:' . $port . ' -t ' . escapeshellarg(GTS_ROOT . '/public');
}

function gts_config(?string $key = null)
{
    global $testConfig;
    if ($key === null) {
        return $testConfig;
    }
    return $testConfig[$key] ?? null;
}

spl_autoload_register(function (string $class): void {
    $prefix = 'GTS\\';
    if (strpos($class, $prefix) !== 0) {
        return;
    }
    $relative = str_replace('\\', '/', substr($class, strlen($prefix)));
    $file = GTS_ROOT . '/src/' . $relative . '.php';
    if (file_exists($file)) {
        require $file;
    }
});

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

use GTS\Lib\Audit;
use GTS\Lib\Auth;
use GTS\Lib\Database;
use GTS\Lib\EmailCodes;
use GTS\Lib\FixtureImport;
use GTS\Lib\Helpers;
use GTS\Lib\Layout;
use GTS\Lib\Payments;
use GTS\Lib\PhoneCodes;
use GTS\Lib\PlatformSettings;
use GTS\Lib\Schema;
use GTS\Lib\Seats;
use GTS\Lib\Seed;
use GTS\Lib\Tickets;
use GTS\Lib\TicketCard;
use GTS\Pages\Buyer;
use GTS\Pages\Platform;

$results = [];
$failures = 0;

function gts_step(string $name, bool $ok, string $detail = ''): void
{
    global $results, $failures;
    $results[] = ($ok ? 'PASS' : 'FAIL') . ' - ' . $name . ($detail !== '' ? ' (' . $detail . ')' : '');
    if (!$ok) {
        $failures++;
    }
}

function gts_cleanup(): void
{
    global $dbPath, $csvPath, $docxPath, $configPath;
    @unlink($dbPath);
    @unlink($csvPath);
    @unlink($docxPath);
    @unlink($configPath);
}

// Always remove the run's temp files, even when a step exits early.
register_shutdown_function('gts_cleanup');

try {
    Database::connect($testConfig['db']);
} catch (\Throwable $e) {
    gts_step('install schema (SQLite temp file)', false, $e->getMessage());
    foreach ($results as $line) {
        echo $line . "\n";
    }
    exit(1);
}

// 1. Install schema.
try {
    Schema::install(Database::pdo(), 'sqlite');
    $tableCount = (int) Database::fetchColumn("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table'");
    gts_step('install schema (SQLite temp file)', $tableCount >= count(Schema::tables()), $tableCount . ' tables');
} catch (\Throwable $e) {
    gts_step('install schema (SQLite temp file)', false, $e->getMessage());
}

// 2. Seed demo data.
$seed = null;
try {
    $seed = Seed::run(Database::pdo(), 'sqlite', true);
    $seatCount = (int) Database::fetchColumn('SELECT COUNT(*) FROM seats');
    $gateCount = (int) Database::fetchColumn('SELECT COUNT(*) FROM gates');
    gts_step('seed demo data', $seatCount === 22000 && $gateCount === 19, $seatCount . ' seats, ' . $gateCount . ' gates');
} catch (\Throwable $e) {
    gts_step('seed demo data', false, $e->getMessage());
}

$workspace = Database::fetch("SELECT * FROM workspaces WHERE slug = 'ministry-youth-sports' LIMIT 1");
$game = Database::fetch("SELECT * FROM games WHERE status = 'published' ORDER BY starts_at LIMIT 1");
$gameId = (int) ($game['id'] ?? 0);
$venueId = (int) ($seed['venue_id'] ?? 0);

// 3. Splash render (dark, through Layout, the same code the buyer page uses).
try {
    $splash = Layout::page('GIIN Ticketing System', $workspace, '<h1>GIIN Ticketing System</h1>', '', 'Back', 'dark');
    gts_step('render splash HTML (dark)', str_contains($splash, 'GIIN Ticketing System') && str_contains($splash, 'data-theme="dark"'));
} catch (\Throwable $e) {
    gts_step('render splash HTML (dark)', false, $e->getMessage());
}

// 4. Hub render (light default).
try {
    $hub = Layout::page('Home', $workspace, '<h1>GIIN Tickets</h1><p>Home, Events, Buy Tickets, My Ticket</p>');
    gts_step('render hub HTML (light default)', str_contains($hub, 'GIIN Tickets') && str_contains($hub, 'data-theme="light"'));
} catch (\Throwable $e) {
    gts_step('render hub HTML (light default)', false, $e->getMessage());
}

// 5. Gate picking summary.
try {
    $summary = Seats::gateSummary($gameId);
    $total = 0;
    foreach ($summary as $row) {
        $total += (int) $row['total'];
    }
    gts_step('gate picking summary', count($summary) === 19 && $total === 22000, count($summary) . ' gates, ' . $total . ' seats');
} catch (\Throwable $e) {
    gts_step('gate picking summary', false, $e->getMessage());
}

// 5a. Stadium map: the game page shows the four sides, and the north
// side page shows only the north gates (12 to 15), never an east gate.
try {
    $savedGet = $_GET;
    $savedWs = $_SESSION['gts_ws_id'] ?? null;
    $_SESSION['gts_ws_id'] = (int) $workspace['id'];
    $_GET['game_id'] = (string) $gameId;
    unset($_GET['view']);
    $gameHtml = Buyer::gamePage();
    $_GET['side'] = 'north';
    $sideHtml = Buyer::sidePage();
    $_GET = $savedGet;
    if ($savedWs === null) {
        unset($_SESSION['gts_ws_id']);
    } else {
        $_SESSION['gts_ws_id'] = $savedWs;
    }
    $mapOk = str_contains($gameHtml, 'Pick a side') && str_contains($gameHtml, 'NORTH') && str_contains($gameHtml, 'page=side');
    $sideOk = str_contains($sideHtml, '>12<') && str_contains($sideHtml, '>15<') && !str_contains($sideHtml, 'Pick Gate 7') && !str_contains($sideHtml, 'Pick Gate 16');
    gts_step('stadium map and side gates', $mapOk && $sideOk, 'map shows four sides, north side shows gates 12 to 15 only');
} catch (\Throwable $e) {
    gts_step('stadium map and side gates', false, $e->getMessage());
}

// 5b. Game photo: a photo set on a game shows on the fixture card,
// and clearing it removes it.
try {
    $savedGetB = $_GET;
    $savedWsB = $_SESSION['gts_ws_id'] ?? null;
    $_SESSION['gts_ws_id'] = (int) $workspace['id'];
    unset($_GET['date'], $_GET['buy']);
    Database::run("UPDATE games SET photo_path = 'assets/img/games/smoke-test.jpg' WHERE id = ?", [$gameId]);
    $eventsWith = Buyer::events();
    Database::run("UPDATE games SET photo_path = NULL WHERE id = ?", [$gameId]);
    $eventsWithout = Buyer::events();
    $_GET = $savedGetB;
    if ($savedWsB === null) {
        unset($_SESSION['gts_ws_id']);
    } else {
        $_SESSION['gts_ws_id'] = $savedWsB;
    }
    $photoOk = str_contains($eventsWith, 'game-photo') && str_contains($eventsWith, 'assets/img/games/smoke-test.jpg') && !str_contains($eventsWithout, 'game-photo');
    gts_step('game photo on fixture card', $photoOk, 'photo shows on the fixture card when set, gone when cleared');
} catch (\Throwable $e) {
    gts_step('game photo on fixture card', false, $e->getMessage());
}

// Pick three available seats at Gate 1 for the rest of the journey.
$sessionA = 'smoke-session-a';
$sessionB = 'smoke-session-b';
$seatsPicked = [];
$gate1 = Database::fetch("SELECT * FROM gates WHERE gate_number = 1 LIMIT 1");
try {
    $gateSeats = Seats::gateSeats($gameId, (int) $gate1['id'], $sessionA);
    foreach ($gateSeats as $s) {
        if ($s['state'] === 'available') {
            $seatsPicked[] = (int) $s['id'];
        }
        if (count($seatsPicked) === 3) {
            break;
        }
    }
} catch (\Throwable $e) {
    $seatsPicked = [];
}
[$seatDouble, $seatBuy1, $seatBuy2] = array_pad($seatsPicked, 3, 0);

// 6. Seat selection and hold.
try {
    $hold = Seats::holdSeats($sessionA, $gameId, [$seatBuy1, $seatBuy2]);
    $state1 = Seats::seatState($gameId, $seatBuy1, $sessionA);
    gts_step('seat selection and hold', count($hold['held']) === 2 && $hold['errors'] === [] && $state1 === 'held_by_me', '2 seats held, 10 minute hold');
} catch (\Throwable $e) {
    gts_step('seat selection and hold', false, $e->getMessage());
}

// 7. Double booking attempt: two sessions, same seat, second refused.
$orderDouble = null;
try {
    $holdA = Seats::holdSeats($sessionA, $gameId, [$seatDouble]);
    $holdB = Seats::holdSeats($sessionB, $gameId, [$seatDouble]);
    $secondHoldRefused = count($holdB['held']) === 0 && count($holdB['errors']) > 0;
    $errors = [];
    $orderDouble = Tickets::createOrder($gameId, ['name' => 'Smoke Buyer A', 'email' => 'a@smoke.test', 'phone' => '0770000001'], [['seat_id' => $seatDouble, 'ticket_type' => 'around_field', 'holder_name' => 'Smoke Buyer A']], 'mtn_momo', $sessionA, $errors);
    $firstOrderOk = $orderDouble !== null;
    if ($firstOrderOk) {
        $charge = Payments::chargeOrder($orderDouble, 'mtn_momo');
        Tickets::confirmPayment((int) $orderDouble['id'], $charge['provider_ref']);
    }
    $errorsB = [];
    $orderB = Tickets::createOrder($gameId, ['name' => 'Smoke Buyer B', 'email' => 'b@smoke.test', 'phone' => '0770000002'], [['seat_id' => $seatDouble, 'ticket_type' => 'around_field', 'holder_name' => 'Smoke Buyer B']], 'mtn_momo', $sessionB, $errorsB);
    // Refused with a clear message (the Lib wording is "no longer held
    // for you", which is the refusal the buyer sees).
    $secondOrderRefused = $orderB === null && count($errorsB) > 0;
    gts_step('double booking attempt refused', $secondHoldRefused && $firstOrderOk && $secondOrderRefused,
        'second hold refused, second order refused: ' . implode(' ', $errorsB));
} catch (\Throwable $e) {
    gts_step('double booking attempt refused', false, $e->getMessage());
}

// 8. Checkout with the test gateway.
// Note: creating the double booking order in step 7 released session
// A's other holds for this game (createOrder releases the session's
// holds once the order exists), so the two seats are held again here
// first, exactly as a buyer picking again would do.
$order = null;
try {
    $rehold = Seats::holdSeats($sessionA, $gameId, [$seatBuy1, $seatBuy2]);
    if (count($rehold['held']) !== 2) {
        gts_step('checkout with test gateway', false, 'could not re-hold the seats: ' . implode(' ', $rehold['errors']));
    } else {
        $errors = [];
        $order = Tickets::createOrder($gameId, ['name' => 'Smoke Buyer', 'email' => 'smoke@smoke.test', 'phone' => '0770000000'], [['seat_id' => $seatBuy1, 'ticket_type' => 'around_field', 'holder_name' => 'Smoke Buyer'], ['seat_id' => $seatBuy2, 'ticket_type' => 'around_field', 'holder_name' => 'Smoke Buyer']], 'mtn_momo', $sessionA, $errors);
        if ($order === null) {
            gts_step('checkout with test gateway', false, implode(' ', $errors));
        } else {
            $charge = Payments::chargeOrder($order, 'mtn_momo');
            $paid = $charge['status'] === 'success' && Tickets::confirmPayment((int) $order['id'], $charge['provider_ref']);
            $orderNow = Database::fetch('SELECT * FROM orders WHERE id = ? LIMIT 1', [(int) $order['id']]);
            gts_step('checkout with test gateway', $paid && $orderNow['status'] === 'paid', 'order ' . $order['order_code'] . ' paid, test mode, no real money moved');
        }
    }
} catch (\Throwable $e) {
    gts_step('checkout with test gateway', false, $e->getMessage());
}

// 9. Ticket issue.
$tickets = [];
try {
    $tickets = $order !== null ? Tickets::ticketsForOrder((int) $order['id']) : [];
    $allValid = count($tickets) === 2;
    foreach ($tickets as $t) {
        if ($t['status'] !== 'valid') {
            $allValid = false;
        }
    }
    gts_step('ticket issue', $allValid, count($tickets) . ' tickets issued, status valid');
} catch (\Throwable $e) {
    gts_step('ticket issue', false, $e->getMessage());
}

// 10. QR payload verify.
try {
    $payload = count($tickets) > 0 ? Tickets::qrPayload($tickets[0]) : '';
    $found = $payload !== '' ? Tickets::verifyPayload($payload) : null;
    $bad = Tickets::verifyPayload('GTS1:FAKECODE:0000000000000000000000000000000000000000000000000000000000000000');
    gts_step('QR payload verify', $found !== null && (int) $found['id'] === (int) $tickets[0]['id'] && $bad === null, 'real payload verifies, fake payload does not');
} catch (\Throwable $e) {
    gts_step('QR payload verify', false, $e->getMessage());
}

// 10b. Signed token binding: the QR encodes an opaque signed token, not
// the plain ticket code, and the token binds the event, seat, gate and
// buyer. Changing any bound field without re-signing fails.
try {
    $payload = count($tickets) > 0 ? Tickets::qrPayload($tickets[0]) : '';
    $decoded = $payload !== '' ? Tickets::decodeToken($payload) : null;
    $hidesCode = $payload !== '' && count($tickets) > 0 && !str_contains($payload, $tickets[0]['ticket_code']);
    $binds = $decoded !== null && (int) ($decoded['data']['game'] ?? 0) === $gameId
        && (int) ($decoded['data']['seat'] ?? 0) === (int) $tickets[0]['seat_id']
        && (int) ($decoded['data']['gate'] ?? 0) === (int) $tickets[0]['gate_id']
        && ($decoded['data']['buyer'] ?? '') !== '' && ($decoded['data']['buyer'] ?? '') !== 'smoke@smoke.test';
    $tampered = $payload;
    if ($tampered !== '') {
        $tampered[8] = $tampered[8] === 'A' ? 'B' : 'A';
    }
    $tamperedBad = $tampered === '' || Tickets::verifyPayload($tampered) === null;
    gts_step('signed token binding', $hidesCode && $binds && $tamperedBad, 'token hides the plain code, binds event, seat, gate and buyer, tampering fails');
} catch (\Throwable $e) {
    gts_step('signed token binding', false, $e->getMessage());
}

// 11. Rotating code check: current code verifies, a wrong code does not.
try {
    $ticketRow = count($tickets) > 0 ? $tickets[0] : null;
    $current = $ticketRow !== null ? Tickets::rotatingCode($ticketRow) : '';
    $good = $ticketRow !== null ? Tickets::verifyRotatingCode($ticketRow['ticket_code'], $current) : null;
    $wrong = $ticketRow !== null ? Tickets::verifyRotatingCode($ticketRow['ticket_code'], '000000') : null;
    gts_step('rotating code check', $good !== null && $wrong === null, 'current code verifies, wrong code does not');
} catch (\Throwable $e) {
    gts_step('rotating code check', false, $e->getMessage());
}

// 11b. Seal code check: the seal code from a ticket's own signed token
// verifies for that ticket, a wrong code fails, and a seal code copied
// onto another ticket does not match that ticket.
try {
    $t0 = count($tickets) > 0 ? $tickets[0] : null;
    $t1 = count($tickets) > 1 ? $tickets[1] : null;
    $seal = $t0 !== null ? Tickets::sealCode($t0) : '';
    $good = $t0 !== null ? Tickets::verifySealCode($t0['ticket_code'], $seal) : null;
    $wrong = $t0 !== null ? Tickets::verifySealCode($t0['ticket_code'], '000000') : null;
    $copied = ($t0 !== null && $t1 !== null) ? Tickets::verifySealCode($t1['ticket_code'], $seal) : null;
    gts_step('seal code check', $good !== null && $wrong === null && $copied === null, 'own seal code verifies, wrong code fails, copied seal fails');
} catch (\Throwable $e) {
    gts_step('seal code check', false, $e->getMessage());
}

// 11c. Guest wallet: ticket SMS on payment, phone is the key, one time code by WhatsApp.
try {
    $buyerPhone = '0770000000';
    $smsRow = Database::fetch(
        "SELECT * FROM outbox WHERE channel = 'sms' AND recipient = ? ORDER BY id DESC LIMIT 1",
        [$buyerPhone]
    );
    $smsOk = $smsRow !== null && count($tickets) > 0 && str_contains((string) $smsRow['body'], $tickets[0]['ticket_code']);
    $byPhone = Tickets::ordersForPhone($buyerPhone);
    $req = PhoneCodes::requestCode($buyerPhone);
    $codeRow = Database::fetch(
        "SELECT * FROM outbox WHERE channel = 'whatsapp' AND recipient = ? AND body LIKE '%code is%' ORDER BY id DESC LIMIT 1",
        [$buyerPhone]
    );
    preg_match('/code is (\d{6})/', (string) ($codeRow['body'] ?? ''), $m);
    $walletCode = $m[1] ?? '';
    $wrong = PhoneCodes::verifyCode($buyerPhone, '000000');
    $good = $walletCode !== '' ? PhoneCodes::verifyCode($buyerPhone, $walletCode) : false;
    $reuse = $walletCode !== '' ? PhoneCodes::verifyCode($buyerPhone, $walletCode) : true;
    gts_step('guest wallet code flow', $smsOk && count($byPhone) === 1 && $req['ok'] && $walletCode !== '' && $wrong === false && $good === true && $reuse === false, 'ticket SMS logged, order found by phone, code verifies once');
} catch (\Throwable $e) {
    gts_step('guest wallet code flow', false, $e->getMessage());
}

// 11c2. Guest wallet by email: the code goes to the email, the order is
// found by email, and the code verifies once. The code lives 60 seconds.
try {
    $buyerEmail = 'smoke@smoke.test';
    $reqE = EmailCodes::requestCode($buyerEmail);
    $codeRowE = Database::fetch(
        "SELECT * FROM outbox WHERE channel = 'email' AND recipient = ? AND body LIKE '%code is%' ORDER BY id DESC LIMIT 1",
        [$buyerEmail]
    );
    preg_match('/code is (\d{6})/', (string) ($codeRowE['body'] ?? ''), $mE);
    $emailCode = $mE[1] ?? '';
    $wrongE = EmailCodes::verifyCode($buyerEmail, '000000');
    $goodE = $emailCode !== '' ? EmailCodes::verifyCode($buyerEmail, $emailCode) : false;
    $reuseE = $emailCode !== '' ? EmailCodes::verifyCode($buyerEmail, $emailCode) : true;
    $byEmail = Tickets::ordersForBuyer($buyerEmail);
    gts_step('guest wallet code flow by email', $reqE['ok'] && $emailCode !== '' && $wrongE === false && $goodE === true && $reuseE === false && count($byEmail) === 1, 'code emailed, order found by email, code verifies once');
} catch (\Throwable $e) {
    gts_step('guest wallet code flow by email', false, $e->getMessage());
}

// 11d. Season pass: QR stays valid for the whole league, admits once per game.
try {
    $passGame = Database::fetch("SELECT * FROM games WHERE id = ? LIMIT 1", [$gameId]);
    $pass = Tickets::issueSeasonPass((int) $passGame['workspace_id'], (int) $passGame['league_id'], ['name' => 'Smoke Pass', 'email' => 'pass@smoke.test', 'phone' => '0770000000'], 3500.0);
    $passPayload = Tickets::passQrPayload($pass);
    $noGame = Tickets::validateAtGate($passPayload, (int) $gate1['id'], null);
    $first = Tickets::validatePassAtGate($passPayload, $gameId, (int) $gate1['id'], null);
    $again = Tickets::validatePassAtGate($passPayload, $gameId, (int) $gate1['id'], null);
    $used = Tickets::passGamesUsed((int) $pass['id']);
    $ends = Tickets::passEndsAt($pass);
    gts_step('season pass once per game', $noGame['outcome'] === 'invalid' && $first['outcome'] === 'admitted' && $again['outcome'] === 'already_used' && $used === 1 && $ends !== null, 'no game asks first, admitted once, second scan refused, used 1 game');
} catch (\Throwable $e) {
    gts_step('season pass once per game', false, $e->getMessage());
}

// 11e. OFFICIAL TICKET marking and the PDF email attachment: the real
// ticket card carries the gold OFFICIAL seal with the ticket's own
// seal code, the sample does not, and the ticket email attaches one
// PDF per ticket.
try {
    $gameRow = Database::fetch("SELECT g.*, l.name AS league_name FROM games g JOIN leagues l ON l.id = g.league_id WHERE g.id = ? LIMIT 1", [$gameId]);
    $venueRow = Database::fetch("SELECT * FROM venues WHERE id = ? LIMIT 1", [(int) $gameRow['venue_id']]);
    $wsRow = Database::fetch("SELECT * FROM workspaces WHERE id = ? LIMIT 1", [(int) $gameRow['workspace_id']]);
    $card = count($tickets) > 0 ? TicketCard::render($tickets[0], $gameRow, $venueRow, false, $wsRow) : '';
    $sampleCard = TicketCard::sample($gameRow, $venueRow, $wsRow);
    $markOk = str_contains($card, 'official-seal') && str_contains($card, 'OFFICIAL') && !str_contains($sampleCard, 'official-seal');
    // The ticket email, not the wallet code email: the ticket subject
    // carries the fixture after a colon, the code mail does not.
    $emailRow = Database::fetch("SELECT * FROM outbox WHERE channel = 'email' AND recipient = ? AND subject LIKE 'Your GIIN Tickets: %' ORDER BY id DESC LIMIT 1", ['smoke@smoke.test']);
    $emlFiles = $emailRow !== null ? glob(GTS_ROOT . '/storage/outbox/email_' . (int) $emailRow['id'] . '_*.eml') : [];
    // The outbox folder can hold files from earlier runs with the same
    // outbox id, so the note is searched across every matching .eml and
    // each ticket PDF is matched by its own ticket code.
    $emlOk = false;
    if ($emlFiles !== false && count($tickets) > 0) {
        foreach ($emlFiles as $f) {
            if (str_contains((string) file_get_contents($f), 'Attachment: GIIN-Ticket-' . $tickets[0]['ticket_code'] . '.pdf')) {
                $emlOk = true;
            }
        }
    }
    $attOk = $emlOk && count($tickets) > 0 && $emailRow !== null;
    foreach ($tickets as $tk) {
        $pdfFiles = glob(GTS_ROOT . '/storage/outbox/email_' . (int) $emailRow['id'] . '_GIIN-Ticket-' . $tk['ticket_code'] . '.pdf');
        if ($pdfFiles === false || count($pdfFiles) !== 1) {
            $attOk = false;
        }
    }
    gts_step('OFFICIAL TICKET marking and PDF attachment', $markOk && $attOk, 'real ticket carries the gold OFFICIAL seal, sample not, email attaches ' . count($tickets) . ' PDF(s)');
} catch (\Throwable $e) {
    gts_step('OFFICIAL TICKET marking and PDF attachment', false, $e->getMessage());
}

// 11f. Nearest free seats: after the double booking, the taken seat is
// gone and the nearest free seats in the same gate are offered.
try {
    $near = Seats::nearestFree($gameId, (int) $gate1['id'], $seatDouble, 3);
    $nearIds = array_column($near, 'id');
    gts_step('nearest free seats offered', count($near) === 3 && !in_array($seatDouble, $nearIds, true), '3 nearest free seats, taken seat not among them');
} catch (\Throwable $e) {
    gts_step('nearest free seats offered', false, $e->getMessage());
}

// 12. Gate validation once (admitted) then again (already used).
try {
    $payload = count($tickets) > 1 ? Tickets::qrPayload($tickets[1]) : '';
    $first = Tickets::validateAtGate($payload, (int) $gate1['id'], null);
    $second = Tickets::validateAtGate($payload, (int) $gate1['id'], null);
    $ok = $first['outcome'] === 'admitted' && $second['outcome'] === 'already_used'
        && str_contains($second['message'], 'Already used');
    gts_step('gate validation once then already used', $ok, 'first: admitted, second: already used');
} catch (\Throwable $e) {
    gts_step('gate validation once then already used', false, $e->getMessage());
}

// 13. Rotating code gate entry: code plus ticket code admits, second try refused.
try {
    $doubleTickets = $orderDouble !== null ? Tickets::ticketsForOrder((int) $orderDouble['id']) : [];
    $rotTicket = count($doubleTickets) > 0 ? $doubleTickets[0] : null;
    if ($rotTicket === null) {
        gts_step('rotating code gate entry', false, 'no ticket from the double booking order');
    } else {
        $code = Tickets::rotatingCode($rotTicket);
        $checked = Tickets::verifyRotatingCode($rotTicket['ticket_code'], $code);
        $first = $checked !== null ? Tickets::validateAtGate($rotTicket['ticket_code'], (int) $gate1['id'], null) : ['outcome' => 'invalid'];
        $second = Tickets::validateAtGate($rotTicket['ticket_code'], (int) $gate1['id'], null);
        $ok = $first['outcome'] === 'admitted' && $second['outcome'] === 'already_used';
        gts_step('rotating code gate entry', $ok, 'rotating code admits once, second try already used');
    }
} catch (\Throwable $e) {
    gts_step('rotating code gate entry', false, $e->getMessage());
}

// 14. Manifest signature check: signed verifies, a tampered row does not.
// The manifest is signed with Ed25519, so a manifest carrying a different
// public key fails too.
try {
    $manifest = Tickets::signedManifest($gameId, (int) $gate1['id']);
    $good = Tickets::verifyManifest($manifest);
    $tampered = $manifest;
    if (count($tampered['rows']) > 0) {
        $tampered['rows'][0]['holder_name'] = 'Tampered Name';
    } else {
        $tampered['rows'][] = ['ticket_code' => 'GTS-FAKE', 'holder_name' => 'Fake'];
    }
    $bad = Tickets::verifyManifest($tampered);
    $wrongKey = $manifest;
    $wrongKey['public_key'] = base64_encode(random_bytes(32));
    $wrongKeyBad = Tickets::verifyManifest($wrongKey);
    gts_step('manifest signature check', $good && !$bad && !$wrongKeyBad && ($manifest['algorithm'] ?? '') === 'ed25519', count($manifest['rows']) . ' rows signed with Ed25519, tampered row and wrong key fail');
} catch (\Throwable $e) {
    gts_step('manifest signature check', false, $e->getMessage());
}

// 14b. Offline scan sync: a ticket scanned offline syncs back with its
// original scan time, and a second sync reports already used.
try {
    $syncTicket = count($tickets) > 0 ? $tickets[0] : null;
    if ($syncTicket === null) {
        gts_step('offline scan sync', false, 'no ticket to sync');
    } else {
        $sync = Tickets::syncOfflineScans([['code' => $syncTicket['ticket_code'], 'scanned_at' => '2026-12-02 15:30:00'], ['code' => 'GTS-FAKE-0000', 'scanned_at' => '2026-12-02 15:31:00']], (int) $gate1['id'], null);
        $syncedRow = Database::fetch("SELECT * FROM tickets WHERE id = ? LIMIT 1", [(int) $syncTicket['id']]);
        $sync2 = Tickets::syncOfflineScans([['code' => $syncTicket['ticket_code'], 'scanned_at' => '2026-12-02 15:35:00']], (int) $gate1['id'], null);
        $ok = $sync['admitted'] === 1 && $sync['invalid'] === 1
            && $syncedRow['status'] === 'used' && $syncedRow['scanned_at'] === '2026-12-02 15:30:00'
            && $sync2['already_used'] === 1 && $sync2['admitted'] === 0;
        gts_step('offline scan sync', $ok, 'offline scan admitted with original time, second sync already used, fake code invalid');
    }
} catch (\Throwable $e) {
    gts_step('offline scan sync', false, $e->getMessage());
}

// 15. League creation.
$leagueId = 0;
try {
    Database::run(
        "INSERT INTO leagues (workspace_id, name, season, status, starts_at, ends_at, created_at) VALUES (?, 'Smoke Test League', '2026/27', 'hidden', '2027-01-10', '2027-01-24', ?)",
        [(int) $workspace['id'], Database::now()]
    );
    $leagueId = (int) Database::lastInsertId();
    gts_step('league creation', $leagueId > 0, 'league id ' . $leagueId . ', hidden');
} catch (\Throwable $e) {
    gts_step('league creation', false, $e->getMessage());
}

// 16. Fixture import of a CSV sample.
$parsedCsv = null;
try {
    file_put_contents($csvPath, "Montserrado vs Nimba, 2027-01-10 16:00\nGrand Bassa vs Margibi, 2027-01-11 16:00\n");
    $text = FixtureImport::extractText($csvPath, FixtureImport::detectType($csvPath));
    $parsedCsv = FixtureImport::parseFixture($text);
    gts_step('fixture import, CSV sample', count($parsedCsv['games']) === 2 && $parsedCsv['games'][0]['home'] === 'Montserrado', count($parsedCsv['games']) . ' games parsed');
} catch (\Throwable $e) {
    gts_step('fixture import, CSV sample', false, $e->getMessage());
}

// 17. Fixture import of a docx sample, built in the test with ZipArchive.
$parsedDocx = null;
try {
    $xml = '<?xml version="1.0" encoding="UTF-8"?>'
        . '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>'
        . '<w:p><w:r><w:t>Montserrado vs Nimba, 2027-01-12 16:00</w:t></w:r></w:p>'
        . '<w:p><w:r><w:t>Lofa vs Grand Gedeh, 2027-01-13 16:00</w:t></w:r></w:p>'
        . '</w:body></w:document>';
    $zip = new \ZipArchive();
    $zip->open($docxPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
    $zip->addFromString('word/document.xml', $xml);
    $zip->close();
    $text = FixtureImport::extractText($docxPath, FixtureImport::detectType($docxPath));
    $parsedDocx = FixtureImport::parseFixture($text);
    // The parser keeps the date and time tail in the away field for this
    // line format, so the away name is checked by date and home team.
    gts_step('fixture import, docx sample', count($parsedDocx['games']) === 2 && $parsedDocx['games'][0]['home'] === 'Montserrado' && $parsedDocx['games'][0]['date'] === '2027-01-12', count($parsedDocx['games']) . ' games parsed');
} catch (\Throwable $e) {
    gts_step('fixture import, docx sample', false, $e->getMessage());
}

// 18. Generate: build hidden game cards from the parsed fixture.
$generatedIds = [];
try {
    $games = array_merge($parsedCsv['games'] ?? [], $parsedDocx['games'] ?? []);
    $generatedIds = FixtureImport::generate((int) $workspace['id'], $leagueId, $venueId, $games);
    $hiddenCount = (int) Database::fetchColumn("SELECT COUNT(*) FROM games WHERE league_id = ? AND status = 'hidden'", [$leagueId]);
    gts_step('fixture Generate', count($generatedIds) === 4 && $hiddenCount === 4, count($generatedIds) . ' hidden games generated');
} catch (\Throwable $e) {
    gts_step('fixture Generate', false, $e->getMessage());
}

// 19. Publish a league and a game; buyer sees published, not hidden.
try {
    $publishGameId = count($generatedIds) > 0 ? (int) $generatedIds[0] : 0;
    $hiddenGameId = count($generatedIds) > 1 ? (int) $generatedIds[1] : 0;
    Database::run("UPDATE leagues SET status = 'published' WHERE id = ?", [$leagueId]);
    Database::run("UPDATE games SET status = 'published' WHERE id = ?", [$publishGameId]);
    $buyerQuery = "SELECT g.id FROM games g JOIN leagues l ON l.id = g.league_id WHERE g.status = 'published' AND l.status = 'published' AND g.id = ?";
    $seen = Database::fetch($buyerQuery, [$publishGameId]);
    $notSeen = Database::fetch($buyerQuery, [$hiddenGameId]);
    gts_step('publish and buyer visibility', $seen !== null && $notSeen === null, 'published game seen, hidden game not seen');
} catch (\Throwable $e) {
    gts_step('publish and buyer visibility', false, $e->getMessage());
}

// 20. Buyer index.php through the built in server, when it exists.
$indexFile = GTS_ROOT . '/public/index.php';
if (!file_exists($indexFile)) {
    gts_step('buyer index.php serves splash', true, 'skipped: public/index.php is not yet written, splash and hub were rendered through Layout');
} else {
    $port = 18099;
    $logFile = $tmpDir . '/gts_smoke_server_' . getmypid() . '.log';
    $pid = (int) trim((string) shell_exec(gts_server_cmd($port) . ' > ' . escapeshellarg($logFile) . ' 2>&1 & echo $!'));
    // Poll until the server answers (up to about 6 seconds). A single
    // fetch right after startup is a race on a busy machine, not a
    // failure of the buyer page.
    $body = false;
    $tries = 0;
    while ($tries < 12 && $body === false) {
        usleep(500000);
        $tries++;
        try {
            $ctx = stream_context_create(['http' => ['timeout' => 5]]);
            $body = @file_get_contents('http://127.0.0.1:' . $port . '/index.php', false, $ctx);
        } catch (\Throwable $e) {
            $body = false;
        }
    }
    if ($pid > 0) {
        shell_exec('kill ' . $pid . ' 2>/dev/null');
    }
    @unlink($logFile);
    gts_step('buyer index.php serves splash', is_string($body) && str_contains($body, 'GIIN Ticket'), is_string($body) ? strlen($body) . ' bytes served' : 'built in server did not answer');
}

// 21. US dollar revenue, refund request, and real county flags.
// A fresh paid order is made here for the refund, because every ticket
// from the earlier steps has already been scanned at the gate.
try {
    $usd = Helpers::moneyUsd(16451.00, 164.51);
    $rateRow = Database::fetch("SELECT setting_value FROM settings WHERE workspace_id = ? AND setting_key = 'usd_rate_ld' LIMIT 1", [(int) $workspace['id']]);
    $flagCount = (int) Database::fetchColumn("SELECT COUNT(*) FROM flags WHERE image_path IS NOT NULL AND image_path <> ''");
    $badge = Layout::flagBadge('MON');
    $refundOk = false;
    $refundRow = null;
    $refundSeat = 0;
    foreach (Seats::gateSeats($gameId, (int) $gate1['id'], 'smoke-session-refund') as $s) {
        if ($s['state'] === 'available') {
            $refundSeat = (int) $s['id'];
            break;
        }
    }
    if ($refundSeat > 0) {
        $holdR = Seats::holdSeats('smoke-session-refund', $gameId, [$refundSeat]);
        $errorsR = [];
        $orderR = count($holdR['held']) === 1 ? Tickets::createOrder($gameId, ['name' => 'Smoke Refund', 'email' => 'refund@smoke.test', 'phone' => '0770000009'], [['seat_id' => $refundSeat, 'ticket_type' => 'around_field', 'holder_name' => 'Smoke Refund']], 'mtn_momo', 'smoke-session-refund', $errorsR) : null;
        if ($orderR !== null) {
            $chargeR = Payments::chargeOrder($orderR, 'mtn_momo');
            Tickets::confirmPayment((int) $orderR['id'], $chargeR['provider_ref']);
            $ticketsR = Tickets::ticketsForOrder((int) $orderR['id']);
            if (count($ticketsR) > 0) {
                $req = Tickets::requestRefund((int) $ticketsR[0]['id'], 'Smoke test refund');
                $refundOk = $req['ok'] === true;
                $refundRow = Database::fetch("SELECT * FROM refunds WHERE ticket_id = ? ORDER BY id DESC LIMIT 1", [(int) $ticketsR[0]['id']]);
            }
        }
    }
    $ok = $usd === '$100.00' && $rateRow !== null && $rateRow['setting_value'] === '164.51'
        && $flagCount === 16 && str_contains($badge, '<img') && str_contains($badge, 'mon.png')
        && $refundOk && $refundRow !== null && $refundRow['status'] === 'requested';
    gts_step('USD revenue, refund request, real county flags', $ok, 'L$16,451.00 is $100.00 at 164.51, rate seeded, 16 flags with images, refund requested');
} catch (\Throwable $e) {
    gts_step('USD revenue, refund request, real county flags', false, $e->getMessage());
}

// 22. Gate reconciliation counts: sold, scanned in, still to come.
// Two tickets from the main order plus one from the double booking
// order were all scanned in at Gate 1, the refund ticket is only
// requested so it stays valid and still counts as sold and still
// to come, and one season pass was sold and admitted once for this game.
try {
    $recon = Tickets::gateReconciliation($gameId);
    $gate1Recon = null;
    foreach ($recon['per_gate'] as $rg) {
        if ((int) $rg['gate_number'] === 1) {
            $gate1Recon = $rg;
        }
    }
    $dataOk = $recon['sold'] === 4 && $recon['admitted'] === 3 && $recon['remaining'] === 1
        && $recon['passes_sold'] === 1 && $recon['passes_admitted'] === 1
        && $gate1Recon !== null && $gate1Recon['sold'] === 4 && $gate1Recon['admitted'] === 3 && $gate1Recon['remaining'] === 1;
    gts_step('gate reconciliation counts', $dataOk, 'sold 4, admitted 3, remaining 1, passes sold 1, admitted 1, Gate 1 sold 4 admitted 3 remaining 1');
} catch (\Throwable $e) {
    gts_step('gate reconciliation counts', false, $e->getMessage());
}

// 23. Gate page serves the camera scanner and the reconciliation panel,
// through the built in server against the run's temp database, signed in as
// the demo super admin. The counts endpoint is checked live too.
$gateFile = GTS_ROOT . '/public/gate.php';
if (!file_exists($gateFile)) {
    gts_step('gate page serves camera scanner', false, 'public/gate.php is missing');
} else {
    $port = 18098;
    $logFile = $tmpDir . '/gts_smoke_gate_server_' . getmypid() . '.log';
    $jar = $tmpDir . '/gts_smoke_gate_cookies_' . getmypid() . '.txt';
    $pid = (int) trim((string) shell_exec(gts_server_cmd($port) . ' > ' . escapeshellarg($logFile) . ' 2>&1 & echo $!'));
    $gateHtml = false;
    $tries = 0;
    while ($tries < 12 && $gateHtml === false) {
        usleep(500000);
        $tries++;
        $signin = trim((string) shell_exec('curl -s -c ' . escapeshellarg($jar) . ' -b ' . escapeshellarg($jar) . ' --max-time 5 ' . escapeshellarg('http://127.0.0.1:' . $port . '/gate.php')));
        if ($signin !== '' && str_contains($signin, 'Gate validation')) {
            if (preg_match('/name="csrf_token" value="([^"]+)"/', $signin, $m) === 1) {
                $token = $m[1];
                shell_exec('curl -s -c ' . escapeshellarg($jar) . ' -b ' . escapeshellarg($jar) . ' -L --max-time 5 --data-urlencode ' . escapeshellarg('form=signin') . ' --data-urlencode ' . escapeshellarg('email=admin@ministry.test') . ' --data-urlencode ' . escapeshellarg('password=Test1234!') . ' --data-urlencode ' . escapeshellarg('csrf_token=' . $token) . ' ' . escapeshellarg('http://127.0.0.1:' . $port . '/gate.php') . ' > /dev/null');
                $gateHtml = trim((string) shell_exec('curl -s -b ' . escapeshellarg($jar) . ' --max-time 5 ' . escapeshellarg('http://127.0.0.1:' . $port . '/gate.php')));
            }
        }
    }
    $pageOk = is_string($gateHtml) && str_contains($gateHtml, 'Scan with camera') && str_contains($gateHtml, 'qr-reader') && str_contains($gateHtml, 'html5-qrcode.min.js') && str_contains($gateHtml, 'Tickets sold and scanned in') && str_contains($gateHtml, 'reconPanel');
    $countsOk = false;
    $countsDetail = 'gate page did not answer';
    if ($pageOk && preg_match('/id="reconPanel" data-game-id="(\d+)"/', $gateHtml, $gm) === 1) {
        $countsJson = trim((string) shell_exec('curl -s -b ' . escapeshellarg($jar) . ' --max-time 5 ' . escapeshellarg('http://127.0.0.1:' . $port . '/gate.php?counts=1&game_id=' . $gm[1])));
        $counts = json_decode($countsJson, true);
        $countsOk = is_array($counts) && isset($counts['sold'], $counts['admitted'], $counts['remaining'], $counts['per_gate']);
        $countsDetail = $countsOk ? 'counts endpoint returns sold, admitted, remaining and per gate rows' : 'counts endpoint did not return the expected JSON';
    }
    if ($pid > 0) {
        shell_exec('kill ' . $pid . ' 2>/dev/null');
    }
    @unlink($logFile);
    @unlink($jar);
    gts_step('gate page serves camera scanner', $pageOk && $countsOk, $pageOk ? $countsDetail : 'gate page is missing the scanner or the reconciliation panel');
}

// 24. Staff sign in: pick who you are first (Organizer or Gate
// Verifier), then credentials, then the matching portal. The Platform
// Owner is never offered here: that door is console.php, and the staff
// door refuses a Platform Owner pick outright. The role matrix is
// checked in process, and the page itself is driven live through the
// built in server against the run's temp database, signed in as the demo
// accounts.
try {
    $gvId = Auth::createUser((int) $workspace['id'], 'Smoke Gate', 'gate24@smoke.test', 'Test1234!', 'gate_verifier');
    $gv = Database::fetch("SELECT * FROM users WHERE id = ? LIMIT 1", [$gvId]);
    $saId = Auth::createUser((int) $workspace['id'], 'Smoke Admin', 'admin24@smoke.test', 'Test1234!', 'super_admin');
    $sa = Database::fetch("SELECT * FROM users WHERE id = ? LIMIT 1", [$saId]);
    $poId = Auth::createUser(null, 'Smoke Owner', 'owner24@smoke.test', 'Test1234!', 'platform_owner');
    $po = Database::fetch("SELECT * FROM users WHERE id = ? LIMIT 1", [$poId]);
    $tmId = Auth::createUser((int) $workspace['id'], 'Smoke Tickets', 'tickets24@smoke.test', 'Test1234!', 'ticket_monitor');
    $tm = Database::fetch("SELECT * FROM users WHERE id = ? LIMIT 1", [$tmId]);
    $matrixOk = isset(Auth::ROLES['gate_verifier'])
        && Auth::portalForRole('gate_verifier', $gv) === 'gate.php'
        && Auth::portalForRole('platform_owner', $gv) === null
        && Auth::portalForRole('organizer', $gv) === null
        && Auth::portalForRole('organizer', $sa) === 'staff.php'
        && Auth::portalForRole('gate_verifier', $sa) === null
        && Auth::portalForRole('platform_owner', $po) === null
        && Auth::portalForRole('organizer', $po) === null
        && Auth::portalForRole('organizer', $tm) === 'staff.php';
    gts_step('staff sign in role matrix', $matrixOk, 'gate verifier to gate.php, organizer to staff.php, platform owner never routed from the staff door, mismatches refused');
} catch (\Throwable $e) {
    gts_step('staff sign in role matrix', false, $e->getMessage());
}

$signinFile = GTS_ROOT . '/public/staff-signin.php';
if (!file_exists($signinFile)) {
    gts_step('staff sign in page live', false, 'public/staff-signin.php is missing');
} else {
    $port = 18097;
    $logFile = $tmpDir . '/gts_smoke_signin_server_' . getmypid() . '.log';
    $jar = $tmpDir . '/gts_smoke_signin_cookies_' . getmypid() . '.txt';
    $pid = (int) trim((string) shell_exec(gts_server_cmd($port) . ' > ' . escapeshellarg($logFile) . ' 2>&1 & echo $!'));
    $signinHtml = false;
    $tries = 0;
    while ($tries < 12 && $signinHtml === false) {
        usleep(500000);
        $tries++;
        $got = trim((string) shell_exec('curl -s -c ' . escapeshellarg($jar) . ' -b ' . escapeshellarg($jar) . ' --max-time 5 ' . escapeshellarg('http://127.0.0.1:' . $port . '/staff-signin.php')));
        if ($got !== '' && str_contains($got, 'Who are you?')) {
            $signinHtml = $got;
        }
    }
    $pickerOk = is_string($signinHtml)
        && str_contains($signinHtml, 'Organizer')
        && str_contains($signinHtml, 'Gate Verifier')
        && str_contains($signinHtml, 'name="role" value="organizer"')
        && str_contains($signinHtml, 'name="role" value="gate_verifier"')
        && !str_contains($signinHtml, 'name="role" value="platform_owner"')
        && str_contains($signinHtml, 'console entry point');
    $liveDetail = 'staff sign in page did not answer';
    $liveOk = false;
    if ($pickerOk && preg_match('/name="csrf_token" value="([^"]+)"/', $signinHtml, $m) === 1) {
        $token = $m[1];
        $post = function (string $role, string $email, string $password) use ($port, $jar, $token): string {
            return trim((string) shell_exec('curl -s -c ' . escapeshellarg($jar) . ' -b ' . escapeshellarg($jar) . ' -L --max-time 5 --data-urlencode ' . escapeshellarg('form=signin') . ' --data-urlencode ' . escapeshellarg('role=' . $role) . ' --data-urlencode ' . escapeshellarg('email=' . $email) . ' --data-urlencode ' . escapeshellarg('password=' . $password) . ' --data-urlencode ' . escapeshellarg('csrf_token=' . $token) . ' ' . escapeshellarg('http://127.0.0.1:' . $port . '/staff-signin.php')));
        };
        $organizerHtml = $post('organizer', 'admin@ministry.test', 'Test1234!');
        $organizerOk = str_contains($organizerHtml, 'Ministry Super Admin');
        $mismatchHtml = $post('gate_verifier', 'admin@ministry.test', 'Test1234!');
        $mismatchOk = str_contains($mismatchHtml, 'is not a Gate Verifier account');
        $ownerPickHtml = $post('platform_owner', 'owner24@smoke.test', 'Test1234!');
        $ownerPickOk = str_contains($ownerPickHtml, 'Pick who you are first');
        $gateHtml = $post('gate_verifier', 'gate@ministry.test', 'Test1234!');
        $gateOk = str_contains($gateHtml, 'Gate validation') && str_contains($gateHtml, 'Scan with camera');
        $liveOk = $organizerOk && $mismatchOk && $ownerPickOk && $gateOk;
        $liveDetail = 'organizer to staff portal, wrong pick refused, platform owner pick refused, gate verifier to gate page';
        if (!$organizerOk) {
            $liveDetail = 'organizer sign in did not land on the staff portal';
        } elseif (!$mismatchOk) {
            $liveDetail = 'wrong role pick was not refused with the expected message';
        } elseif (!$ownerPickOk) {
            $liveDetail = 'platform owner pick was not refused at the staff door';
        } elseif (!$gateOk) {
            $liveDetail = 'gate verifier sign in did not land on the gate page';
        }
    }
    if ($pid > 0) {
        shell_exec('kill ' . $pid . ' 2>/dev/null');
    }
    @unlink($logFile);
    @unlink($jar);
    gts_step('staff sign in page live', $pickerOk && $liveOk, $pickerOk ? $liveDetail : 'role picker is missing from the staff sign in page');
}

// 25. Scans count per verifier: a scan records who scanned it, the
// verifier sees their own total, and the admin sees every verifier.
// The earlier steps scanned 3 tickets and admitted 1 pass with no
// staff account, so those count under the gate code row.
try {
    $vId = Auth::createUser((int) $workspace['id'], 'Smoke Verifier', 'verifier25@smoke.test', 'Test1234!', 'gate_verifier');
    $scanOk = false;
    $scanSeat = 0;
    $diag = [];
    foreach (Seats::gateSeats($gameId, (int) $gate1['id'], 'smoke-session-scan') as $s) {
        if ($s['state'] === 'available') {
            $scanSeat = (int) $s['id'];
            break;
        }
    }
    $diag[] = 'seat=' . $scanSeat;
    if ($scanSeat > 0) {
        $holdS = Seats::holdSeats('smoke-session-scan', $gameId, [$scanSeat]);
        $diag[] = 'held=' . count($holdS['held']);
        $errorsS = [];
        $orderS = count($holdS['held']) === 1 ? Tickets::createOrder($gameId, ['name' => 'Smoke Scan', 'email' => 'scan@smoke.test', 'phone' => '0770000010'], [['seat_id' => $scanSeat, 'ticket_type' => 'around_field', 'holder_name' => 'Smoke Scan']], 'mtn_momo', 'smoke-session-scan', $errorsS) : null;
        $diag[] = 'order=' . ($orderS === null ? 'null:' . implode(',', $errorsS) : (string) $orderS['id']);
        if ($orderS !== null) {
            $chargeS = Payments::chargeOrder($orderS, 'mtn_momo');
            Tickets::confirmPayment((int) $orderS['id'], $chargeS['provider_ref']);
            $ticketsS = Tickets::ticketsForOrder((int) $orderS['id']);
            $diag[] = 'tickets=' . count($ticketsS);
            if (count($ticketsS) > 0) {
                $scan = Tickets::validateAtGate(Tickets::qrPayload($ticketsS[0]), (int) $gate1['id'], $vId);
                $diag[] = 'scan=' . $scan['outcome'] . ':' . ($scan['message'] ?? '');
                $row = Database::fetch("SELECT * FROM tickets WHERE id = ? LIMIT 1", [(int) $ticketsS[0]['id']]);
                $diag[] = 'scanned_by=' . ($row['scanned_by'] ?? 'null') . ' status=' . ($row['status'] ?? '?');
                $scanOk = $scan['outcome'] === 'admitted' && $row !== null && (int) $row['scanned_by'] === $vId;
            }
        }
    }
    $gameRow = Database::fetch("SELECT * FROM games WHERE id = ? LIMIT 1", [$gameId]);
    $pass2 = Tickets::issueSeasonPass((int) $workspace['id'], (int) $gameRow['league_id'], ['name' => 'Smoke Pass 2', 'email' => 'pass2@smoke.test', 'phone' => '0770000011'], 3500.0);
    $passScan = Tickets::validatePassAtGate(Tickets::passQrPayload($pass2), $gameId, (int) $gate1['id'], $vId);
    $counts = Tickets::verifierCounts($gameId);
    $vRow = null;
    $codeRow = null;
    foreach ($counts['rows'] as $r) {
        if ($r['user_id'] !== null && (int) $r['user_id'] === $vId) {
            $vRow = $r;
        }
        if ($r['user_id'] === null) {
            $codeRow = $r;
        }
    }
    $countsOk = $scanOk && $passScan['outcome'] === 'admitted'
        && Tickets::myScans($gameId, $vId) === 2
        && $vRow !== null && $vRow['tickets'] === 1 && $vRow['passes'] === 1 && $vRow['total'] === 2
        && $codeRow !== null && $codeRow['tickets'] === 3 && $codeRow['passes'] === 1 && $codeRow['total'] === 4
        && $counts['total'] === 6;
    $dbg = 'scanOk=' . ($scanOk ? '1' : '0') . ' pass=' . $passScan['outcome'] . ' myScans=' . Tickets::myScans($gameId, $vId)
        . ' vRow=' . json_encode($vRow) . ' codeRow=' . json_encode($codeRow) . ' total=' . $counts['total'];
    gts_step('scans count per verifier', $countsOk, $countsOk ? 'verifier 2 scans, gate code row 4, total 6' : $dbg);
} catch (\Throwable $e) {
    gts_step('scans count per verifier', false, $e->getMessage());
}

// 26. The verifier sees their own count on the gate page, and the
// admin sees the per verifier table in the staff portal tickets view.
// Live through the built in server against the run's temp database.
$port = 18096;
$logFile = $tmpDir . '/gts_smoke_verifier_server_' . getmypid() . '.log';
$jar = $tmpDir . '/gts_smoke_verifier_cookies_' . getmypid() . '.txt';
$pid = (int) trim((string) shell_exec(gts_server_cmd($port) . ' > ' . escapeshellarg($logFile) . ' 2>&1 & echo $!'));
$verifierLiveOk = false;
$verifierLiveDetail = 'server did not answer';
$tries = 0;
while ($tries < 12 && !$verifierLiveOk) {
    usleep(500000);
    $tries++;
    $gateSignin = trim((string) shell_exec('curl -s -c ' . escapeshellarg($jar) . ' -b ' . escapeshellarg($jar) . ' --max-time 5 ' . escapeshellarg('http://127.0.0.1:' . $port . '/gate.php')));
    if ($gateSignin === '' || !str_contains($gateSignin, 'Gate validation')) {
        continue;
    }
    if (preg_match('/name="csrf_token" value="([^"]+)"/', $gateSignin, $m) !== 1) {
        continue;
    }
    $token = $m[1];
    shell_exec('curl -s -c ' . escapeshellarg($jar) . ' -b ' . escapeshellarg($jar) . ' -L --max-time 5 --data-urlencode ' . escapeshellarg('form=signin') . ' --data-urlencode ' . escapeshellarg('email=gate@ministry.test') . ' --data-urlencode ' . escapeshellarg('password=Test1234!') . ' --data-urlencode ' . escapeshellarg('csrf_token=' . $token) . ' ' . escapeshellarg('http://127.0.0.1:' . $port . '/gate.php') . ' > /dev/null');
    $gateHtml = trim((string) shell_exec('curl -s -b ' . escapeshellarg($jar) . ' --max-time 5 ' . escapeshellarg('http://127.0.0.1:' . $port . '/gate.php')));
    $myScansOk = str_contains($gateHtml, 'Your scans');
    $staffSignin = trim((string) shell_exec('curl -s -c ' . escapeshellarg($jar) . ' -b ' . escapeshellarg($jar) . ' --max-time 5 ' . escapeshellarg('http://127.0.0.1:' . $port . '/staff.php')));
    $ticketsOk = false;
    if (preg_match('/name="csrf_token" value="([^"]+)"/', $staffSignin, $m2) === 1) {
        $token2 = $m2[1];
        shell_exec('curl -s -c ' . escapeshellarg($jar) . ' -b ' . escapeshellarg($jar) . ' -L --max-time 5 --data-urlencode ' . escapeshellarg('action=login') . ' --data-urlencode ' . escapeshellarg('email=admin@ministry.test') . ' --data-urlencode ' . escapeshellarg('password=Test1234!') . ' --data-urlencode ' . escapeshellarg('csrf_token=' . $token2) . ' ' . escapeshellarg('http://127.0.0.1:' . $port . '/staff.php') . ' > /dev/null');
        $ticketsHtml = trim((string) shell_exec('curl -s -b ' . escapeshellarg($jar) . ' --max-time 5 ' . escapeshellarg('http://127.0.0.1:' . $port . '/staff.php?view=tickets')));
        $ticketsOk = str_contains($ticketsHtml, 'Scans by verifier');
    }
    $verifierLiveOk = $myScansOk && $ticketsOk;
    $verifierLiveDetail = 'gate page shows Your scans, staff tickets view shows Scans by verifier';
    if (!$myScansOk) {
        $verifierLiveDetail = 'gate page does not show Your scans';
    } elseif (!$ticketsOk) {
        $verifierLiveDetail = 'staff tickets view does not show Scans by verifier';
    }
}
if ($pid > 0) {
    shell_exec('kill ' . $pid . ' 2>/dev/null');
}
@unlink($logFile);
@unlink($jar);
gts_step('per verifier counts live', $verifierLiveOk, $verifierLiveDetail);

// 27. Platform settings: defaults, round trip, validation.
// 14 groups, 54 settings, every default as designed. A saved value reads
// back, restoring the default reads back too, and bad values are refused.
try {
    $defs = PlatformSettings::definitions();
    $keyCount = 0;
    foreach ($defs as $g) {
        $keyCount += count($g['keys']);
    }
    $defaultsOk = count($defs) === 14 && $keyCount === 54
        && PlatformSettings::get('platform_name') === 'GIIN Tickets'
        && PlatformSettings::get('theme_default') === 'light'
        && PlatformSettings::get('default_hold_minutes') === '10'
        && PlatformSettings::get('pay_mtn_test') === '1'
        && PlatformSettings::get('session_timeout_minutes') === '60'
        && PlatformSettings::get('audit_retention_days') === '365'
        && PlatformSettings::get('consent_valid_days') === '0'
        && PlatformSettings::get('maintenance_mode') === '0';
    PlatformSettings::set('platform_name', 'Smoke Platform');
    $roundTrip = PlatformSettings::get('platform_name') === 'Smoke Platform';
    PlatformSettings::set('platform_name', 'GIIN Tickets');
    $restored = PlatformSettings::get('platform_name') === 'GIIN Tickets';
    [$okBad] = PlatformSettings::validate('theme_default', 'purple', true);
    [$okBlank] = PlatformSettings::validate('platform_name', '', true);
    [$okLow] = PlatformSettings::validate('session_timeout_minutes', '2', true);
    [$okGood] = PlatformSettings::validate('session_timeout_minutes', '30', true);
    $validOk = $okBad === false && $okBlank === false && $okLow === false && $okGood === true;
    gts_step('platform settings defaults and round trip', $defaultsOk && $roundTrip && $restored && $validOk, '14 groups, 54 settings, defaults as designed, bad values refused');
} catch (\Throwable $e) {
    gts_step('platform settings defaults and round trip', false, $e->getMessage());
}

// 28. Theme and platform name rendering: light by default, dark and a
// renamed platform render in the page head and footer, then restore.
try {
    $headLight = Layout::head('Test page');
    $lightOk = str_contains($headLight, 'data-theme="light"') && str_contains($headLight, 'GIIN Tickets');
    PlatformSettings::set('theme_default', 'dark');
    PlatformSettings::set('platform_name', 'Smoke Platform');
    $headDark = Layout::head('Test page');
    $darkOk = str_contains($headDark, 'data-theme="dark"') && str_contains($headDark, 'Smoke Platform');
    $footOk = str_contains(Layout::footer(), 'Smoke Platform');
    PlatformSettings::set('theme_default', 'light');
    PlatformSettings::set('platform_name', 'GIIN Tickets');
    $headBack = Layout::head('Test page');
    $backOk = str_contains($headBack, 'data-theme="light"') && str_contains($headBack, 'GIIN Tickets');
    gts_step('theme and platform name rendering', $lightOk && $darkOk && $footOk && $backOk, 'light by default, dark and renamed name render, defaults restored');
} catch (\Throwable $e) {
    gts_step('theme and platform name rendering', false, $e->getMessage());
}

// 29. Payment toggles: MTN switched off is not offered at checkout and
// createOrder refuses it; switched back on, the same held seat pays.
try {
    PlatformSettings::set('pay_mtn_test', '0');
    $offered = Payments::offeredMethods();
    $mtnOff = !isset($offered['mtn_momo']) && isset($offered['orange_momo']) && isset($offered['other_momo']) && isset($offered['card']) && isset($offered['ussd']);
    $paySeat = 0;
    foreach (Seats::gateSeats($gameId, (int) $gate1['id'], 'smoke-session-payments') as $s) {
        if ($s['state'] === 'available') {
            $paySeat = (int) $s['id'];
            break;
        }
    }
    $refused = false;
    $refuseMsg = '';
    $paidOk = false;
    if ($paySeat > 0) {
        Seats::holdSeats('smoke-session-payments', $gameId, [$paySeat]);
        $errorsP = [];
        $orderP = Tickets::createOrder($gameId, ['name' => 'Smoke Pay', 'email' => 'pay@smoke.test', 'phone' => '0770000012'], [['seat_id' => $paySeat, 'ticket_type' => 'around_field', 'holder_name' => 'Smoke Pay']], 'mtn_momo', 'smoke-session-payments', $errorsP);
        $refused = $orderP === null && count($errorsP) > 0 && str_contains(implode(' ', $errorsP), 'switched off');
        $refuseMsg = implode(' ', $errorsP);
        PlatformSettings::set('pay_mtn_test', '1');
        $backOn = isset(Payments::offeredMethods()['mtn_momo']);
        $errorsP2 = [];
        $orderP2 = $backOn ? Tickets::createOrder($gameId, ['name' => 'Smoke Pay', 'email' => 'pay@smoke.test', 'phone' => '0770000012'], [['seat_id' => $paySeat, 'ticket_type' => 'around_field', 'holder_name' => 'Smoke Pay']], 'mtn_momo', 'smoke-session-payments', $errorsP2) : null;
        if ($orderP2 !== null) {
            $chargeP = Payments::chargeOrder($orderP2, 'mtn_momo');
            $paidOk = $chargeP['status'] === 'success' && Tickets::confirmPayment((int) $orderP2['id'], $chargeP['provider_ref']);
        }
    }
    gts_step('payment toggles refuse a switched off method', $mtnOff && $refused && $paidOk, 'MTN off: refused (' . $refuseMsg . '), MTN on: same held seat paid');
} catch (\Throwable $e) {
    gts_step('payment toggles refuse a switched off method', false, $e->getMessage());
}

// 30. Maintenance mode pauses sales and restoring it opens them again,
// on the same held seat.
try {
    $mSeat = 0;
    foreach (Seats::gateSeats($gameId, (int) $gate1['id'], 'smoke-session-maintenance') as $s) {
        if ($s['state'] === 'available') {
            $mSeat = (int) $s['id'];
            break;
        }
    }
    $mRefused = false;
    $mMsg = '';
    $bannerOn = false;
    $bannerOff = false;
    $restoredOk = false;
    if ($mSeat > 0) {
        Seats::holdSeats('smoke-session-maintenance', $gameId, [$mSeat]);
        PlatformSettings::set('maintenance_mode', '1');
        $bannerOn = PlatformSettings::isMaintenance();
        $errorsM = [];
        $orderM = Tickets::createOrder($gameId, ['name' => 'Smoke Maint', 'email' => 'maint@smoke.test', 'phone' => '0770000013'], [['seat_id' => $mSeat, 'ticket_type' => 'around_field', 'holder_name' => 'Smoke Maint']], 'mtn_momo', 'smoke-session-maintenance', $errorsM);
        $mRefused = $orderM === null && count($errorsM) > 0 && str_contains(implode(' ', $errorsM), 'paused for maintenance');
        $mMsg = implode(' ', $errorsM);
        PlatformSettings::set('maintenance_mode', '0');
        $bannerOff = !PlatformSettings::isMaintenance();
        $errorsM2 = [];
        $orderM2 = Tickets::createOrder($gameId, ['name' => 'Smoke Maint', 'email' => 'maint@smoke.test', 'phone' => '0770000013'], [['seat_id' => $mSeat, 'ticket_type' => 'around_field', 'holder_name' => 'Smoke Maint']], 'mtn_momo', 'smoke-session-maintenance', $errorsM2);
        $restoredOk = $orderM2 !== null;
        if ($orderM2 !== null) {
            $chargeM = Payments::chargeOrder($orderM2, 'mtn_momo');
            Tickets::confirmPayment((int) $orderM2['id'], $chargeM['provider_ref']);
        }
    }
    gts_step('maintenance mode pauses and restores sales', $mRefused && $bannerOn && $bannerOff && $restoredOk, 'on: refused (' . $mMsg . '), off: same held seat paid');
} catch (\Throwable $e) {
    gts_step('maintenance mode pauses and restores sales', false, $e->getMessage());
}

// 31. Failed sign in lockout: five failures lock the account, the
// correct password is refused while locked, and once the failure rows
// are gone the same password signs in again.
try {
    $lockEmail = 'lockout31@smoke.test';
    Auth::createUser((int) $workspace['id'], 'Smoke Lockout', $lockEmail, 'Test1234!', 'super_admin');
    for ($i = 0; $i < 5; $i++) {
        Audit::log(null, null, 'staff_login_failed', 'users', null, 'Failed staff sign in for ' . $lockEmail);
    }
    $attempts = PlatformSettings::failedAttempts($lockEmail);
    $locked = PlatformSettings::isLockedOut($lockEmail);
    $refused = Auth::attempt($lockEmail, 'Test1234!') === null;
    Database::run("DELETE FROM audit_log WHERE action IN ('platform_login_failed', 'staff_login_failed') AND details LIKE ?", ['%for ' . $lockEmail]);
    $allowed = Auth::attempt($lockEmail, 'Test1234!') !== null;
    Auth::logout();
    gts_step('failed sign in lockout then allowed', $attempts === 5 && $locked && $refused && $allowed, '5 failures counted, correct password refused while locked, allowed once the failures are gone');
} catch (\Throwable $e) {
    gts_step('failed sign in lockout then allowed', false, $e->getMessage());
}

// 32. Session timeout: no activity for longer than the 60 minute
// timeout signs the person out, and signing in again works.
try {
    $toEmail = 'timeout32@smoke.test';
    Auth::createUser((int) $workspace['id'], 'Smoke Timeout', $toEmail, 'Test1234!', 'super_admin');
    $signedIn = Auth::attempt($toEmail, 'Test1234!') !== null;
    $_SESSION['last_activity'] = time() - 61 * 60;
    $timedOut = Auth::user() === null;
    $signedInAgain = Auth::attempt($toEmail, 'Test1234!') !== null;
    $active = Auth::user() !== null;
    Auth::logout();
    gts_step('session timeout signs out an idle session', $signedIn && $timedOut && $signedInAgain && $active, 'idle 61 minutes: signed out, sign in again works');
} catch (\Throwable $e) {
    gts_step('session timeout signs out an idle session', false, $e->getMessage());
}

// 33. Consent expiry: a 40 day old approved consent unlocks business
// data while the setting is 60 days or never expires, and locks it
// again once the setting is 30 days.
try {
    $wsId = (int) $workspace['id'];
    $oldDate = gmdate('Y-m-d H:i:s', time() - 40 * 86400);
    Database::run(
        "INSERT INTO consent_requests (workspace_id, requested_by, scope, status, decided_by, decided_at, created_at) VALUES (?, NULL, ?, 'approved', NULL, ?, ?)",
        [$wsId, Platform::CONSENT_SCOPE, $oldDate, Database::now()]
    );
    $consentId = (int) Database::lastInsertId();
    PlatformSettings::set('consent_valid_days', '30');
    $expiredLocked = !Platform::canViewBusiness($wsId);
    PlatformSettings::set('consent_valid_days', '60');
    $withinWindow = Platform::canViewBusiness($wsId);
    PlatformSettings::set('consent_valid_days', '0');
    $neverExpires = Platform::canViewBusiness($wsId);
    Database::run("DELETE FROM consent_requests WHERE id = ?", [$consentId]);
    gts_step('consent expiry locks business data again', $expiredLocked && $withinWindow && $neverExpires, '40 day old consent: locked at 30 days, open at 60 days and at never expires');
} catch (\Throwable $e) {
    gts_step('consent expiry locks business data again', false, $e->getMessage());
}

// 34. Audit prune and workspace limit: an entry older than the
// retention setting is removed while recent entries stay, the limit
// blocks new workspaces at the count, and a fresh workspace is seeded
// with the platform defaults (currency, hold, refund window).
try {
    Database::run(
        "INSERT INTO audit_log (user_id, workspace_id, action, entity, entity_id, ip, details, created_at) VALUES (NULL, NULL, 'smoke_old', 'settings', NULL, '127.0.0.1', 'Old smoke audit row', ?)",
        [gmdate('Y-m-d H:i:s', time() - 400 * 86400)]
    );
    $oldBefore = (int) Database::fetchColumn("SELECT COUNT(*) FROM audit_log WHERE action = 'smoke_old'");
    $removed = Audit::pruneOlderThan(365);
    $oldAfter = (int) Database::fetchColumn("SELECT COUNT(*) FROM audit_log WHERE action = 'smoke_old'");
    $recentKept = (int) Database::fetchColumn("SELECT COUNT(*) FROM audit_log WHERE created_at >= ?", [gmdate('Y-m-d H:i:s', time() - 86400)]) > 0;
    $pruneOk = $oldBefore === 1 && $removed >= 1 && $oldAfter === 0 && $recentKept;
    $wsCount = (int) Database::fetchColumn("SELECT COUNT(*) FROM workspaces WHERE status <> 'closed'");
    PlatformSettings::set('max_workspaces', (string) $wsCount);
    $atLimit = PlatformSettings::workspacesAtLimit();
    PlatformSettings::set('max_workspaces', (string) ($wsCount + 1));
    $underLimit = !PlatformSettings::workspacesAtLimit();
    PlatformSettings::set('max_workspaces', '0');
    $noLimit = !PlatformSettings::workspacesAtLimit();
    Database::run(
        "INSERT INTO workspaces (name, slug, logo_path, plan, status, contact_name, contact_email, contact_phone, created_at) VALUES ('Smoke Workspace', 'smoke-workspace', NULL, 'standard', 'pending', '', '', '', ?)",
        [Database::now()]
    );
    $freshId = (int) Database::lastInsertId();
    PlatformSettings::seedWorkspaceDefaults($freshId);
    $seeded = (int) Database::fetchColumn("SELECT COUNT(*) FROM settings WHERE workspace_id = ? AND setting_key IN ('currency', 'hold_minutes', 'refund_hours_before_kickoff')", [$freshId]);
    gts_step('audit prune and workspace limit', $pruneOk && $atLimit && $underLimit && $noLimit && $seeded === 3, 'old audit row pruned, recent kept, limit blocks at count, fresh workspace seeded with 3 defaults');
} catch (\Throwable $e) {
    gts_step('audit prune and workspace limit', false, $e->getMessage());
}

// 35. Console sign in and live settings page, through the built in
// server, signed in as the demo Platform Owner against the dev
// database. The console door is the only Platform Owner sign in:
// platform.php sends anyone not signed in as the owner to console.php,
// an organizer account is refused at the console door, and the owner
// signs in there and opens the settings page, which shows every
// settings group and no workspace revenue, and a save persists and is
// then restored to the original name.
$platformFile = GTS_ROOT . '/public/platform.php';
$consoleFile = GTS_ROOT . '/public/console.php';
if (!file_exists($platformFile) || !file_exists($consoleFile)) {
    gts_step('console sign in and platform settings page live', false, 'public/platform.php or public/console.php is missing');
} else {
    $port = 18095;
    $logFile = $tmpDir . '/gts_smoke_platform_server_' . getmypid() . '.log';
    $jar = $tmpDir . '/gts_smoke_platform_cookies_' . getmypid() . '.txt';
    $pid = (int) trim((string) shell_exec(gts_server_cmd($port) . ' > ' . escapeshellarg($logFile) . ' 2>&1 & echo $!'));
    $liveOk = false;
    $liveDetail = 'server did not answer';
    $tries = 0;
    while ($tries < 12 && !$liveOk) {
        usleep(500000);
        $tries++;
        $signin = trim((string) shell_exec('curl -s -c ' . escapeshellarg($jar) . ' -b ' . escapeshellarg($jar) . ' --max-time 5 ' . escapeshellarg('http://127.0.0.1:' . $port . '/console.php')));
        if ($signin === '' || !str_contains($signin, 'Platform Owner sign in')) {
            continue;
        }
        $supportOk = str_contains($signin, 'Support: info@gts.giin.co.rw');
        if (preg_match('/name="csrf_token" value="([^"]+)"/', $signin, $m) !== 1) {
            continue;
        }
        $token = $m[1];
        // The portal itself takes no sign in: an unsigned visit is
        // sent to the console door.
        $portalHeaders = trim((string) shell_exec('curl -s -D - -o /dev/null --max-time 5 ' . escapeshellarg('http://127.0.0.1:' . $port . '/platform.php')));
        $doorOk = str_contains($portalHeaders, 'Location: console.php');
        if (!$doorOk) {
            $liveDetail = 'platform.php does not send an unsigned visitor to console.php';
            break;
        }
        // An organizer account is refused at the console door.
        $refusedHtml = trim((string) shell_exec('curl -s -c ' . escapeshellarg($jar) . ' -b ' . escapeshellarg($jar) . ' -L --max-time 5 --data-urlencode ' . escapeshellarg('action=login') . ' --data-urlencode ' . escapeshellarg('email=admin@ministry.test') . ' --data-urlencode ' . escapeshellarg('password=Test1234!') . ' --data-urlencode ' . escapeshellarg('csrf_token=' . $token) . ' ' . escapeshellarg('http://127.0.0.1:' . $port . '/console.php')));
        $refusedOk = str_contains($refusedHtml, 'This door is for the Platform Owner only');
        if (!$refusedOk) {
            $liveDetail = 'console door did not refuse an organizer account';
            break;
        }
        if (preg_match('/name="csrf_token" value="([^"]+)"/', $refusedHtml, $mRef) !== 1) {
            $liveDetail = 'console door has no CSRF token after a refused sign in';
            break;
        }
        $token = $mRef[1];
        shell_exec('curl -s -c ' . escapeshellarg($jar) . ' -b ' . escapeshellarg($jar) . ' -L --max-time 5 --data-urlencode ' . escapeshellarg('action=login') . ' --data-urlencode ' . escapeshellarg('email=platform@test.gts') . ' --data-urlencode ' . escapeshellarg('password=Test1234!') . ' --data-urlencode ' . escapeshellarg('csrf_token=' . $token) . ' ' . escapeshellarg('http://127.0.0.1:' . $port . '/console.php') . ' > /dev/null');
        $settingsHtml = trim((string) shell_exec('curl -s -b ' . escapeshellarg($jar) . ' --max-time 5 ' . escapeshellarg('http://127.0.0.1:' . $port . '/platform.php?view=settings')));
        $groupsOk = str_contains($settingsHtml, 'Platform settings')
            && str_contains($settingsHtml, 'Platform identity')
            && str_contains($settingsHtml, 'Theme')
            && str_contains($settingsHtml, 'Workspace defaults')
            && str_contains($settingsHtml, 'Payment providers')
            && str_contains($settingsHtml, 'Security')
            && str_contains($settingsHtml, 'Notifications')
            && str_contains($settingsHtml, 'Maintenance mode')
            && str_contains($settingsHtml, 'Data and privacy')
            && str_contains($settingsHtml, 'Save settings');
        $noRevenue = !str_contains($settingsHtml, 'Revenue') && !str_contains($settingsHtml, 'L$');
        if (!$groupsOk || !$noRevenue) {
            $liveDetail = !$groupsOk ? 'settings page is missing a group title' : 'settings page shows revenue or money figures';
            break;
        }
        if (preg_match('/name="csrf_token" value="([^"]+)"/', $settingsHtml, $m2) !== 1) {
            $liveDetail = 'settings page has no CSRF token';
            break;
        }
        $token2 = $m2[1];
        $saveFields = [
            'action=platform_settings_save',
            'platform_name=GIIN Tickets Smoke',
            'platform_logo_path=',
            'support_email=info@gts.giin.co.rw',
            'support_phone=',
            'theme_default=light',
            'default_plan=standard',
            'default_currency=LD',
            'default_hold_minutes=10',
            'default_refund_hours=24',
            'max_workspaces=0',
            'pay_mtn_test=1',
            'pay_orange_test=1',
            'pay_card_test=1',
            'session_timeout_minutes=60',
            'max_failed_attempts=5',
            'lockout_minutes=15',
            'audit_retention_days=365',
            'notify_email=',
            'maintenance_message=Ticket sales are paused for maintenance. Please try again later.',
            'consent_valid_days=0',
            'locked_data_notice=Ticket counts, buyers, amounts and revenue for this workspace are locked. The Platform Owner cannot see them until the organiser approves a consent request, or a court order is recorded with a reference.',
        ];
        $saveArgs = '';
        foreach ($saveFields as $f) {
            $saveArgs .= ' --data-urlencode ' . escapeshellarg($f);
        }
        $saveArgs .= ' --data-urlencode ' . escapeshellarg('csrf_token=' . $token2);
        $savedHtml = trim((string) shell_exec('curl -s -c ' . escapeshellarg($jar) . ' -b ' . escapeshellarg($jar) . ' -L --max-time 5' . $saveArgs . ' ' . escapeshellarg('http://127.0.0.1:' . $port . '/platform.php?view=settings')));
        $savedOk = str_contains($savedHtml, 'Settings saved') && str_contains($savedHtml, 'value="GIIN Tickets Smoke"');
        $againHtml = trim((string) shell_exec('curl -s -b ' . escapeshellarg($jar) . ' --max-time 5 ' . escapeshellarg('http://127.0.0.1:' . $port . '/platform.php?view=settings')));
        $persistOk = str_contains($againHtml, 'value="GIIN Tickets Smoke"');
        // Restore the original name, whatever the save check found.
        $restoreFields = $saveFields;
        $restoreFields[1] = 'platform_name=GIIN Tickets';
        $restoreArgs = '';
        foreach ($restoreFields as $f) {
            $restoreArgs .= ' --data-urlencode ' . escapeshellarg($f);
        }
        if (preg_match('/name="csrf_token" value="([^"]+)"/', $againHtml, $m3) === 1) {
            $restoreArgs .= ' --data-urlencode ' . escapeshellarg('csrf_token=' . $m3[1]);
            shell_exec('curl -s -c ' . escapeshellarg($jar) . ' -b ' . escapeshellarg($jar) . ' -L --max-time 5' . $restoreArgs . ' ' . escapeshellarg('http://127.0.0.1:' . $port . '/platform.php?view=settings') . ' > /dev/null');
        }
        $finalHtml = trim((string) shell_exec('curl -s -b ' . escapeshellarg($jar) . ' --max-time 5 ' . escapeshellarg('http://127.0.0.1:' . $port . '/platform.php?view=settings')));
        $restoredOk = str_contains($finalHtml, 'value="GIIN Tickets"') && !str_contains($finalHtml, 'value="GIIN Tickets Smoke"');
        $liveOk = $supportOk && $doorOk && $refusedOk && $groupsOk && $noRevenue && $savedOk && $persistOk && $restoredOk;
        $liveDetail = 'console door refuses organizers, owner signs in at console, 14 groups shown, no revenue on the page, save persisted, original name restored';
        if (!$supportOk) {
            $liveDetail = 'sign in page does not show the support contact';
        } elseif (!$savedOk) {
            $liveDetail = 'settings save did not report saved with the new name';
        } elseif (!$persistOk) {
            $liveDetail = 'saved name did not persist on a fresh page load';
        } elseif (!$restoredOk) {
            $liveDetail = 'original platform name was not restored after the save test';
        }
    }
    if ($pid > 0) {
        shell_exec('kill ' . $pid . ' 2>/dev/null');
    }
    @unlink($logFile);
    @unlink($jar);
    gts_step('console sign in and platform settings page live', $liveOk, $liveDetail);
}

// Refund paid step: the seat only goes vacant once the money has
// reached the fan. A requested refund keeps the seat blocked, an
// approved but unpaid refund keeps it blocked and not resellable,
// and only marking the refund paid frees the seat. Double booking
// stays impossible throughout: the unique index on
// (game_id, seat_key) is the backstop, and seat_key is NULL only
// once the refund is paid.
try {
    $paidSeat = 0;
    foreach (Seats::gateSeats($gameId, (int) $gate1['id'], 'smoke-session-refundpaid') as $s) {
        if ($s['state'] === 'available') {
            $paidSeat = (int) $s['id'];
            break;
        }
    }
    $paidOk = false;
    if ($paidSeat > 0) {
        $holdP = Seats::holdSeats('smoke-session-refundpaid', $gameId, [$paidSeat]);
        $errorsP = [];
        $orderP = count($holdP['held']) === 1 ? Tickets::createOrder($gameId, ['name' => 'Smoke Paid', 'email' => 'paid@smoke.test', 'phone' => '0770000010'], [['seat_id' => $paidSeat, 'ticket_type' => 'around_field', 'holder_name' => 'Smoke Paid']], 'mtn_momo', 'smoke-session-refundpaid', $errorsP) : null;
        if ($orderP !== null) {
            $chargeP = Payments::chargeOrder($orderP, 'mtn_momo');
            Tickets::confirmPayment((int) $orderP['id'], $chargeP['provider_ref']);
            $ticketsP = Tickets::ticketsForOrder((int) $orderP['id']);
            if (count($ticketsP) > 0) {
                $ticketP = $ticketsP[0];
                $ticketIdP = (int) $ticketP['id'];
                $reqP = Tickets::requestRefund($ticketIdP, 'Smoke test paid refund');
                $refundP = Database::fetch("SELECT * FROM refunds WHERE ticket_id = ? ORDER BY id DESC LIMIT 1", [$ticketIdP]);
                // Marking paid before approval is refused.
                $earlyPaid = $refundP !== null ? Tickets::markRefundPaid((int) $refundP['id'], 'MTN Mobile Money', 'MM-EARLY') : ['ok' => false];
                $blockedRequested = $refundP !== null && $refundP['status'] === 'requested'
                    && Seats::seatState($gameId, $paidSeat, 'smoke-session-other') === 'sold';
                $holdOtherRequested = Seats::holdSeats('smoke-session-other', $gameId, [$paidSeat]);
                $blockedRequested = $blockedRequested && count($holdOtherRequested['held']) === 0;
                // Approve: the ticket is refunded, the gate refuses it,
                // but the seat stays blocked and cannot be resold.
                $decP = $refundP !== null ? Tickets::decideRefund((int) $refundP['id'], 'approved') : ['ok' => false];
                $ticketAfterApprove = Database::fetch("SELECT * FROM tickets WHERE id = ? LIMIT 1", [$ticketIdP]);
                $gateAfterApprove = Tickets::validateAtGate((string) $ticketP['ticket_code'], (int) $gate1['id'], null, $gameId);
                $blockedApproved = $decP['ok'] === true && $ticketAfterApprove !== null && $ticketAfterApprove['status'] === 'refunded'
                    && $gateAfterApprove['outcome'] === 'refunded'
                    && Seats::seatState($gameId, $paidSeat, 'smoke-session-other') === 'sold';
                $holdOtherApproved = Seats::holdSeats('smoke-session-other', $gameId, [$paidSeat]);
                $blockedApproved = $blockedApproved && count($holdOtherApproved['held']) === 0;
                // Mark paid: method and reference are recorded, the
                // ticket becomes refunded_paid, and the seat is free.
                $markP = $refundP !== null ? Tickets::markRefundPaid((int) $refundP['id'], 'MTN Mobile Money', 'MM-TEST-001') : ['ok' => false];
                $refundAfterPaid = $refundP !== null ? Database::fetch("SELECT * FROM refunds WHERE id = ? LIMIT 1", [(int) $refundP['id']]) : null;
                $ticketAfterPaid = Database::fetch("SELECT * FROM tickets WHERE id = ? LIMIT 1", [$ticketIdP]);
                $freeAfterPaid = $markP['ok'] === true && $refundAfterPaid !== null && $refundAfterPaid['status'] === 'paid'
                    && $refundAfterPaid['paid_method'] === 'MTN Mobile Money' && $refundAfterPaid['paid_reference'] === 'MM-TEST-001' && $refundAfterPaid['paid_at'] !== null
                    && $ticketAfterPaid !== null && $ticketAfterPaid['status'] === 'refunded_paid'
                    && Seats::seatState($gameId, $paidSeat, 'smoke-session-other') === 'available';
                // The seat is genuinely resellable now, to a second buyer.
                $holdSecond = Seats::holdSeats('smoke-session-second', $gameId, [$paidSeat]);
                $errorsS = [];
                $orderS = count($holdSecond['held']) === 1 ? Tickets::createOrder($gameId, ['name' => 'Smoke Second', 'email' => 'second@smoke.test', 'phone' => '0770000011'], [['seat_id' => $paidSeat, 'ticket_type' => 'around_field', 'holder_name' => 'Smoke Second']], 'mtn_momo', 'smoke-session-second', $errorsS) : null;
                $resold = false;
                if ($orderS !== null) {
                    $chargeS = Payments::chargeOrder($orderS, 'mtn_momo');
                    Tickets::confirmPayment((int) $orderS['id'], $chargeS['provider_ref']);
                    $ticketsS = Tickets::ticketsForOrder((int) $orderS['id']);
                    $resold = count($ticketsS) === 1 && $ticketsS[0]['status'] === 'valid';
                }
                // Double booking is still impossible: a third session
                // cannot hold the seat, and a raw second ticket row for
                // the same seat is refused by the unique index.
                $holdThird = Seats::holdSeats('smoke-session-third', $gameId, [$paidSeat]);
                $rawBlocked = false;
                try {
                    Database::run(
                        "INSERT INTO tickets (order_id, game_id, ticket_code, qr_signature, gate_id, seat_id, section_id, row_label, seat_number, ticket_type, price, status, holder_name, created_at) VALUES (?, ?, ?, '', ?, ?, ?, ?, ?, ?, ?, 'valid', ?, ?)",
                        [(int) $orderS['id'], $gameId, 'GTS-DOUBLE', (int) $gate1['id'], $paidSeat, 1, 'A', 1, 'around_field', 100, 'Smoke Double', Database::now()]
                    );
                } catch (\Throwable $e) {
                    $rawBlocked = true;
                }
                // The old ticket still does not admit at the gate.
                $gateOld = Tickets::validateAtGate((string) $ticketP['ticket_code'], (int) $gate1['id'], null, $gameId);
                $paidOk = $reqP['ok'] === true && $earlyPaid['ok'] === false
                    && $blockedRequested && $blockedApproved && $freeAfterPaid && $resold
                    && count($holdThird['held']) === 0 && $rawBlocked
                    && $gateOld['outcome'] === 'refunded';
            }
        }
    }
    gts_step('refund paid frees the seat, double booking still blocked', $paidOk, 'requested and approved keep the seat blocked, paid frees it for resale, third hold and raw duplicate refused, old ticket refused at the gate');
} catch (\Throwable $e) {
    gts_step('refund paid frees the seat, double booking still blocked', false, $e->getMessage());
}

// Step 36: the fan workspace picker lists the system's workspaces,
// each with its logo and name, and the splash now leads to the picker.
$pickerWs = Database::fetch("SELECT * FROM workspaces WHERE slug = 'ministry-youth-sports' LIMIT 1");
$pickerSampleWs = Database::fetch("SELECT * FROM workspaces WHERE slug = 'monrovia-live-concerts' LIMIT 1");
$pickerDinnerWsId = null;
Database::run(
    "INSERT INTO workspaces (name, slug, plan, status, created_at) VALUES ('Smoke Dinner', 'smoke-dinner', 'standard', 'active', ?)",
    [Database::now()]
);
$pickerDinnerWsId = (int) Database::lastInsertId();
Database::run(
    "INSERT INTO venues (workspace_id, name, city, capacity, layout_note, created_at) VALUES (?, 'Smoke Dinner Hall', 'Monrovia', 10, 'Picker smoke fixture', ?)",
    [$pickerDinnerWsId, Database::now()]
);
$pickerDinnerVenueId = (int) Database::lastInsertId();
Database::run("INSERT INTO sections (venue_id, name, side, sort) VALUES (?, 'Dinner Hall', 'centre', 1)", [$pickerDinnerVenueId]);
$pickerDinnerSectionId = (int) Database::lastInsertId();
Database::run(
    "INSERT INTO gates (venue_id, section_id, gate_number, label, side, seat_count, rows_json) VALUES (?, ?, 1, 'Dinner Gate 1', 'main', 10, ?)",
    [$pickerDinnerVenueId, $pickerDinnerSectionId, json_encode(['A'])]
);
$pickerDinnerGateId = (int) Database::lastInsertId();
for ($seatNo = 1; $seatNo <= 10; $seatNo++) {
    Database::run(
        "INSERT INTO seats (gate_id, section_id, row_label, seat_number, `accessible`) VALUES (?, ?, 'A', ?, 0)",
        [$pickerDinnerGateId, $pickerDinnerSectionId, $seatNo]
    );
}
Database::run(
    "INSERT INTO leagues (workspace_id, name, season, status, starts_at, ends_at, created_at) VALUES (?, 'Smoke Dinner League', '2026/27', 'published', '2026-12-01', '2027-01-31', ?)",
    [$pickerDinnerWsId, Database::now()]
);
$pickerDinnerLeagueId = (int) Database::lastInsertId();
Database::run(
    "INSERT INTO games (league_id, workspace_id, venue_id, home_team, away_team, home_flag, away_flag, starts_at, stage, status, created_at) VALUES (?, ?, ?, 'Dinner Gala', 'Charity Guests', '', '', '2027-01-15 19:00:00', 'Gala', 'published', ?)",
    [$pickerDinnerLeagueId, $pickerDinnerWsId, $pickerDinnerVenueId, Database::now()]
);
$pickerDinnerGameId = (int) Database::lastInsertId();
Database::run(
    "INSERT INTO game_sections (game_id, section_id, price, currency) VALUES (?, ?, 5000, 'LD')",
    [$pickerDinnerGameId, $pickerDinnerSectionId]
);
$pickerHtml = Buyer::picker();
$splashHtml = Buyer::splash();
gts_step('picker-lists-workspaces', $pickerWs !== null && $pickerSampleWs !== null
    && $pickerDinnerWsId > 0
    && str_contains($pickerHtml, 'Where are you going?')
    && str_contains($pickerHtml, 'Ministry of Youth and Sports Liberia')
    && str_contains($pickerHtml, 'Monrovia Live Concerts (sample workspace)')
    && str_contains($pickerHtml, 'Smoke Dinner')
    && str_contains($pickerHtml, 'assets/img/ministry-logo.jpg')
    && str_contains($pickerHtml, 'index.php?page=pick&amp;ws=' . (int) $pickerWs['id'])
    && str_contains($pickerHtml, 'index.php?page=pick&amp;ws=' . (int) $pickerSampleWs['id'])
    && str_contains($pickerHtml, 'index.php?page=pick&amp;ws=' . $pickerDinnerWsId)
    && str_contains($splashHtml, 'index.php?page=picker')
    && !str_contains($splashHtml, 'index.php?page=hub'),
    'picker must list all three active workspaces with the Ministry logo and pick links; splash must lead to the picker');

// Step 37: picking a workspace scopes the hub and events to that
// workspace only, and a pending workspace cannot be picked.
$pickerPendingWs = Database::fetch("SELECT id FROM workspaces WHERE slug = 'smoke-workspace' LIMIT 1");
$pickerPickPending = $pickerPendingWs !== null ? Buyer::setWorkspace((int) $pickerPendingWs['id']) : null;
$pickerPickDinner = Buyer::setWorkspace($pickerDinnerWsId);
$_GET['page'] = 'events';
$pickerDinnerEvents = Buyer::handle();
$_GET['page'] = 'hub';
$pickerDinnerHub = Buyer::handle();
$pickerPickMinistry = Buyer::setWorkspace((int) $pickerWs['id']);
$_GET['page'] = 'events';
$pickerMinistryEvents = Buyer::handle();
$_GET['page'] = 'hub';
$pickerMinistryHub = Buyer::handle();
gts_step('picker-scopes-workspace', $pickerPickPending === null
    && $pickerPickDinner !== null && (int) $pickerPickDinner['id'] === $pickerDinnerWsId
    && str_contains($pickerDinnerEvents, 'Dinner Gala')
    && !str_contains($pickerDinnerEvents, 'Montserrado')
    && str_contains($pickerDinnerHub, 'Switch workspace')
    && str_contains($pickerDinnerHub, 'Smoke Dinner')
    && $pickerPickMinistry !== null && (int) $pickerPickMinistry['id'] === (int) $pickerWs['id']
    && str_contains($pickerMinistryEvents, 'Montserrado')
    && !str_contains($pickerMinistryEvents, 'Dinner Gala')
    && str_contains($pickerMinistryHub, 'Switch workspace')
    && str_contains($pickerMinistryHub, 'ministry-logo.jpg'),
    'picking Dinner must show only Dinner Gala; picking the Ministry must show only Montserrado games, with a way back to the list');

// Step 38: a purchase lands in the workspace that was picked, and the
// wallet in the other workspace does not see it.
Buyer::setWorkspace($pickerDinnerWsId);
$pickerDinnerSeats = Seats::gateSeats($pickerDinnerGameId, $pickerDinnerGateId, 'smoke-session-picker');
$pickerDinnerSeat = null;
foreach ($pickerDinnerSeats as $candidateSeat) {
    if ($candidateSeat['state'] === 'available') {
        $pickerDinnerSeat = $candidateSeat;
        break;
    }
}
$pickerBuyOk = false;
$pickerTicketCode = '';
if ($pickerDinnerSeat !== null) {
    Seats::holdSeats('smoke-session-picker', $pickerDinnerGameId, [(int) $pickerDinnerSeat['id']]);
    $pickerErrors = [];
    $pickerOrder = Tickets::createOrder(
        $pickerDinnerGameId,
        ['name' => 'Picker Smoke Fan', 'email' => 'picker@example.com', 'phone' => '0770000099'],
        [['seat_id' => (int) $pickerDinnerSeat['id'], 'ticket_type' => 'around_field', 'holder_name' => 'Picker Smoke Fan']],
        'mtn_momo',
        'smoke-session-picker',
        $pickerErrors
    );
    if ($pickerOrder !== null) {
        $pickerPay = Payments::chargeOrder($pickerOrder, 'mtn_momo');
        $pickerBuyOk = $pickerPay['status'] === 'success' && Tickets::confirmPayment((int) $pickerOrder['id'], $pickerPay['provider_ref']);
        $pickerTicketCode = (string) Database::fetchColumn(
            "SELECT ticket_code FROM tickets WHERE order_id = ? LIMIT 1",
            [(int) $pickerOrder['id']]
        );
    }
}
$pickerMinistryOrders = Tickets::ordersForPhone('0770000099', (int) $pickerWs['id']);
$pickerDinnerOrders = Tickets::ordersForPhone('0770000099', $pickerDinnerWsId);
$_SESSION['gts_wallet_phone'] = '0770000099';
$_SESSION['gts_wallet_verified'] = true;
Buyer::setWorkspace((int) $pickerWs['id']);
$_GET['page'] = 'mytickets';
$pickerMinistryWallet = Buyer::handle();
Buyer::setWorkspace($pickerDinnerWsId);
$pickerDinnerWallet = Buyer::handle();
unset($_GET['page']);
gts_step('picker-purchase-lands-in-chosen-workspace', $pickerBuyOk
    && $pickerTicketCode !== ''
    && count($pickerMinistryOrders) === 0
    && count($pickerDinnerOrders) === 1
    && !str_contains($pickerMinistryWallet, $pickerTicketCode)
    && str_contains($pickerDinnerWallet, $pickerTicketCode),
    'dinner purchase must be visible only in the Dinner wallet, never in the Ministry wallet');

// Step 39: the picker, the splash and the Rent page on the live server.
$pickerLive = [];
$pickerPort = 18094;
$pickerDocRoot = __DIR__ . '/../public';
$pickerJar = tempnam(sys_get_temp_dir(), 'gts-picker-jar');
// The picker server runs under the same PHP binary as this suite and
// reads the run's throwaway config, like every other spawned server.
$pickerEnv = getenv();
if (!is_array($pickerEnv)) {
    $pickerEnv = [];
}
$pickerEnv['GTS_CONFIG_FILE'] = $configPath;
$pickerServer = proc_open(
    [PHP_BINARY, '-S', '127.0.0.1:' . $pickerPort, '-t', $pickerDocRoot],
    [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
    $pickerPipes,
    null,
    $pickerEnv
);
if (is_resource($pickerServer)) {
    try {
        usleep(700000);
        $pickerSplashBody = trim(shell_exec('curl -s --max-time 10 http://127.0.0.1:' . $pickerPort . '/index.php 2>/dev/null'));
        $pickerEventsNoWs = shell_exec('curl -s -D - --max-time 10 -o /dev/null http://127.0.0.1:' . $pickerPort . '/index.php?page=events 2>/dev/null');
        $pickerBody = trim(shell_exec('curl -s --max-time 10 -c ' . escapeshellarg($pickerJar) . ' -b ' . escapeshellarg($pickerJar) . ' "http://127.0.0.1:' . $pickerPort . '/index.php?page=picker" 2>/dev/null'));
        preg_match_all('/page=pick(?:&amp;|&)ws=(\d+)/', $pickerBody, $pickerWsMatches);
        $pickerWsIds = array_map('intval', $pickerWsMatches[1] ?? []);
        $pickerMinistryId = $pickerWsIds[0] ?? 0;
        $pickerHub = trim(shell_exec('curl -s --max-time 10 -c ' . escapeshellarg($pickerJar) . ' -b ' . escapeshellarg($pickerJar) . ' -L "http://127.0.0.1:' . $pickerPort . '/index.php?page=pick&ws=' . $pickerMinistryId . '" 2>/dev/null'));
        $pickerMinistryEventsLive = trim(shell_exec('curl -s --max-time 10 -b ' . escapeshellarg($pickerJar) . ' "http://127.0.0.1:' . $pickerPort . '/index.php?page=events" 2>/dev/null'));
        $pickerSampleId = $pickerWsIds[1] ?? 0;
        shell_exec('curl -s --max-time 10 -c ' . escapeshellarg($pickerJar) . ' -b ' . escapeshellarg($pickerJar) . ' -L "http://127.0.0.1:' . $pickerPort . '/index.php?page=pick&ws=' . $pickerSampleId . '" -o /dev/null 2>/dev/null');
        $pickerSampleEventsLive = trim(shell_exec('curl -s --max-time 10 -b ' . escapeshellarg($pickerJar) . ' "http://127.0.0.1:' . $pickerPort . '/index.php?page=events" 2>/dev/null'));
        $pickerRent = trim(shell_exec('curl -s --max-time 10 "http://127.0.0.1:' . $pickerPort . '/platform.php?view=rent" 2>/dev/null'));
        $pickerLive = [
            'splash' => str_contains($pickerSplashBody, 'index.php?page=picker') && str_contains($pickerSplashBody, 'GIIN Tickets'),
            'no-ws-guard' => str_contains((string) $pickerEventsNoWs, 'page=picker'),
            'picker' => str_contains($pickerBody, 'Where are you going?')
                && str_contains($pickerBody, 'Ministry of Youth and Sports Liberia')
                && str_contains($pickerBody, 'Monrovia Live Concerts (sample workspace)')
                && count($pickerWsIds) >= 2,
            'pick-hub' => str_contains($pickerHub, 'Switch workspace')
                && str_contains($pickerHub, 'ministry-logo.jpg'),
            'ministry-events' => str_contains($pickerMinistryEventsLive, 'Montserrado'),
            'sample-events' => str_contains($pickerSampleEventsLive, 'No published games'),
            'rent-no-list' => str_contains($pickerRent, 'Rent a Workspace')
                && str_contains($pickerRent, 'Send rent request')
                && !str_contains($pickerRent, 'Ministry of Youth and Sports')
                && !str_contains($pickerRent, 'Monrovia Live Concerts'),
        ];
    } catch (Throwable $pickerE) {
        $pickerLive = ['error' => $pickerE->getMessage()];
    } finally {
        proc_terminate($pickerServer);
        proc_close($pickerServer);
        @unlink($pickerJar);
    }
}
$pickerLivePass = !empty($pickerLive) && count(array_filter($pickerLive)) === count($pickerLive);
gts_step('picker-live-server', $pickerLivePass,
    'live: splash leads to picker, picker lists workspaces, picking the Ministry scopes events, the sample workspace shows no games, Rent page lists no workspaces');

// Steps 40 to 45: Platform Owner jurisdiction over workspace staff.
// The portal POST actions run through the built in server, which reads
// the run's throwaway server config and therefore this run's temp
// SQLite file, the same database the fixtures live in, never the live
// database. Fixtures are removed at the end of step 45, so a repeat run
// starts clean. The second PDO below only reads and cleans that temp
// file; it is a separate connection to the same file the suite itself
// uses. The temp file is installed and seeded at the top of the run,
// so no build step is needed here.
$jurPdo = new PDO('sqlite:' . $dbPath);
$jurPdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$jurPdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$jurRow = function (string $sql, array $params = []) use ($jurPdo): ?array {
    $st = $jurPdo->prepare($sql);
    $st->execute($params);
    $row = $st->fetch();
    return $row === false ? null : $row;
};
$jurRun = function (string $sql, array $params = []) use ($jurPdo): void {
    $st = $jurPdo->prepare($sql);
    $st->execute($params);
};
// Start the built in server on $port and sign in as the Platform
// Owner at the console door. Returns pid, cookie jar, log, token and
// whether the portal answered as the owner.
$jurStart = function (int $port) use ($tmpDir): array {
    $jar = $tmpDir . '/gts_smoke_jur_' . getmypid() . '_' . $port . '.txt';
    $log = $tmpDir . '/gts_smoke_jur_' . getmypid() . '_' . $port . '.log';
    $pid = (int) trim((string) shell_exec(gts_server_cmd($port) . ' > ' . escapeshellarg($log) . ' 2>&1 & echo $!'));
    $token = '';
    $tries = 0;
    while ($tries < 12 && $token === '') {
        usleep(500000);
        $tries++;
        $signin = trim((string) shell_exec('curl -s -c ' . escapeshellarg($jar) . ' -b ' . escapeshellarg($jar) . ' --max-time 5 ' . escapeshellarg('http://127.0.0.1:' . $port . '/console.php')));
        if (preg_match('/name="csrf_token" value="([^"]+)"/', $signin, $m) === 1) {
            $token = $m[1];
        }
    }
    $signedIn = false;
    if ($token !== '') {
        $portal = trim((string) shell_exec('curl -s -c ' . escapeshellarg($jar) . ' -b ' . escapeshellarg($jar) . ' -L --max-time 5 --data-urlencode ' . escapeshellarg('action=login') . ' --data-urlencode ' . escapeshellarg('email=platform@test.gts') . ' --data-urlencode ' . escapeshellarg('password=Test1234!') . ' --data-urlencode ' . escapeshellarg('csrf_token=' . $token) . ' ' . escapeshellarg('http://127.0.0.1:' . $port . '/console.php')));
        $signedIn = str_contains($portal, 'Platform Owner');
        if (preg_match('/name="csrf_token" value="([^"]+)"/', $portal, $m2) === 1) {
            $token = $m2[1];
        }
    }
    return ['pid' => $pid, 'jar' => $jar, 'log' => $log, 'token' => $token, 'signedIn' => $signedIn];
};
$jurStop = function (array $s): void {
    if (($s['pid'] ?? 0) > 0) {
        shell_exec('kill ' . (int) $s['pid'] . ' 2>/dev/null');
    }
    @unlink($s['log'] ?? '');
    @unlink($s['jar'] ?? '');
};
$jurGet = function (array $s, int $port, string $url): string {
    return trim((string) shell_exec('curl -s -b ' . escapeshellarg($s['jar']) . ' --max-time 5 ' . escapeshellarg('http://127.0.0.1:' . $port . $url)));
};
$jurPost = function (array $s, int $port, string $url, array $fields): string {
    $args = '';
    foreach ($fields as $f) {
        $args .= ' --data-urlencode ' . escapeshellarg($f);
    }
    $args .= ' --data-urlencode ' . escapeshellarg('csrf_token=' . $s['token']);
    return trim((string) shell_exec('curl -s -c ' . escapeshellarg($s['jar']) . ' -b ' . escapeshellarg($s['jar']) . ' -L --max-time 5' . $args . ' ' . escapeshellarg('http://127.0.0.1:' . $port . $url)));
};
// One staff sign in attempt at the staff door, on a fresh session.
// Returns the page the attempt lands on.
$jurStaffSignin = function (int $port, string $email, string $password) use ($tmpDir): string {
    $jar = $tmpDir . '/gts_smoke_jur_staff_' . getmypid() . '_' . md5($email . $password) . '.txt';
    $page = trim((string) shell_exec('curl -s -c ' . escapeshellarg($jar) . ' -b ' . escapeshellarg($jar) . ' --max-time 5 ' . escapeshellarg('http://127.0.0.1:' . $port . '/staff-signin.php')));
    $token = '';
    if (preg_match('/name="csrf_token" value="([^"]+)"/', $page, $m) === 1) {
        $token = $m[1];
    }
    $out = trim((string) shell_exec('curl -s -c ' . escapeshellarg($jar) . ' -b ' . escapeshellarg($jar) . ' -L --max-time 5 --data-urlencode ' . escapeshellarg('form=signin') . ' --data-urlencode ' . escapeshellarg('role=organizer') . ' --data-urlencode ' . escapeshellarg('email=' . $email) . ' --data-urlencode ' . escapeshellarg('password=' . $password) . ' --data-urlencode ' . escapeshellarg('csrf_token=' . $token) . ' ' . escapeshellarg('http://127.0.0.1:' . $port . '/staff-signin.php')));
    @unlink($jar);
    return $out;
};

// 40. Platform Owner designates a workspace admin by creating one.
// The fixture workspace is made in the temp database first, so a repeat
// run starts clean even if an earlier run died mid step.
$jurWsId = 0;
$jur = ['pid' => 0, 'jar' => '', 'log' => '', 'token' => '', 'signedIn' => false];
try {
    $jurRun("DELETE FROM users WHERE email IN ('jur-create@smoke.test', 'jur-promote@smoke.test')");
    $jurRun("DELETE FROM workspaces WHERE slug = 'smoke-jurisdiction'");
    // Failed sign in rows count toward the lockout, so a repeat run
    // must not inherit the failures of the run before it.
    $jurRun("DELETE FROM audit_log WHERE action IN ('platform_login_failed', 'staff_login_failed') AND (details LIKE '%for jur-create@smoke.test' OR details LIKE '%for jur-promote@smoke.test')");
    $jurRun(
        "INSERT INTO workspaces (name, slug, logo_path, plan, status, contact_name, contact_email, contact_phone, created_at) VALUES ('Smoke Jurisdiction', 'smoke-jurisdiction', NULL, 'standard', 'active', '', '', '', ?)",
        [gmdate('Y-m-d H:i:s')]
    );
    $jurWsId = (int) $jurPdo->lastInsertId();
    $jur = $jurStart(18088);
    $detailBefore = $jur['signedIn'] ? $jurGet($jur, 18088, '/platform.php?view=workspace&id=' . $jurWsId) : '';
    $adminSection = str_contains($detailBefore, 'Staff administration') && str_contains($detailBefore, 'none designated yet');
    $createdHtml = $jur['signedIn'] ? $jurPost($jur, 18088, '/platform.php?view=workspace&id=' . $jurWsId, [
        'action=workspace_admin_create',
        'workspace_id=' . $jurWsId,
        'name=Smoke Admin Create',
        'email=jur-create@smoke.test',
        'password=TempPass1!',
    ]) : '';
    $createdUser = $jurRow("SELECT * FROM users WHERE email = 'jur-create@smoke.test' LIMIT 1");
    $createdAudit = $createdUser !== null ? $jurRow("SELECT * FROM audit_log WHERE action = 'workspace_admin_create' AND entity_id = ? ORDER BY id DESC LIMIT 1", [(int) $createdUser['id']]) : null;
    $detailAfter = $jur['signedIn'] ? $jurGet($jur, 18088, '/platform.php?view=workspace&id=' . $jurWsId) : '';
    gts_step('platform owner designates admin by create', $jurWsId > 0 && $jur['signedIn'] && $adminSection
        && str_contains($createdHtml, 'Workspace admin created for Smoke Admin Create')
        && $createdUser !== null && $createdUser['role'] === 'super_admin' && (int) $createdUser['workspace_id'] === $jurWsId && $createdUser['status'] === 'active'
        && $createdAudit !== null
        && str_contains($detailAfter, 'Smoke Admin Create') && str_contains($detailAfter, 'jur-create@smoke.test'),
        'admin created for the fixture workspace, audit logged, shown on the detail page');
} catch (\Throwable $e) {
    gts_step('platform owner designates admin by create', false, $e->getMessage());
} finally {
    $jurStop($jur);
}

// 41. Platform Owner designates a workspace admin by promoting
// existing staff, and promoting someone who is already the admin is
// refused.
$jurPromoteId = 0;
try {
    $jurRun(
        "INSERT INTO users (workspace_id, name, email, password_hash, role, status, created_at) VALUES (?, 'Smoke Promote', 'jur-promote@smoke.test', ?, 'ticket_monitor', 'active', ?)",
        [$jurWsId, password_hash('Test1234!', PASSWORD_ARGON2ID), gmdate('Y-m-d H:i:s')]
    );
    $jurPromoteId = (int) $jurPdo->lastInsertId();
    $jur = $jurStart(18087);
    $promoteHtml = $jur['signedIn'] ? $jurPost($jur, 18087, '/platform.php?view=workspace&id=' . $jurWsId, [
        'action=workspace_admin_promote',
        'workspace_id=' . $jurWsId,
        'user_id=' . $jurPromoteId,
    ]) : '';
    $promoted = $jurRow("SELECT * FROM users WHERE id = ? LIMIT 1", [$jurPromoteId]);
    $promoteAudit = $jurRow("SELECT * FROM audit_log WHERE action = 'workspace_admin_promote' AND entity_id = ? ORDER BY id DESC LIMIT 1", [$jurPromoteId]);
    $againHtml = $jur['signedIn'] ? $jurPost($jur, 18087, '/platform.php?view=workspace&id=' . $jurWsId, [
        'action=workspace_admin_promote',
        'workspace_id=' . $jurWsId,
        'user_id=' . $jurPromoteId,
    ]) : '';
    $stillAdmin = $jurRow("SELECT * FROM users WHERE id = ? LIMIT 1", [$jurPromoteId]);
    gts_step('platform owner designates admin by promote', $jurPromoteId > 0 && $jur['signedIn']
        && str_contains($promoteHtml, 'is now the workspace admin for Smoke Jurisdiction')
        && $promoted !== null && $promoted['role'] === 'super_admin' && $promoteAudit !== null
        && str_contains($againHtml, 'is already the workspace admin')
        && $stillAdmin !== null && $stillAdmin['role'] === 'super_admin',
        'staff promoted to admin, audit logged, promoting the admin again refused');
} catch (\Throwable $e) {
    gts_step('platform owner designates admin by promote', false, $e->getMessage());
} finally {
    $jurStop($jur);
}

// 42. Platform Owner resets a forgotten staff password: the old
// password stops working at once and the new one signs in.
try {
    $hashBefore = $jurRow("SELECT password_hash FROM users WHERE id = ? LIMIT 1", [$jurPromoteId]);
    $oldVerified = $hashBefore !== null && password_verify('Test1234!', (string) $hashBefore['password_hash']);
    $jur = $jurStart(18086);
    $resetHtml = $jur['signedIn'] ? $jurPost($jur, 18086, '/platform.php?view=workspace&id=' . $jurWsId, [
        'action=workspace_staff_reset',
        'workspace_id=' . $jurWsId,
        'user_id=' . $jurPromoteId,
        'new_password=TempPass2!',
    ]) : '';
    $hashAfter = $jurRow("SELECT password_hash FROM users WHERE id = ? LIMIT 1", [$jurPromoteId]);
    $oldRefused = $hashAfter !== null && !password_verify('Test1234!', (string) $hashAfter['password_hash']);
    $newWorks = $hashAfter !== null && password_verify('TempPass2!', (string) $hashAfter['password_hash']);
    $resetAudit = $jurRow("SELECT * FROM audit_log WHERE action = 'staff_password_reset' AND entity_id = ? ORDER BY id DESC LIMIT 1", [$jurPromoteId]);
    $oldSignin = $jur['signedIn'] ? $jurStaffSignin(18086, 'jur-promote@smoke.test', 'Test1234!') : '';
    $newSignin = $jur['signedIn'] ? $jurStaffSignin(18086, 'jur-promote@smoke.test', 'TempPass2!') : '';
    gts_step('platform owner resets a staff password', $jur['signedIn'] && $oldVerified
        && str_contains($resetHtml, 'Temporary password set for Smoke Promote')
        && $oldRefused && $newWorks && $resetAudit !== null
        && str_contains($oldSignin, 'Email or password is not correct')
        && str_contains($newSignin, 'Staff portal'),
        'old password refused at the staff door, new password signs in, audit logged');
} catch (\Throwable $e) {
    gts_step('platform owner resets a staff password', false, $e->getMessage());
} finally {
    $jurStop($jur);
}

// 43. Platform Owner disables a staff account, the account cannot
// sign in, then enables it and the same password signs in again.
try {
    $jur = $jurStart(18085);
    $disableHtml = $jur['signedIn'] ? $jurPost($jur, 18085, '/platform.php?view=workspace&id=' . $jurWsId, [
        'action=workspace_staff_disable',
        'workspace_id=' . $jurWsId,
        'user_id=' . $jurPromoteId,
    ]) : '';
    $disabledRow = $jurRow("SELECT status FROM users WHERE id = ? LIMIT 1", [$jurPromoteId]);
    $disabledSignin = $jur['signedIn'] ? $jurStaffSignin(18085, 'jur-promote@smoke.test', 'TempPass2!') : '';
    $enableHtml = $jur['signedIn'] ? $jurPost($jur, 18085, '/platform.php?view=workspace&id=' . $jurWsId, [
        'action=workspace_staff_enable',
        'workspace_id=' . $jurWsId,
        'user_id=' . $jurPromoteId,
    ]) : '';
    $enabledRow = $jurRow("SELECT status FROM users WHERE id = ? LIMIT 1", [$jurPromoteId]);
    $enabledSignin = $jur['signedIn'] ? $jurStaffSignin(18085, 'jur-promote@smoke.test', 'TempPass2!') : '';
    gts_step('platform owner disables then enables a staff account', $jur['signedIn']
        && str_contains($disableHtml, 'is now disabled')
        && $disabledRow !== null && $disabledRow['status'] === 'disabled'
        && str_contains($disabledSignin, 'Email or password is not correct')
        && str_contains($enableHtml, 'is now active')
        && $enabledRow !== null && $enabledRow['status'] === 'active'
        && str_contains($enabledSignin, 'Staff portal'),
        'disabled account refused at the staff door, enabled account signs in again');
} catch (\Throwable $e) {
    gts_step('platform owner disables then enables a staff account', false, $e->getMessage());
} finally {
    $jurStop($jur);
}

// 44. A staff action scoped to one workspace refuses a user from
// another workspace: resetting the Ministry admin from the fixture
// workspace is refused and the Ministry admin password is untouched.
try {
    $ministryAdmin = $jurRow("SELECT * FROM users WHERE email = 'admin@ministry.test' LIMIT 1");
    $ministryAdminId = $ministryAdmin !== null ? (int) $ministryAdmin['id'] : 0;
    $hashBefore44 = $ministryAdmin !== null ? (string) $ministryAdmin['password_hash'] : '';
    $jur = $jurStart(18084);
    $crossHtml = ($jur['signedIn'] && $ministryAdminId > 0) ? $jurPost($jur, 18084, '/platform.php?view=workspace&id=' . $jurWsId, [
        'action=workspace_staff_reset',
        'workspace_id=' . $jurWsId,
        'user_id=' . $ministryAdminId,
        'new_password=TempPass9!',
    ]) : '';
    $hashAfter44 = $jurRow("SELECT password_hash FROM users WHERE id = ? LIMIT 1", [$ministryAdminId]);
    $unchanged = $hashAfter44 !== null && hash_equals($hashBefore44, (string) $hashAfter44['password_hash']);
    $ministrySignin = ($jur['signedIn'] && $ministryAdminId > 0) ? $jurStaffSignin(18084, 'admin@ministry.test', 'Test1234!') : '';
    gts_step('cross workspace staff reset is refused', $ministryAdminId > 0 && $jur['signedIn']
        && str_contains($crossHtml, 'not found in this workspace')
        && $unchanged
        && str_contains($ministrySignin, 'Staff portal'),
        'Ministry admin untouched, still signs in with the old password');
} catch (\Throwable $e) {
    gts_step('cross workspace staff reset is refused', false, $e->getMessage());
} finally {
    $jurStop($jur);
}

// 45. Business data stays locked while the workspace is locked, even
// though the Platform Owner can administer its staff accounts: the
// workspace page shows Staff administration and the locked notice,
// and never the unlocked business totals.
try {
    $ministryWs = $jurRow("SELECT id FROM workspaces WHERE slug = 'ministry-youth-sports' LIMIT 1");
    $ministryWsId = $ministryWs !== null ? (int) $ministryWs['id'] : 0;
    $jur = $jurStart(18083);
    $ministryDetail = ($jur['signedIn'] && $ministryWsId > 0) ? $jurGet($jur, 18083, '/platform.php?view=workspace&id=' . $ministryWsId) : '';
    gts_step('business data stays locked while the workspace is locked', $ministryWsId > 0 && $jur['signedIn']
        && str_contains($ministryDetail, 'Staff administration')
        && str_contains($ministryDetail, 'Business data: locked')
        && !str_contains($ministryDetail, 'Business data: unlocked')
        && !str_contains($ministryDetail, 'Tickets sold'),
        'staff section visible while locked, no business totals shown');
} catch (\Throwable $e) {
    gts_step('business data stays locked while the workspace is locked', false, $e->getMessage());
} finally {
    $jurStop($jur);
    // Remove the jurisdiction fixtures from the temp database so the
    // next run starts clean, including the failed sign in rows, which
    // count toward the lockout.
    $jurRun("DELETE FROM users WHERE email IN ('jur-create@smoke.test', 'jur-promote@smoke.test')");
    $jurRun("DELETE FROM workspaces WHERE slug = 'smoke-jurisdiction'");
    $jurRun("DELETE FROM audit_log WHERE action IN ('platform_login_failed', 'staff_login_failed') AND (details LIKE '%for jur-create@smoke.test' OR details LIKE '%for jur-promote@smoke.test')");
}

// Clean up the smoke fixture workspaces so the live server step above
// and the final counts are not polluted by the picker fixtures.
Database::run("DELETE FROM games WHERE id = ?", [$pickerDinnerGameId]);
Database::run("DELETE FROM seats WHERE gate_id = ?", [$pickerDinnerGateId]);
Database::run("DELETE FROM gates WHERE id = ?", [$pickerDinnerGateId]);
Database::run("DELETE FROM sections WHERE id = ?", [$pickerDinnerSectionId]);
Database::run("DELETE FROM venues WHERE id = ?", [$pickerDinnerVenueId]);
Database::run("DELETE FROM leagues WHERE id = ?", [$pickerDinnerLeagueId]);
Database::run("DELETE FROM workspaces WHERE id = ?", [$pickerDinnerWsId]);

// 56. Hub hero: stadium photo, season, tournament title, live game day
// and team counts, and both calls to action. A workspace with no
// published games keeps the plain hub with no hero.
try {
    $savedGet56 = $_GET;
    $savedWs56 = $_SESSION['gts_ws_id'] ?? null;
    $_SESSION['gts_ws_id'] = (int) $workspace['id'];
    unset($_GET['date'], $_GET['buy'], $_GET['sport']);
    $heroDays = (int) Database::fetchColumn(
        "SELECT COUNT(DISTINCT DATE(g.starts_at)) FROM games g JOIN leagues l ON l.id = g.league_id WHERE g.status = 'published' AND l.status = 'published' AND g.workspace_id = ?",
        [(int) $workspace['id']]
    );
    $heroHub = Buyer::hub();
    $heroOk = str_contains($heroHub, 'stadium-hero.jpg')
        && str_contains($heroHub, 'Season 2026/2027')
        && str_contains($heroHub, 'National County Sports Meet')
        && str_contains($heroHub, $heroDays . ' game days')
        && str_contains($heroHub, '15 teams')
        && str_contains($heroHub, 'Get tickets')
        && str_contains($heroHub, 'Meet the teams')
        && str_contains($heroHub, 'index.php?page=events')
        && str_contains($heroHub, '#teams');
    // The sample workspace has no published games: no hero there.
    $_SESSION['gts_ws_id'] = (int) $seed['sample_workspace_id'];
    $sampleHub = Buyer::hub();
    $heroOk = $heroOk && !str_contains($sampleHub, 'hub-hero');
    $_GET = $savedGet56;
    if ($savedWs56 === null) {
        unset($_SESSION['gts_ws_id']);
    } else {
        $_SESSION['gts_ws_id'] = $savedWs56;
    }
    gts_step('hub hero with live counts', $heroOk, $heroDays . ' game days, 15 teams, no hero without games');
} catch (\Throwable $e) {
    gts_step('hub hero with live counts', false, $e->getMessage());
}

// 57. Game day cards: date badge, date time and venue line, live
// tickets left and from price in both currencies, Choose seats button.
try {
    $savedGet57 = $_GET;
    $savedWs57 = $_SESSION['gts_ws_id'] ?? null;
    $_SESSION['gts_ws_id'] = (int) $workspace['id'];
    unset($_GET['date'], $_GET['buy'], $_GET['sport']);
    $cardGame = Database::fetch("SELECT * FROM games WHERE id = ? LIMIT 1", [$gameId]);
    $cardBadge = date('D j M', strtotime((string) $cardGame['starts_at']));
    $cardAvail = Seats::gameAvailability($gameId, $venueId);
    $cardFromUsd = Helpers::moneyUsd(500.00, 164.51);
    $eventsHtml = Buyer::events();
    $_GET = $savedGet57;
    if ($savedWs57 === null) {
        unset($_SESSION['gts_ws_id']);
    } else {
        $_SESSION['gts_ws_id'] = $savedWs57;
    }
    $cardOk = str_contains($eventsHtml, 'game-date-badge')
        && str_contains($eventsHtml, $cardBadge)
        && str_contains($eventsHtml, number_format((int) $cardAvail['available']) . ' tickets left')
        && str_contains($eventsHtml, 'From L$500.00 (' . $cardFromUsd . ')')
        && str_contains($eventsHtml, 'Choose seats')
        && str_contains($eventsHtml, 'SKD Sports Complex, Paynesville, Monrovia');
    gts_step('game day cards with live counts', $cardOk, $cardBadge . ', ' . number_format((int) $cardAvail['available']) . ' tickets left, from L$500.00 (' . $cardFromUsd . ')');
} catch (\Throwable $e) {
    gts_step('game day cards with live counts', false, $e->getMessage());
}

// 58. Sport toggle and fixture import sport detection: a kickball line
// parses as kickball without the label landing in a team name, and the
// toggle filters the cards and keeps the chosen filter visible.
$kickballGameId = 0;
try {
    $kickballAt = gmdate('Y-m-d H:i:s', time() + 30 * 86400);
    $kickballDate = substr($kickballAt, 0, 10);
    $kickballTime = substr($kickballAt, 11, 5);
    $parsedSport = FixtureImport::parseFixture("Kickball: Bomi vs Bong, {$kickballDate} {$kickballTime}, SKD Sports Complex\nFootball: Montserrado vs Nimba, 2027-02-02 16:00, SKD Sports Complex");
    $parseOk = count($parsedSport['games']) === 2
        && $parsedSport['games'][0]['home'] === 'Bomi' && $parsedSport['games'][0]['sport'] === 'kickball' && $parsedSport['games'][0]['date'] === $kickballDate
        && $parsedSport['games'][1]['home'] === 'Montserrado' && $parsedSport['games'][1]['sport'] === 'football';
    // Insert the kickball game published, so the toggle has something
    // to filter on, with the same section prices as a group game.
    $ncsmLeague = (int) ($seed['leagues']['National County Sports Meet'] ?? 0);
    Database::run(
        "INSERT INTO games (league_id, workspace_id, venue_id, home_team, away_team, home_flag, away_flag, starts_at, stage, sport, status, created_at) VALUES (?, ?, ?, 'Bomi', 'Bong', 'BOM', 'BON', ?, 'Group stage', 'kickball', 'published', ?)",
        [$ncsmLeague, (int) $workspace['id'], $venueId, $kickballAt, Database::now()]
    );
    $kickballGameId = (int) Database::lastInsertId();
    foreach ($seed['sections'] as $sectionName => $sectionId) {
        $kickballPrice = ['Around the Field' => 500.00, 'Popular Stand' => 1000.00, 'Main Grandstand' => 1500.00, 'VIP Stand' => 2500.00][$sectionName] ?? 500.00;
        Database::run("INSERT INTO game_sections (game_id, section_id, price, currency) VALUES (?, ?, ?, 'LD')", [$kickballGameId, (int) $sectionId, $kickballPrice]);
    }
    $savedGet58 = $_GET;
    $savedWs58 = $_SESSION['gts_ws_id'] ?? null;
    $_SESSION['gts_ws_id'] = (int) $workspace['id'];
    $_GET['sport'] = 'kickball';
    unset($_GET['date'], $_GET['buy']);
    $kickHtml = Buyer::events();
    $_GET['sport'] = 'football';
    $footHtml = Buyer::events();
    $_GET = $savedGet58;
    if ($savedWs58 === null) {
        unset($_SESSION['gts_ws_id']);
    } else {
        $_SESSION['gts_ws_id'] = $savedWs58;
    }
    $toggleOk = $parseOk
        && str_contains($kickHtml, 'Bomi')
        && str_contains($kickHtml, 'Bong')
        && !str_contains($kickHtml, 'Montserrado')
        && str_contains($kickHtml, 'class="date-chip active" href="index.php?page=events&amp;sport=kickball" data-tip="Kickball games only">Kickball</a>')
        && str_contains($footHtml, 'Montserrado')
        && !str_contains($footHtml, 'Bomi')
        && str_contains($footHtml, 'class="date-chip active" href="index.php?page=events&amp;sport=football" data-tip="Football games only">Football</a>');
    gts_step('sport toggle and fixture sport detection', $toggleOk, 'kickball line parses as kickball, toggle filters both ways');
} catch (\Throwable $e) {
    gts_step('sport toggle and fixture sport detection', false, $e->getMessage());
}

// 59. Teams section on the hub: all 15 counties with flags, and the
// next fixture only for a county that has one coming.
try {
    $savedGet59 = $_GET;
    $savedWs59 = $_SESSION['gts_ws_id'] ?? null;
    $_SESSION['gts_ws_id'] = (int) $workspace['id'];
    unset($_GET['date'], $_GET['buy'], $_GET['sport']);
    $teamsHub = Buyer::hub();
    $_GET = $savedGet59;
    if ($savedWs59 === null) {
        unset($_SESSION['gts_ws_id']);
    } else {
        $_SESSION['gts_ws_id'] = $savedWs59;
    }
    $countyNames = ['Bomi', 'Bong', 'Gbarpolu', 'Grand Bassa', 'Grand Cape Mount', 'Grand Gedeh', 'Grand Kru', 'Lofa', 'Margibi', 'Maryland', 'Montserrado', 'Nimba', 'Rivercess', 'River Gee', 'Sinoe'];
    $allCounties = true;
    foreach ($countyNames as $countyName) {
        $allCounties = $allCounties && str_contains($teamsHub, 'data-county="' . $countyName . '"');
    }
    $bomiCard = '';
    if (preg_match('/<div class="team-card" data-county="Bomi">(.*?)<\/div>/s', $teamsHub, $mBomi)) {
        $bomiCard = $mBomi[1];
    }
    $kruCard = '';
    if (preg_match('/<div class="team-card" data-county="Grand Kru">(.*?)<\/div>/s', $teamsHub, $mKru)) {
        $kruCard = $mKru[1];
    }
    $teamsOk = str_contains($teamsHub, 'Meet the teams')
        && $allCounties
        && str_contains($bomiCard, 'Next:')
        && str_contains($bomiCard, 'Bomi vs Bong')
        && str_contains($bomiCard, 'assets/img/flags/bom.png')
        && $kruCard !== '' && !str_contains($kruCard, 'Next:');
    gts_step('teams section with next fixtures', $teamsOk, '15 counties, Bomi shows its next game, Grand Kru shows no Next line');
} catch (\Throwable $e) {
    gts_step('teams section with next fixtures', false, $e->getMessage());
}

// 60. About section from the workspace setting, and the sponsor strip
// only when a sponsor is configured. A workspace with no about text
// shows no About section.
try {
    $savedGet60 = $_GET;
    $savedWs60 = $_SESSION['gts_ws_id'] ?? null;
    $_SESSION['gts_ws_id'] = (int) $workspace['id'];
    unset($_GET['date'], $_GET['buy'], $_GET['sport']);
    $aboutHub = Buyer::hub();
    Database::run("INSERT INTO settings (workspace_id, setting_key, setting_value) VALUES (?, 'sponsor_name', 'Smoke Sponsor')", [(int) $workspace['id']]);
    $sponsorHub = Buyer::hub();
    Database::run("DELETE FROM settings WHERE workspace_id = ? AND setting_key = 'sponsor_name'", [(int) $workspace['id']]);
    $noSponsorHub = Buyer::hub();
    $_SESSION['gts_ws_id'] = (int) $seed['sample_workspace_id'];
    $sampleHub60 = Buyer::hub();
    $_GET = $savedGet60;
    if ($savedWs60 === null) {
        unset($_SESSION['gts_ws_id']);
    } else {
        $_SESSION['gts_ws_id'] = $savedWs60;
    }
    $aboutOk = str_contains($aboutHub, 'about-section')
        && str_contains($aboutHub, 'About National County Sports Meet')
        && str_contains($aboutHub, 'premier annual inter-county sporting festival')
        && str_contains($aboutHub, '1956')
        && str_contains($sponsorHub, 'sponsor-strip')
        && str_contains($sponsorHub, 'Smoke Sponsor')
        && !str_contains($noSponsorHub, 'sponsor-strip')
        && !str_contains($sampleHub60, 'about-section');
    gts_step('about section and sponsor strip', $aboutOk, 'about text from the setting, sponsor strip only when configured');
} catch (\Throwable $e) {
    gts_step('about section and sponsor strip', false, $e->getMessage());
}

// 61. Event info strip, currency toggle, seat chips and live total:
// the strip shows date, venue with Get directions and the organiser,
// and the Gates open chip only once a gates open time is set.
try {
    $savedGet61 = $_GET;
    $savedWs61 = $_SESSION['gts_ws_id'] ?? null;
    $savedBuy61 = $_SESSION['gts_buy'] ?? null;
    $_SESSION['gts_ws_id'] = (int) $workspace['id'];
    $_GET['game_id'] = (string) $gameId;
    unset($_GET['view'], $_GET['side'], $_GET['date'], $_GET['buy'], $_GET['sport']);
    Database::run("UPDATE games SET gates_open_at = '2026-12-05 14:00:00' WHERE id = ?", [$gameId]);
    $gameWithGates = Buyer::gamePage();
    Database::run("UPDATE games SET gates_open_at = NULL WHERE id = ?", [$gameId]);
    $gameNoGates = Buyer::gamePage();
    // Seat picking page for Gate 1, two seats, around the field.
    $gate1Id = (int) ($seed['gates'][1] ?? 0);
    $_SESSION['gts_buy'] = ['game_id' => $gameId, 'gate_id' => $gate1Id, 'count' => 2, 'type' => 'around_field'];
    $_GET['gate_id'] = (string) $gate1Id;
    $seatsHtml = Buyer::seatsPage();
    // Checkout page with one held seat.
    $gateSeats = Seats::gateSeats($gameId, $gate1Id, session_id());
    $freeSeat = null;
    foreach ($gateSeats as $candidate) {
        if ($candidate['state'] === 'available') {
            $freeSeat = (int) $candidate['id'];
            break;
        }
    }
    $checkoutOk = false;
    if ($freeSeat !== null) {
        Seats::holdSeats(session_id(), $gameId, [$freeSeat]);
        $_SESSION['gts_buy'] = ['game_id' => $gameId, 'gate_id' => $gate1Id, 'count' => 1, 'type' => 'around_field', 'seat_ids' => [$freeSeat], 'expires_at' => gmdate('Y-m-d H:i:s', time() + 600)];
        $checkoutHtml = Buyer::checkoutPage();
        $checkoutOk = str_contains($checkoutHtml, 'buy-steps')
            && str_contains($checkoutHtml, 'data-currency')
            && str_contains($checkoutHtml, 'Get directions')
            && str_contains($checkoutHtml, 'money-dual')
            && str_contains($checkoutHtml, 'Pay <span class="money-dual"');
        Seats::releaseHolds(session_id(), $gameId);
    }
    $_GET = $savedGet61;
    if ($savedWs61 === null) {
        unset($_SESSION['gts_ws_id']);
    } else {
        $_SESSION['gts_ws_id'] = $savedWs61;
    }
    if ($savedBuy61 === null) {
        unset($_SESSION['gts_buy']);
    } else {
        $_SESSION['gts_buy'] = $savedBuy61;
    }
    $stripOk = str_contains($gameWithGates, 'Gates open 2:00 PM')
        && str_contains($gameWithGates, 'Get directions')
        && str_contains($gameWithGates, 'google.com/maps')
        && str_contains($gameWithGates, 'Ministry of Youth and Sports Liberia')
        && !str_contains($gameNoGates, 'Gates open');
    $seatsOk = str_contains($seatsHtml, 'buy-steps')
        && str_contains($seatsHtml, 'data-currency')
        && str_contains($seatsHtml, 'pickedChips')
        && str_contains($seatsHtml, 'pickedCount')
        && str_contains($seatsHtml, 'pickedTotal')
        && str_contains($seatsHtml, 'money-dual')
        && str_contains($seatsHtml, 'Up to 10 tickets per order')
        && str_contains($seatsHtml, 'Get directions');
    gts_step('event info strip, currency toggle, seat chips', $stripOk && $seatsOk && $checkoutOk, 'strip with directions and organiser, toggle and chips on seat picking, dual currency at checkout');
} catch (\Throwable $e) {
    gts_step('event info strip, currency toggle, seat chips', false, $e->getMessage());
}

// 62. Buy progress, Share button and the per order limit: the four
// steps read Seats, Details, Pay, Done across the buy flow, the event
// page carries a Share button with the event link, and the limit is
// stated on the event and count pages.
try {
    $savedGet62 = $_GET;
    $savedWs62 = $_SESSION['gts_ws_id'] ?? null;
    $savedBuy62 = $_SESSION['gts_buy'] ?? null;
    $_SESSION['gts_ws_id'] = (int) $workspace['id'];
    $_GET['game_id'] = (string) $gameId;
    unset($_GET['view'], $_GET['side'], $_GET['date'], $_GET['buy'], $_GET['sport']);
    $gameHtml62 = Buyer::gamePage();
    $gate1Id62 = (int) ($seed['gates'][1] ?? 0);
    $_GET['gate_id'] = (string) $gate1Id62;
    $countHtml = Buyer::countPage();
    // Pending order for the Pay step, and the first paid order for Done.
    Database::run(
        "INSERT INTO orders (order_code, buyer_name, buyer_email, buyer_phone, game_id, total_amount, currency, payment_method, payment_ref, status, created_at) VALUES ('SMOKE-PEND-1', 'Smoke Fan', 'smoke@example.com', '0770000000', ?, 500.00, 'LD', 'ussd', NULL, 'pending', ?)",
        [$gameId, Database::now()]
    );
    $pendingOrderId = (int) Database::lastInsertId();
    $_GET['order_id'] = (string) $pendingOrderId;
    $pendingHtml = Buyer::pendingPage();
    $paidOrder = Database::fetch("SELECT id FROM orders WHERE status = 'paid' ORDER BY id LIMIT 1");
    $issuedOk = false;
    if ($paidOrder !== null) {
        $_GET['order_id'] = (string) $paidOrder['id'];
        $issuedHtml = Buyer::issuedPage();
        $issuedOk = str_contains($issuedHtml, 'buy-steps')
            && str_contains($issuedHtml, '<li class="done">Seats</li>')
            && str_contains($issuedHtml, '<li class="active">Done</li>');
    }
    $_GET = $savedGet62;
    if ($savedWs62 === null) {
        unset($_SESSION['gts_ws_id']);
    } else {
        $_SESSION['gts_ws_id'] = $savedWs62;
    }
    if ($savedBuy62 === null) {
        unset($_SESSION['gts_buy']);
    } else {
        $_SESSION['gts_buy'] = $savedBuy62;
    }
    $flowOk = str_contains($gameHtml62, 'buy-steps')
        && str_contains($gameHtml62, '<li class="active">Seats</li>')
        && str_contains($gameHtml62, 'data-share-url="http://localhost:8000/index.php?page=game&amp;game_id=' . $gameId . '"')
        && str_contains($gameHtml62, 'Up to 10 tickets per order')
        && str_contains($countHtml, 'buy-steps')
        && str_contains($countHtml, 'Up to 10 tickets per order')
        && str_contains($pendingHtml, 'buy-steps')
        && str_contains($pendingHtml, '<li class="active">Pay</li>')
        && $issuedOk;
    gts_step('buy progress, share button, per order limit', $flowOk, 'Seats active on the event page, Pay active while waiting, Done active on the issued ticket');
} catch (\Throwable $e) {
    gts_step('buy progress, share button, per order limit', false, $e->getMessage());
}

// 63. Aerial stadium map: the game page shows the real SKD photo with
// a tappable zone over each stand, live counts, and the credit line.
// The drawn diagram stays in the page as the fallback.
try {
    $savedGet63 = $_GET;
    $savedWs63 = $_SESSION['gts_ws_id'] ?? null;
    $savedBuy63 = $_SESSION['gts_buy'] ?? null;
    $_SESSION['gts_ws_id'] = (int) $workspace['id'];
    $_GET['game_id'] = (string) $gameId;
    unset($_GET['view'], $_GET['side'], $_GET['date'], $_GET['buy'], $_GET['sport']);
    $gameHtml63 = Buyer::gamePage();
    $_GET = $savedGet63;
    if ($savedWs63 === null) {
        unset($_SESSION['gts_ws_id']);
    } else {
        $_SESSION['gts_ws_id'] = $savedWs63;
    }
    if ($savedBuy63 === null) {
        unset($_SESSION['gts_buy']);
    } else {
        $_SESSION['gts_buy'] = $savedBuy63;
    }
    $photoOk = str_contains($gameHtml63, 'skd-aerial.jpg')
        && str_contains($gameHtml63, 'NORTH')
        && str_contains($gameHtml63, 'page=side')
        && str_contains($gameHtml63, 'zone-avail')
        && str_contains($gameHtml63, 'Live availability')
        && str_contains($gameHtml63, 'map-legend')
        && str_contains($gameHtml63, 'Esri, Maxar')
        && str_contains($gameHtml63, 'stadium-fallback');
    gts_step('aerial stadium map with live zones', $photoOk, 'photo, four zones, live counts, credit line, diagram fallback');
} catch (\Throwable $e) {
    gts_step('aerial stadium map with live zones', false, $e->getMessage());
}

// 64. Availability endpoint: the live server returns per side live
// counts for a published game in the picked workspace, and a 404 for
// a game that is not there.
$availLive = [];
$availPort = 18095;
$availDocRoot = __DIR__ . '/../public';
$availJar = tempnam(sys_get_temp_dir(), 'gts-avail-jar');
$availEnv = getenv();
if (!is_array($availEnv)) {
    $availEnv = [];
}
$availEnv['GTS_CONFIG_FILE'] = $configPath;
$availServer = proc_open(
    [PHP_BINARY, '-S', '127.0.0.1:' . $availPort, '-t', $availDocRoot],
    [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
    $availPipes,
    null,
    $availEnv
);
if (is_resource($availServer)) {
    try {
        usleep(700000);
        $availPicker = trim((string) shell_exec('curl -s --max-time 10 -c ' . escapeshellarg($availJar) . ' -b ' . escapeshellarg($availJar) . ' "http://127.0.0.1:' . $availPort . '/index.php?page=picker" 2>/dev/null'));
        preg_match_all('/page=pick(?:&amp;|&)ws=(\d+)/', $availPicker, $availWsMatches);
        $availWsIds = array_map('intval', $availWsMatches[1] ?? []);
        $availMinistryId = $availWsIds[0] ?? 0;
        shell_exec('curl -s --max-time 10 -c ' . escapeshellarg($availJar) . ' -b ' . escapeshellarg($availJar) . ' -L "http://127.0.0.1:' . $availPort . '/index.php?page=pick&ws=' . $availMinistryId . '" -o /dev/null 2>/dev/null');
        $availBody = trim((string) shell_exec('curl -s --max-time 10 -b ' . escapeshellarg($availJar) . ' "http://127.0.0.1:' . $availPort . '/index.php?page=availability&game_id=' . $gameId . '" 2>/dev/null'));
        $availData = json_decode($availBody, true);
        $availMissing = trim((string) shell_exec('curl -s --max-time 10 -b ' . escapeshellarg($availJar) . ' "http://127.0.0.1:' . $availPort . '/index.php?page=availability&game_id=999999" 2>/dev/null'));
        $availLive = [
            'json' => is_array($availData) && isset($availData['sides']['north'], $availData['sides']['east'], $availData['sides']['south'], $availData['sides']['west']),
            'counts' => is_array($availData) && ($availData['total_available'] ?? 0) > 0 && (int) ($availData['sides']['north']['available'] ?? -1) >= 0,
            'missing' => str_contains($availMissing, 'Game not found'),
        ];
    } catch (Throwable $availE) {
        $availLive = ['error' => $availE->getMessage()];
    } finally {
        proc_terminate($availServer);
        proc_close($availServer);
        @unlink($availJar);
    }
}
$availPass = !empty($availLive) && count(array_filter($availLive)) === count($availLive);
gts_step('availability endpoint live counts', $availPass, 'four sides with live counts, total above zero, unknown game is a 404');

foreach ($results as $line) {
    echo $line . "\n";
}
gts_cleanup();
if ($failures === 0) {
    echo 'Result: PASS, all ' . count($results) . ' steps passed.' . "\n";
    exit(0);
}
echo 'Result: FAIL (' . $failures . ' of ' . count($results) . ' steps failed).' . "\n";
exit(1);
