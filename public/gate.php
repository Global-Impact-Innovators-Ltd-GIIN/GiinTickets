<?php
// GIIN Ticketing System - gate validation entry point.
// Gate verifiers sign in, or a gate code from config (gate_code, when
// set), then a validation screen. The Platform Owner is refused here:
// the gate page is a workspace tool, and the Platform Owner has
// jurisdiction over the system only and never sees workspace buyer data. Entry methods: scan the QR code with the phone
// camera (the scanner in the page opens the camera and reads the code),
// type the ticket code, or enter the ticket code plus the rotating code
// shown on the ticket screen. Season passes scan too: pick today's game
// first, then the pass admits once per game and a second scan at the same
// game is refused. The steward sees name and seat only, never buyer
// email or phone. One scan admits, a second scan is refused with the
// first scan time and gate. Several verifiers can scan at the same time
// at different gates: each scan is checked against the same database, so
// two stewards cannot admit the same ticket twice, and the reconciliation
// panel below shows the same live sold and scanned in counts to all of
// them, updating as scans land. Offline manifest: signed CSV and JSON
// downloads and a printable HTML page for the selected game and gate,
// plus a manifest signature check and an offline scan sync form, all
// from Tickets::signedManifest(), Tickets::verifyManifest() and
// Tickets::syncOfflineScans(). The manifest is signed with Ed25519.
// Theme: light hub default, dark splash
// only; the theme is frozen, this page changes nothing about it.
// No em dashes or en dashes in this file.

declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

use GTS\Lib\Analytics;
use GTS\Lib\Audit;
use GTS\Lib\Auth;
use GTS\Lib\Database;
use GTS\Lib\Helpers;
use GTS\Lib\Layout;
use GTS\Lib\Tickets;

$workspace = Database::fetch(
    "SELECT * FROM workspaces WHERE slug = 'ministry-youth-sports' LIMIT 1"
);

// --- Sign out -------------------------------------------------------------
// Sign out returns the verifier to the staff sign in page, their own
// door, where they pick Gate Verifier and sign in again.
if (Helpers::get('action') === 'logout') {
    Auth::logout();
    unset($_SESSION['gate_ok'], $_SESSION['gate_id'], $_SESSION['gts_gate_game_id']);
    Helpers::redirect('staff-signin.php');
}

// --- Sign in --------------------------------------------------------------
// Any workspace staff account signs in here: gate verifier, organizer,
// or workspace admin. The Platform Owner is refused: the gate page is
// a workspace tool, and the Platform Owner has jurisdiction over the
// system only, never workspace buyer data.
if (Helpers::isPost() && Helpers::post('form') === 'signin') {
    Helpers::requireCsrf();
    $user = Auth::attempt(Helpers::post('email'), Helpers::post('password'));
    if ($user === null) {
        Helpers::flash('error', 'Sign in failed. Check the email and password and try again.');
        Helpers::redirect('gate.php');
    }
    if ($user['role'] === 'platform_owner') {
        Auth::logout();
        unset($_SESSION['gate_ok'], $_SESSION['gate_id'], $_SESSION['gts_gate_game_id']);
        Audit::log((int) $user['id'], $user['workspace_id'] === null ? null : (int) $user['workspace_id'], 'gate_login_refused', 'users', (int) $user['id'], 'Gate sign in refused for a platform_owner account.');
        Helpers::flash('error', 'The gate page is for workspace staff only. The Platform Owner signs in at the console.');
        Helpers::redirect('console.php');
    }
    Helpers::flash('ok', 'Signed in as ' . $user['name'] . '.');
    Helpers::redirect('gate.php');
}

// --- Gate code (shared steward code, only when config sets one) -----------
if (Helpers::isPost() && Helpers::post('form') === 'gatecode') {
    Helpers::requireCsrf();
    $configured = (string) (gts_config('gate_code') ?? '');
    $given = Helpers::post('gate_code');
    if ($configured !== '' && hash_equals($configured, $given)) {
        $_SESSION['gate_ok'] = true;
        Helpers::flash('ok', 'Gate code accepted. Pick your gate below.');
    } else {
        Helpers::flash('error', 'That gate code is not correct, or no gate code is set for this system.');
    }
    Helpers::redirect('gate.php');
}

$staff = Auth::user();
$gateOk = !empty($_SESSION['gate_ok']);
$staffUserId = $staff !== null ? (int) $staff['id'] : null;

// --- Platform Owner refusal -----------------------------------------------
// A Platform Owner signed in elsewhere (at the console) who opens the
// gate page is refused the same way: the workspace scanner is not a
// platform tool. This sits before every action handler, so manifest
// downloads, counts, validation, rotating codes, manifest checks and
// offline sync are all behind it.
if ($staff !== null && $staff['role'] === 'platform_owner') {
    $refusedId = (int) $staff['id'];
    $refusedWorkspace = $staff['workspace_id'] === null ? null : (int) $staff['workspace_id'];
    Auth::logout();
    unset($_SESSION['gate_ok'], $_SESSION['gate_id'], $_SESSION['gts_gate_game_id']);
    Audit::log($refusedId, $refusedWorkspace, 'gate_access_refused', 'users', $refusedId, 'Gate page refused for a platform_owner account.');
    Helpers::flash('error', 'The gate page is for workspace staff only. The Platform Owner signs in at the console.');
    Helpers::redirect('console.php');
}

// --- Gate selection -------------------------------------------------------
if (Helpers::isPost() && Helpers::post('form') === 'pickgate') {
    Helpers::requireCsrf();
    $gateId = Helpers::postInt('gate_id');
    $gate = Database::fetch("SELECT * FROM gates WHERE id = ? LIMIT 1", [$gateId]);
    if ($gate === null) {
        Helpers::flash('error', 'Pick a gate from the list.');
    } else {
        $_SESSION['gate_id'] = $gateId;
        Helpers::flash('ok', 'Gate ' . (int) $gate['gate_number'] . ' selected.');
    }
    Helpers::redirect('gate.php');
}

$gateId = (int) ($_SESSION['gate_id'] ?? 0);
$gate = $gateId > 0
    ? Database::fetch("SELECT * FROM gates WHERE id = ? LIMIT 1", [$gateId])
    : null;

// --- Today's game ---------------------------------------------------------
// A single game ticket carries its own game, but a season pass admits once
// per game, so the gate must know which game is being played before a pass
// can be scanned. The steward picks today's game once, at the start of
// the match day.
if (Helpers::isPost() && Helpers::post('form') === 'pickgame') {
    Helpers::requireCsrf();
    $pickGameId = Helpers::postInt('game_id');
    $pickGame = Database::fetch("SELECT * FROM games WHERE id = ? LIMIT 1", [$pickGameId]);
    if ($pickGame === null) {
        Helpers::flash('error', 'Pick a game from the list.');
    } else {
        $_SESSION['gts_gate_game_id'] = $pickGameId;
        Helpers::flash('ok', 'Today\'s game set: ' . $pickGame['home_team'] . ' vs ' . $pickGame['away_team'] . '.');
    }
    Helpers::redirect('gate.php');
}

$gateGameId = (int) ($_SESSION['gts_gate_game_id'] ?? 0);
$gateGame = $gateGameId > 0
    ? Database::fetch("SELECT * FROM games WHERE id = ? LIMIT 1", [$gateGameId])
    : null;

// --- Manifest data (signed, from Tickets::signedManifest) ----------------
// The manifest always comes from Tickets::signedManifest(), which returns
// the rows plus an Ed25519 signature, so a steward can check the manifest
// was produced by this system and not edited. Gate id 0 means all gates.
function gts_manifest(int $gameId, int $gateId): array
{
    return Tickets::signedManifest($gameId, $gateId > 0 ? $gateId : null);
}

function gts_manifest_games(): array
{
    return Database::fetchAll(
        "SELECT g.id, g.home_team, g.away_team, g.starts_at, l.name AS league_name"
        . " FROM games g JOIN leagues l ON l.id = g.league_id"
        . " WHERE g.status = 'published' ORDER BY g.starts_at"
    );
}

// CSV and signed JSON downloads. Must run before any page output.
if ($staff !== null || $gateOk) {
    if (Helpers::get('manifest') === 'csv') {
        $gameId = Helpers::getInt('game_id');
        $mGateId = Helpers::getInt('gate_id', $gateId);
        $manifest = gts_manifest($gameId, $mGateId);
        if (!Tickets::verifyManifest($manifest)) {
            http_response_code(500);
            exit('The manifest signature check failed. Do not use this manifest.');
        }
        Analytics::exportCsv(
            'manifest_game_' . $gameId . '_gate_' . $mGateId . '.csv',
            ['Ticket code', 'Holder name', 'Gate', 'Section', 'Row', 'Seat', 'Ticket type', 'Status', 'Scanned at'],
            $manifest['rows']
        );
    }
    if (Helpers::get('manifest') === 'json') {
        $gameId = Helpers::getInt('game_id');
        $mGateId = Helpers::getInt('gate_id', $gateId);
        $manifest = gts_manifest($gameId, $mGateId);
        header('Content-Type: application/json; charset=UTF-8');
        header('Content-Disposition: attachment; filename="manifest_game_' . $gameId . '_gate_' . $mGateId . '.json"');
        echo json_encode($manifest);
        exit;
    }
}

// Live reconciliation counts as JSON, polled by the gate page while
// verifiers scan. Same numbers as the panel below, so every verifier
// sees the same live sold and scanned in counts.
if (($staff !== null || $gateOk) && Helpers::get('counts') === '1') {
    $countGameId = Helpers::getInt('game_id');
    if ($countGameId <= 0) {
        http_response_code(400);
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode(['error' => 'Pick a game first.']);
        exit;
    }
    header('Content-Type: application/json; charset=UTF-8');
    $counts = Tickets::gateReconciliation($countGameId);
    if ($staffUserId !== null) {
        $counts['my_scans'] = Tickets::myScans($countGameId, $staffUserId);
    }
    echo json_encode($counts);
    exit;
}

// --- Ticket validation ----------------------------------------------------
$result = null;
$resultTicket = null;
$resultPass = null;
if (($staff !== null || $gateOk) && Helpers::isPost() && Helpers::post('form') === 'validate') {
    Helpers::requireCsrf();
    if ($gate === null) {
        Helpers::flash('error', 'Pick your gate first, then scan tickets.');
        Helpers::redirect('gate.php');
    }
    $payload = Helpers::post('payload');
    if ($payload === '') {
        Helpers::flash('error', 'Enter a ticket code or paste a QR payload.');
        Helpers::redirect('gate.php');
    }
    $result = Tickets::validateAtGate($payload, (int) $gate['id'], $staffUserId, $gateGameId > 0 ? $gateGameId : null);
    if (!empty($result['ticket'])) {
        $resultTicket = Database::fetch(
            "SELECT t.*, g.gate_number, s.name AS section_name FROM tickets t"
            . " JOIN gates g ON g.id = t.gate_id JOIN sections s ON s.id = t.section_id"
            . " WHERE t.id = ? LIMIT 1",
            [(int) $result['ticket']['id']]
        );
    }
    if (!empty($result['pass'])) {
        $resultPass = $result['pass'];
    }
}

// --- Ticket validation by rotating code ---------------------------------
// The buyer reads the 6 character code off their ticket screen (it
// changes every minute, so a screenshot goes stale). The code is checked
// with Tickets::verifyRotatingCode(), then the ticket goes through the
// same single use path as a QR scan: Tickets::validateAtGate(). First
// scan wins; a later attempt shows already used with first scan time
// and gate.
if (($staff !== null || $gateOk) && Helpers::isPost() && Helpers::post('form') === 'rotating') {
    Helpers::requireCsrf();
    if ($gate === null) {
        Helpers::flash('error', 'Pick your gate first, then scan tickets.');
        Helpers::redirect('gate.php');
    }
    $ticketCode = Helpers::post('ticket_code');
    $rotating = Helpers::post('rotating_code');
    if ($ticketCode === '' || $rotating === '') {
        Helpers::flash('error', 'Enter the ticket code and the code shown on the ticket.');
        Helpers::redirect('gate.php');
    }
    // The 6 character code is either the rotating code from the live ticket
    // screen (changes every minute) or the seal code from the gold seal on
    // the ticket or its PDF (fixed per ticket, taken from its signed
    // token). Either one proves the ticket, and both go through the same
    // single use path. A seal copied onto another ticket does not match
    // that ticket and fails here.
    $ticket = Tickets::verifyRotatingCode($ticketCode, $rotating)
        ?? Tickets::verifySealCode($ticketCode, $rotating);
    if ($ticket === null) {
        $result = ['outcome' => 'invalid', 'message' => 'The code does not match this ticket. Check the rotating code on the ticket screen, or the seal code inside the gold seal, and try again. The rotating code changes every minute.'];
    } else {
        $result = Tickets::validateAtGate($ticket['ticket_code'], (int) $gate['id'], $staffUserId);
    }
    if (!empty($result['ticket'])) {
        $resultTicket = Database::fetch(
            "SELECT t.*, g.gate_number, s.name AS section_name FROM tickets t"
            . " JOIN gates g ON g.id = t.gate_id JOIN sections s ON s.id = t.section_id"
            . " WHERE t.id = ? LIMIT 1",
            [(int) $result['ticket']['id']]
        );
    }
}

// --- Manifest signature check -------------------------------------------
// A steward pastes a downloaded signed manifest (JSON) or uploads the
// file, and the page checks it with Tickets::verifyManifest(). A manifest
// that verifies was produced by this system; a tampered row fails.
$manifestCheck = null;
if (($staff !== null || $gateOk) && Helpers::isPost() && Helpers::post('form') === 'checkmanifest') {
    Helpers::requireCsrf();
    $json = Helpers::post('manifest_json');
    if ($json === '' && !empty($_FILES['manifest_file']['tmp_name'])) {
        $json = (string) file_get_contents($_FILES['manifest_file']['tmp_name']);
    }
    $decoded = json_decode($json, true);
    if (!is_array($decoded)) {
        $manifestCheck = ['ok' => false, 'message' => 'That is not a readable manifest file. Download the signed manifest (JSON) and try again.'];
    } else {
        $ok = Tickets::verifyManifest($decoded);
        $manifestCheck = $ok
            ? ['ok' => true, 'message' => 'Manifest verified. It was produced by this system and has not been edited. Game ' . (int) ($decoded['game_id'] ?? 0) . ', ' . count($decoded['rows'] ?? []) . ' tickets listed.']
            : ['ok' => false, 'message' => 'Manifest check FAILED. This manifest was edited or was not produced by this system. Do not use it.'];
    }
}

// --- Offline scan sync ------------------------------------------------
// Scans recorded while the network was down are synced back when the gate
// is online again. Paste one scan per line (code, then the original scan
// time after a comma), paste or upload a JSON list of {code, scanned_at},
// and the system marks each ticket used with its original scan time.
// First scan wins: a ticket already used is reported, not admitted again.
$syncResult = null;
if (($staff !== null || $gateOk) && Helpers::isPost() && Helpers::post('form') === 'syncoffline') {
    Helpers::requireCsrf();
    if ($gate === null) {
        $syncResult = ['results' => [], 'admitted' => 0, 'already_used' => 0, 'invalid' => 1];
        $syncResult['error'] = 'Pick your gate first, then sync the scans.';
    } else {
        $text = Helpers::post('scans_text');
        if ($text === '' && !empty($_FILES['scans_file']['tmp_name'])) {
            $text = (string) file_get_contents($_FILES['scans_file']['tmp_name']);
        }
        $scans = [];
        $text = trim($text);
        if ($text !== '') {
            $decoded = json_decode($text, true);
            if (is_array($decoded) && isset($decoded[0])) {
                foreach ($decoded as $entry) {
                    if (is_array($entry)) {
                        $scans[] = ['code' => (string) ($entry['code'] ?? $entry['ticket_code'] ?? ''), 'scanned_at' => (string) ($entry['scanned_at'] ?? '')];
                    }
                }
            } else {
                foreach (explode("\n", $text) as $line) {
                    $line = trim($line);
                    if ($line === '') {
                        continue;
                    }
                    $parts = explode(',', $line, 2);
                    $scans[] = ['code' => trim($parts[0]), 'scanned_at' => isset($parts[1]) ? trim($parts[1]) : ''];
                }
            }
        }
        if ($scans === []) {
            $syncResult = ['results' => [], 'admitted' => 0, 'already_used' => 0, 'invalid' => 1, 'error' => 'No scans to sync. Paste the scans or upload the file first.'];
        } else {
            $syncResult = Tickets::syncOfflineScans($scans, (int) $gate['id'], $staff !== null ? (int) $staff['id'] : null, $gateGame !== null ? (int) $gateGame['id'] : null);
        }
    }
}

// --- Page -----------------------------------------------------------------
$body = Layout::flashes();

if ($staff === null && !$gateOk) {
    $body .= '<h1>Gate validation</h1>'
        . '<p>Sign in with a staff account, or enter the gate code for this match day.</p>'
        . '<h2>Staff sign in</h2>'
        . '<form method="post" action="gate.php">'
        . Helpers::csrfField()
        . '<input type="hidden" name="form" value="signin">'
        . '<label>Email<br><input type="email" name="email" required autocomplete="username"></label><br>'
        . '<label>Password<br><input type="password" name="password" required autocomplete="current-password"></label><br>'
        . '<button type="submit" data-tip="Sign in to validate tickets">Sign in</button>'
        . '</form>'
        . '<h2>Gate code</h2>'
        . '<form method="post" action="gate.php">'
        . Helpers::csrfField()
        . '<input type="hidden" name="form" value="gatecode">'
        . '<label>Gate code<br><input type="text" name="gate_code" required autocomplete="off"></label><br>'
        . '<button type="submit" data-tip="Use the shared gate code instead of a staff account">Use gate code</button>'
        . '</form>'
        . '<p><a href="staff-signin.php">Staff sign in page</a>: pick who you are first, then sign in with the credentials the admin gave you.</p>'
        . '<p><a href="index.php">Back to the buyer hub</a></p>';
    echo Layout::page('Gate validation', $workspace, $body, 'index.php', 'Hub');
    exit;
}

$who = $staff !== null ? $staff['name'] . ' (' . (Auth::ROLES[$staff['role']] ?? $staff['role']) . ')' : 'Gate code sign in';
$body .= '<h1>Gate validation</h1>'
    . '<p>Signed in as ' . Helpers::esc($who) . '. <a href="gate.php?action=logout">Sign out</a></p>';

// Gate picker.
$gates = Database::fetchAll("SELECT * FROM gates ORDER BY gate_number");
$options = '';
foreach ($gates as $g) {
    $sel = ($gate !== null && (int) $g['id'] === (int) $gate['id']) ? ' selected' : '';
    $options .= '<option value="' . (int) $g['id'] . '"' . $sel . '>Gate ' . (int) $g['gate_number'] . ' - ' . Helpers::esc($g['label']) . '</option>';
}
$body .= '<h2>Your gate</h2>'
    . '<form method="post" action="gate.php">'
    . Helpers::csrfField()
    . '<input type="hidden" name="form" value="pickgate">'
    . '<label>Gate<br><select name="gate_id" required>' . $options . '</select></label> '
    . '<button type="submit" data-tip="Set the gate you are working at">Set gate</button>'
    . '</form>';

if ($gate !== null) {
    $body .= '<p>Working at <strong>Gate ' . (int) $gate['gate_number'] . '</strong>.</p>';

    // Entries so far at this gate, for the selected game if one is chosen.
    $entries = (int) Database::fetchColumn(
        "SELECT COUNT(*) FROM tickets WHERE gate_id = ? AND status = 'used'",
        [(int) $gate['id']]
    );
    $body .= '<p>Entries recorded at this gate: <strong>' . $entries . '</strong>.</p>';
}

// Today's game: season passes admit once per game, so the gate must know
// which game is being played before a pass can be scanned.
$todayGames = Database::fetchAll(
    "SELECT g.*, l.name AS league_name FROM games g JOIN leagues l ON l.id = g.league_id"
    . " WHERE g.status = 'published' ORDER BY g.starts_at"
);
$todayGames = array_values(array_filter($todayGames, fn($tg) => strtotime((string) $tg['starts_at']) >= strtotime('today')));
$gameOptionsToday = '';
foreach ($todayGames as $tg) {
    $sel = ($gateGame !== null && (int) $tg['id'] === (int) $gateGame['id']) ? ' selected' : '';
    $gameOptionsToday .= '<option value="' . (int) $tg['id'] . '"' . $sel . '>' . Helpers::esc($tg['home_team'] . ' vs ' . $tg['away_team'] . ', ' . date('j M Y g:i A', strtotime($tg['starts_at'])) . ' (' . $tg['league_name'] . ')') . '</option>';
}
$body .= '<h2>Today\'s game</h2>'
    . '<p>Season passes admit once per game, so pick the game being played before scanning a pass. Single game tickets do not need this.</p>'
    . '<form method="post" action="gate.php">'
    . Helpers::csrfField()
    . '<input type="hidden" name="form" value="pickgame">'
    . '<label>Game<br><select name="game_id" required>' . ($gameOptionsToday !== '' ? $gameOptionsToday : '<option value="0">No upcoming published game</option>') . '</select></label> '
    . '<button type="submit" data-tip="Set the game being played now">Set game</button>'
    . '</form>';
if ($gateGame !== null) {
    $body .= '<p>Today\'s game: <strong>' . Helpers::esc($gateGame['home_team'] . ' vs ' . $gateGame['away_team']) . '</strong>, ' . Helpers::esc(date('l, j F Y g:i A', strtotime($gateGame['starts_at']))) . '.</p>';
}

// Reconciliation: tickets sold and scanned in, live. Every verifier at
// every gate reads these same numbers, and they update as scans land,
// so the counts settle the question of how many tickets were sold.
// Season passes are counted separately, below the tickets.
$reconGame = $gateGame ?? (count($todayGames) > 0 ? $todayGames[0] : null);
$body .= '<h2>Tickets sold and scanned in</h2>';
if ($reconGame === null) {
    $body .= '<p class="muted">No upcoming game yet. Pick today\'s game above and the counts show here.</p>';
} else {
    $recon = Tickets::gateReconciliation((int) $reconGame['id']);
    $body .= '<p class="muted">Live counts for <strong>' . Helpers::esc($reconGame['home_team'] . ' vs ' . $reconGame['away_team']) . '</strong>, ' . Helpers::esc(date('l, j F Y g:i A', strtotime($reconGame['starts_at']))) . '. Every verifier at every gate reads these same numbers, and they update as scans land. Season passes are counted separately.</p>'
        . '<div class="stat-grid" id="reconPanel" data-game-id="' . (int) $reconGame['id'] . '">'
        . '<div class="stat"><b id="reconSold">' . number_format($recon['sold']) . '</b><span>Tickets sold</span></div>'
        . '<div class="stat"><b id="reconAdmitted">' . number_format($recon['admitted']) . '</b><span>Scanned in</span></div>'
        . '<div class="stat"><b id="reconRemaining">' . number_format($recon['remaining']) . '</b><span>Still to come</span></div>'
        . '<div class="stat"><b id="reconPasses">' . number_format($recon['passes_sold']) . '</b><span>Season passes sold</span></div>'
        . '<div class="stat"><b id="reconPassAdmitted">' . number_format($recon['passes_admitted']) . '</b><span>Pass admissions this game</span></div>'
        . ($staff !== null ? '<div class="stat"><b id="myScans">' . number_format(Tickets::myScans((int) $reconGame['id'], (int) $staff['id'])) . '</b><span>Your scans, this game</span></div>' : '')
        . '</div>'
        . ($staff === null ? '<p class="muted">Scans made with the gate code count under the gate, not under a name. Sign in with a staff account to count your own scans.</p>' : '')
        . '<div class="table-wrap"><table class="data" id="reconGates"><thead><tr><th>Gate</th><th>Sold</th><th>Scanned in</th><th>Still to come</th></tr></thead><tbody>';
    foreach ($recon['per_gate'] as $rg) {
        $body .= '<tr data-gate="' . (int) $rg['gate_number'] . '"><td>Gate ' . (int) $rg['gate_number'] . '</td><td class="rg-sold">' . number_format($rg['sold']) . '</td><td class="rg-admitted">' . number_format($rg['admitted']) . '</td><td class="rg-remaining">' . number_format($rg['remaining']) . '</td></tr>';
    }
    $body .= '</tbody></table></div>'
        . '<script>(function(){var panel=document.getElementById("reconPanel");if(!panel){return;}var gameId=panel.getAttribute("data-game-id");function set(id,val){var el=document.getElementById(id);if(el){el.textContent=Number(val).toLocaleString("en-US");}}function refresh(){fetch("gate.php?counts=1&game_id="+encodeURIComponent(gameId),{credentials:"same-origin"}).then(function(r){return r.json();}).then(function(d){if(!d||d.error){return;}set("reconSold",d.sold);set("reconAdmitted",d.admitted);set("reconRemaining",d.remaining);set("reconPasses",d.passes_sold);set("reconPassAdmitted",d.passes_admitted);if(d.my_scans!==undefined&&d.my_scans!==null){set("myScans",d.my_scans);}var rows=document.querySelectorAll("#reconGates tbody tr");rows.forEach(function(row){var gateNo=row.getAttribute("data-gate");var found=null;(d.per_gate||[]).forEach(function(g){if(String(g.gate_number)===gateNo){found=g;}});if(found){var s=row.querySelector(".rg-sold");if(s){s.textContent=Number(found.sold).toLocaleString("en-US");}var a=row.querySelector(".rg-admitted");if(a){a.textContent=Number(found.admitted).toLocaleString("en-US");}var r2=row.querySelector(".rg-remaining");if(r2){r2.textContent=Number(found.remaining).toLocaleString("en-US");}}});}).catch(function(){});}setInterval(refresh,15000);})();</script>';
}

// Validation form: QR payload or ticket code.
$body .= '<h2>Scan a ticket</h2>'
    . '<p>Scan a single game ticket or a season pass QR code, or type the code. A season pass needs today\'s game picked above first.</p>'
    . '<div class="card"><h3>Scan with the phone camera</h3>'
    . '<p class="muted">Tap the button, point the phone camera at the ticket QR code, and the ticket is checked at once. This needs the camera permission and a secure connection (https). If the camera will not open, type the code in the box below instead.</p>'
    . '<button type="button" id="scanStartBtn" data-tip="Open the phone camera and scan a ticket QR code">Scan with camera</button> '
    . '<button type="button" id="scanStopBtn" hidden data-tip="Stop the camera">Stop camera</button>'
    . '<div id="qr-reader" style="margin-top:12px"></div>'
    . '<p class="muted" id="scanStatus"></p></div>'
    . '<script src="assets/js/html5-qrcode.min.js"></script>'
    . '<script>(function(){var startBtn=document.getElementById("scanStartBtn");var stopBtn=document.getElementById("scanStopBtn");var statusEl=document.getElementById("scanStatus");var form=document.getElementById("validateForm");var input=document.getElementById("payloadInput");var scanner=null;var submitted=false;function say(msg){if(statusEl){statusEl.textContent=msg;}}function stopScanner(){if(!scanner){return;}var s=scanner;scanner=null;s.stop().then(function(){s.clear();if(stopBtn){stopBtn.hidden=true;}}).catch(function(){});}if(startBtn){startBtn.addEventListener("click",function(){if(typeof Html5Qrcode==="undefined"){say("The camera scanner could not load. Type the code in the box below instead.");return;}if(scanner){return;}say("Opening the camera. Point it at the ticket QR code.");scanner=new Html5Qrcode("qr-reader");scanner.start({facingMode:"environment"},{fps:10,qrbox:{width:250,height:250}},function(decoded){if(submitted){return;}submitted=true;say("Code read. Checking the ticket.");stopScanner();if(input){input.value=decoded;}if(form){form.submit();}},function(){}).catch(function(err){scanner=null;say("The camera could not open ("+(err&&err.message?err.message:"camera unavailable")+"). Type the code in the box below instead.");});if(stopBtn){stopBtn.hidden=false;}});}if(stopBtn){stopBtn.addEventListener("click",function(){stopScanner();say("Camera stopped.");});}})();</script>'
    . '<form method="post" action="gate.php" id="validateForm">'
    . Helpers::csrfField()
    . '<input type="hidden" name="form" value="validate">'
    . '<label>Ticket code, pass code or QR payload<br><input type="text" id="payloadInput" name="payload" required autocomplete="off" placeholder="GTS1:... or GTS-XXXXXXXXXX or GTS-PASS-XXXXXXXX"></label><br>'
    . '<button type="submit" data-tip="Check this ticket or pass and admit it">Validate ticket or pass</button>'
    . '</form>';

// Rotating code or seal code entry: ticket code plus the 6 character code.
$body .= '<h2>Ticket code plus rotating code or seal code</h2>'
    . '<p>When a buyer cannot show the QR code, read the ticket code and the 6 character code: the rotating code on their ticket screen, which changes every minute, or the seal code inside the gold seal on the ticket or its PDF. A seal copied onto another ticket does not match and fails.</p>'
    . '<form method="post" action="gate.php">'
    . Helpers::csrfField()
    . '<input type="hidden" name="form" value="rotating">'
    . '<label>Ticket code<br><input type="text" name="ticket_code" required autocomplete="off" placeholder="GTS-XXXXXXXXXX"></label><br>'
    . '<label>Rotating code or seal code<br><input type="text" name="rotating_code" required autocomplete="off" maxlength="6" placeholder="6 characters"></label><br>'
    . '<button type="submit" data-tip="Check the ticket code and code together">Check code</button>'
    . '</form>';

if ($result !== null) {
    $outcome = $result['outcome'];
    $cls = $outcome === 'admitted' ? 'flash-ok' : 'flash-error';
    $body .= '<div class="flash ' . $cls . '"><strong>' . Helpers::esc(strtoupper($outcome)) . '</strong>: '
        . Helpers::esc($result['message']) . '</div>';
    if ($resultTicket !== null && ($outcome === 'admitted' || $outcome === 'already_used')) {
        $typeLabel = Tickets::TYPES[$resultTicket['ticket_type']] ?? $resultTicket['ticket_type'];
        $body .= '<table>'
            . '<tr><td>Name</td><td><strong>' . Helpers::esc($resultTicket['holder_name']) . '</strong></td></tr>'
            . '<tr><td>Gate</td><td><strong>Gate ' . (int) $resultTicket['gate_number'] . '</strong></td></tr>'
            . '<tr><td>Section</td><td><strong>' . Helpers::esc($resultTicket['section_name']) . '</strong></td></tr>'
            . '<tr><td>Row</td><td><strong>' . Helpers::esc($resultTicket['row_label']) . '</strong></td></tr>'
            . '<tr><td>Seat</td><td><strong>' . (int) $resultTicket['seat_number'] . '</strong></td></tr>'
            . '<tr><td>Ticket type</td><td><strong>' . Helpers::esc($typeLabel) . '</strong></td></tr>'
            . '</table>';
        if ($outcome === 'already_used') {
            $firstGate = Database::fetch(
                "SELECT gate_number FROM gates WHERE id = ? LIMIT 1",
                [(int) $resultTicket['scanned_gate_id']]
            );
            $body .= '<p>First scanned at <strong>' . Helpers::esc((string) $resultTicket['scanned_at']) . '</strong>'
                . ' at <strong>Gate ' . (int) ($firstGate['gate_number'] ?? 0) . '</strong>. Do not admit again.</p>';
        }
    }
    if ($resultPass !== null && ($outcome === 'admitted' || $outcome === 'already_used' || $outcome === 'expired')) {
        $passLeague = Tickets::passLeague($resultPass);
        $passEnds = Tickets::passEndsAt($resultPass);
        $passUsed = Tickets::passGamesUsed((int) $resultPass['id']);
        $body .= '<table>'
            . '<tr><td>Name</td><td><strong>' . Helpers::esc($resultPass['buyer_name']) . '</strong></td></tr>'
            . '<tr><td>Season pass</td><td><strong>' . Helpers::esc($passLeague['name'] ?? '') . '</strong></td></tr>'
            . '<tr><td>Pass code</td><td><strong>' . Helpers::esc($resultPass['pass_code']) . '</strong></td></tr>'
            . '<tr><td>Ends</td><td><strong>' . Helpers::esc($passEnds !== null ? date('l, j F Y', strtotime($passEnds)) : 'End of the league') . '</strong></td></tr>'
            . '<tr><td>Games used</td><td><strong>' . $passUsed . '</strong></td></tr>'
            . '</table>';
        if ($outcome === 'already_used') {
            $firstPass = Database::fetch(
                "SELECT pa.*, g.gate_number FROM pass_admissions pa JOIN gates g ON g.id = pa.gate_id WHERE pa.pass_id = ? AND pa.game_id = ? LIMIT 1",
                [(int) $resultPass['id'], $gateGameId]
            );
            if ($firstPass !== null) {
                $body .= '<p>First scanned for this game at <strong>' . Helpers::esc((string) $firstPass['scanned_at']) . '</strong>'
                    . ' at <strong>Gate ' . (int) $firstPass['gate_number'] . '</strong>. Do not admit again for this game.</p>';
            }
        }
    }
}

// Offline manifest.
$games = gts_manifest_games();
$gameOptions = '<option value="0">Pick a game</option>';
foreach ($games as $g) {
    $gameOptions .= '<option value="' . (int) $g['id'] . '">' . Helpers::esc($g['home_team'] . ' vs ' . $g['away_team'] . ', ' . $g['starts_at']) . '</option>';
}
$body .= '<h2>Offline manifest</h2>'
    . '<p>Download the manifest before match day. It is signed by this system, so a steward can check it was not edited. If the network is down at the gate, use the printed list below.</p>'
    . '<form method="get" action="gate.php">'
    . '<input type="hidden" name="manifest" value="csv">'
    . '<label>Game<br><select name="game_id" required>' . $gameOptions . '</select></label> '
    . '<label>Gate<br><select name="gate_id"><option value="0">All gates</option>' . $options . '</select></label> '
    . '<button type="submit" data-tip="Download the day manifest as a CSV file">Download CSV</button>'
    . '</form>'
    . '<form method="get" action="gate.php">'
    . '<input type="hidden" name="manifest" value="json">'
    . '<label>Game<br><select name="game_id" required>' . $gameOptions . '</select></label> '
    . '<label>Gate<br><select name="gate_id"><option value="0">All gates</option>' . $options . '</select></label> '
    . '<button type="submit" data-tip="Download the signed manifest as JSON">Download signed manifest (JSON)</button>'
    . '</form>'
    . '<form method="get" action="gate.php">'
    . '<input type="hidden" name="manifest" value="print">'
    . '<label>Game<br><select name="game_id" required>' . $gameOptions . '</select></label> '
    . '<label>Gate<br><select name="gate_id"><option value="0">All gates</option>' . $options . '</select></label> '
    . '<button type="submit" data-tip="Open the printable manifest page">Printable manifest</button>'
    . '</form>';

// Manifest signature check.
$body .= '<h2>Check a manifest</h2>'
    . '<p>Paste a downloaded signed manifest (JSON) or upload the file. The check tells you whether it was produced by this system and not edited.</p>';
if ($manifestCheck !== null) {
    $cls = $manifestCheck['ok'] ? 'flash-ok' : 'flash-error';
    $body .= '<div class="flash ' . $cls . '">' . Helpers::esc($manifestCheck['message']) . '</div>';
}
$body .= '<form method="post" action="gate.php" enctype="multipart/form-data">'
    . Helpers::csrfField()
    . '<input type="hidden" name="form" value="checkmanifest">'
    . '<label>Signed manifest (JSON)<br><textarea name="manifest_json" rows="4" placeholder="Paste the manifest JSON here"></textarea></label><br>'
    . '<label>Or upload the manifest file<br><input type="file" name="manifest_file" accept=".json,application/json"></label><br>'
    . '<button type="submit" data-tip="Check the manifest signature">Check manifest</button>'
    . '</form>';

// Sync offline scans.
$body .= '<h2>Sync offline scans</h2>'
    . '<p>Scans recorded while the network was down come back here. Paste one scan per line, code then the original scan time after a comma, or paste or upload a JSON list of scans. Season passes need today\'s game picked above.</p>';
if ($syncResult !== null) {
    if (!empty($syncResult['error'])) {
        $body .= '<div class="flash flash-error">' . Helpers::esc($syncResult['error']) . '</div>';
    } else {
        $body .= '<div class="flash flash-ok">Synced: ' . (int) $syncResult['admitted'] . ' admitted, ' . (int) $syncResult['already_used'] . ' already used, ' . (int) $syncResult['invalid'] . ' invalid.</div>';
        foreach ($syncResult['results'] as $r) {
            $cls = $r['outcome'] === 'admitted' ? 'flash-ok' : ($r['outcome'] === 'already_used' ? 'flash-error' : 'flash-error');
            $body .= '<div class="flash ' . $cls . '">' . Helpers::esc($r['code'] . ': ' . $r['message']) . '</div>';
        }
    }
}
$body .= '<form method="post" action="gate.php" enctype="multipart/form-data">'
    . Helpers::csrfField()
    . '<input type="hidden" name="form" value="syncoffline">'
    . '<label>Offline scans<br><textarea name="scans_text" rows="5" placeholder="GTS-XXXXXXXXXX, 2026-12-02 15:30:00"></textarea></label><br>'
    . '<label>Or upload the scans file<br><input type="file" name="scans_file" accept=".json,.txt,.csv"></label><br>'
    . '<button type="submit" data-tip="Sync these offline scans into the system">Sync offline scans</button>'
    . '</form>';

// Printable manifest page.
if (Helpers::get('manifest') === 'print') {
    $gameId = Helpers::getInt('game_id');
    $mGateId = Helpers::getInt('gate_id', $gateId);
    $game = Database::fetch(
        "SELECT g.*, l.name AS league_name FROM games g JOIN leagues l ON l.id = g.league_id WHERE g.id = ? LIMIT 1",
        [$gameId]
    );
    if ($game === null) {
        $body .= '<p>Pick a game first.</p>';
    } else {
        $manifest = gts_manifest($gameId, $mGateId);
        $rows = $manifest['rows'];
        $verified = Tickets::verifyManifest($manifest);
        $print = '<h1>Day manifest (printed fallback)</h1>'
            . '<p><strong>' . Helpers::esc($game['league_name'] . ': ' . $game['home_team'] . ' vs ' . $game['away_team']) . '</strong><br>'
            . 'Date: ' . Helpers::esc($game['starts_at']) . '<br>'
            . 'Gate: ' . ($mGateId > 0 ? 'Gate ' . (int) $mGateId : 'All gates') . '<br>'
            . 'Generated: ' . Helpers::esc((string) $manifest['generated_at']) . '<br>'
            . 'Signature: ' . Helpers::esc(substr((string) $manifest['signature'], 0, 16)) . '... '
            . ($verified ? '(signature verified, this manifest was produced by this system)' : '(SIGNATURE CHECK FAILED, do not use this manifest)') . '<br>'
            . 'Tickets listed: ' . count($rows) . '</p>'
            . '<p>If the network is down, check each ticket code against this list and mark it used by hand. '
            . 'When the network returns, enter the scans in the Sync offline scans form on the gate page, one line per scan with the code and the time it was scanned. A ticket already marked used on this list must not be admitted again.</p>'
            . '<table><tr><th>Ticket code</th><th>Name</th><th>Gate</th><th>Section</th><th>Row</th><th>Seat</th><th>Type</th><th>Status</th><th>Scanned at</th></tr>';
        foreach ($rows as $r) {
            $print .= '<tr><td>' . Helpers::esc($r['ticket_code']) . '</td>'
                . '<td>' . Helpers::esc($r['holder_name']) . '</td>'
                . '<td>Gate ' . (int) $r['gate_number'] . '</td>'
                . '<td>' . Helpers::esc($r['section_name']) . '</td>'
                . '<td>' . Helpers::esc($r['row_label']) . '</td>'
                . '<td>' . (int) $r['seat_number'] . '</td>'
                . '<td>' . Helpers::esc(Tickets::TYPES[$r['ticket_type']] ?? $r['ticket_type']) . '</td>'
                . '<td>' . Helpers::esc($r['status']) . '</td>'
                . '<td>' . Helpers::esc((string) ($r['scanned_at'] ?? '')) . '</td></tr>';
        }
        $print .= '</table><p><button type="button" onclick="window.print()" data-tip="Print this manifest">Print this manifest</button></p>';
        echo Layout::page('Day manifest', $workspace, $print, 'gate.php', 'Gate');
        exit;
    }
}

echo Layout::page('Gate validation', $workspace, $body, 'index.php', 'Hub');
