# GIIN Tickets - module contracts

Read BLUEPRINT.md first. This file states the exact APIs the page builders
must use. Do not invent new method names. All paths are under
`~/workspace/giin-tickets/`. PHP 8.1 compatible code only (no readonly
classes, no typed class constants, no 8.2+ syntax). No em dashes or en
dashes anywhere in user facing copy or docs.

## Shared

- `require __DIR__ . '/../src/bootstrap.php';` at the top of every entry
  point. It loads config, starts the session, connects the database and
  registers the autoloader for `GTS\Lib\*` and `GTS\Pages\*`.
- `gts_config('key')` reads config. `gts_config('hold_minutes')` is 10.
- `GTS\Lib\Database`: `run($sql, $params)`, `fetch($sql, $params)`,
  `fetchAll($sql, $params)`, `fetchColumn($sql, $params)`, `lastInsertId()`,
  `begin()`, `commit()`, `rollback()`, `now()` (UTC datetime string).
  All queries use bound parameters. Never build SQL with user input.
- `GTS\Lib\Helpers`: `esc($v)`, `money($amount)`, `moneyShort($amount)`,
  `moneyUsd($ldAmount, $rate)` (US$ value of a Liberian dollar amount at
  the given rate in L$ per US$1; a zero or negative rate renders $0.00),
  `code($length)` (random ticket style code), `csrfField()`,
  `csrfCheck()`, `requireCsrf()`, `flash($key, $msg = null)`,
  `redirect($url)`, `post($key)`, `get($key)`, `postInt($key)`,
  `getInt($key)`, `validEmail($email)`, `isPost()`.
- `GTS\Lib\Layout`: `head($title, $extraCss = '', $forceTheme = null)`,
  `navbar($workspace, $backUrl = '', $backLabel = 'Back')`,
  `footer()`, `page($title, $workspace, $body, $backUrl = '', $backLabel = 'Back', $forceTheme = null)`,
  `icon($name)` (venue, money, calendar, clock, ticket, gate, seat, users,
  chart, shield, check, home, list, settings, refund), `flashes()`,
  `flagBadge($code)` (county flag badge: the real flag image shipped for
  all 15 Liberian counties and Sierra Leone, or a replacement uploaded by
  staff; otherwise the 3 letter code on a county colour; the same badge on
  fixture cards and on tickets) and
  `flagColor($code)`; `flagImagePath($code)` returns the flag image
  path or null (per request cached).
  The splash page calls `Layout::page(..., $forceTheme = 'dark')`. Every
  other page leaves the theme unset (light default, stored choice wins).
- `GTS\Lib\TicketCard::render($ticket, $game, $venue, $sample = false, $workspace = null)` and
  `TicketCard::sample($game, $venue, $workspace = null)` for the SAMPLE ticket in My Tickets.
  The header shows the workspace name with its official seal (logo_path).
  The fixture block shows the county flag badge beside each team name.
  A real ticket carries the gold OFFICIAL seal in the header with its own
  seal code under OFFICIAL (Tickets::sealCode) and a literal OFFICIAL
  TICKET pill under the header; the sample ticket carries the plain SAMPLE
  pill instead, no seal and no OFFICIAL TICKET marking.
  A ticket row must carry `gate_number` and `section_name`; use
  `Tickets::ticketsForOrder($orderId)` to get them.
- `GTS\Lib\TicketPdf::render($ticket, $game, $venue, $workspace = null)`
  returns the PDF bytes for one real ticket (official layout: Ministry
  header with seal, fixture with county flags, signed single-use QR code);
  `TicketPdf::send(...)` sends it as a download and stops. Pure PHP, no
  library; needs GD for the QR image.
- `GTS\Lib\Audit::log($userId, $workspaceId, $action, $entity, $entityId, $details)`.
- `GTS\Lib\Auth`: `attempt($email, $password)`, `logout()`, `user()`,
  `check()`, `role()`, `requireRole($roles, $loginUrl)`,
  `createUser($workspaceId, $name, $email, $password, $role)`,
  `portalForRole($picked, $user)` returns platform.php, staff.php or
  gate.php when the picked role matches the account, else null.
  Roles: platform_owner, super_admin, ticket_monitor, finance_monitor,
  seat_monitor, gate_verifier. Human labels are in `Auth::ROLES`.
  Organizer roles are `Auth::ORGANIZER_ROLES`; the three staff sign in
  picks are `Auth::SIGNIN_ROLES`.
- `GTS\Lib\Mailer::send($to, $subject, $html, $text = '', $attachments = [])`,
  where each attachment is `['filename','content','type']` (raw bytes).
  `Mailer::sendTicket($order, $tickets)` attaches one PDF per ticket
  (`TicketPdf::render`, `GIIN-Ticket-<ticket_code>.pdf`). Test mode logs to
  the outbox table and `storage/outbox/`, saving each attachment there and
  noting it in the .eml file; SMTP mode sends multipart/mixed with base64
  parts.
- `GTS\Lib\Sms::send($phone, $message)`, `Sms::sendTicketSms($order, $tickets)`,
  `Sms::sendWalletCode($phone, $code)`. Test mode logs to the outbox table
  (channel sms) and `storage/outbox/`; live mode posts to the configured
  provider endpoint and returns false when no provider or API key is set.
- `GTS\Lib\WhatsApp::send($phone, $message)`,
  `WhatsApp::sendAuthCode($phone, $code)`. Test mode logs to the outbox table
  (channel whatsapp) and `storage/outbox/`; live mode posts an approved
  Authentication template to the WhatsApp Cloud API and returns false when
  no phone number id, token or template is set. Authentication messages are
  charged per delivered message on Meta's rate card, they are not free.
- `GTS\Lib\PhoneCodes::normalize($phone)`, `PhoneCodes::valid($phone)`,
  `PhoneCodes::requestCode($phone, $purpose = 'wallet')` returns
  `['ok','message']` and sends the code by WhatsApp, `PhoneCodes::verifyCode($phone,
  $code, $purpose = 'wallet')` returns bool. Codes are 6 digits, expire after
  60 seconds, work once, are stored as an HMAC with the server secret, at most
  3 per phone per hour, 5 wrong guesses cancels the code. Table `phone_codes`.
- `GTS\Lib\EmailCodes` mirrors `PhoneCodes` for email: `normalize($email)`,
  `valid($email)`, `requestCode($email, $purpose = 'wallet')` sends the code
  by email, `verifyCode($email, $code, $purpose = 'wallet')` returns bool.
  Same rules: 6 digits, 60 second expiry, one use, HMAC stored, at most 3
  per email per hour, 5 wrong guesses cancels the code. Table `email_codes`.
- Season passes: `Tickets::issueSeasonPass($workspaceId, $leagueId, $buyer,
  $price)`, `Tickets::passQrPayload($pass)`, `Tickets::verifyPassPayload($payload)`,
  `Tickets::isPassPayload($payload)`, `Tickets::passLeague($pass)`,
  `Tickets::passEndsAt($pass)` (league end date, else last game in the league),
  `Tickets::passExpired($pass)`, `Tickets::passGamesUsed($passId)`,
  `Tickets::passesForPhone($phone)`, `Tickets::validatePassAtGate($payload,
  $gameId, $gateId, $staffUserId)` returns admitted, already_used, invalid or
  expired. `Tickets::validateAtGate($payload, $gateId, $staffUserId, $gameId = null)`
  handles a pass payload too when a game is given. Admissions live in
  `pass_admissions`, unique on pass and game, so a pass admits once per game.
  `Tickets::gateReconciliation($gameId)` returns sold, admitted and
  remaining for the game, per gate rows with the same three counts, and
  passes sold and admitted for the game; sold means tickets issued and
  not refunded (status valid or used).
- `GTS\Lib\Payments::methods()` (mtn_momo, orange_momo, other_momo, card,
  ussd), `Payments::chargeOrder($order, $method)` returns
  `['status','provider_ref','raw','message']` with status success, pending
  or failed. `Payments::markPaid($orderId, $providerRef)`.

## Seats and tickets

- `GTS\Lib\Seats`: `holdMinutes()`, `releaseExpiredHolds()`,
  `seatState($gameId, $seatId, $sessionKey)` returns available, held,
  held_by_me or sold. `holdSeats($sessionKey, $gameId, $seatIds)` returns
  `['held','failed','errors','expires_at']`; it locks the seat rows
  (SELECT ... FOR UPDATE on MySQL) inside the transaction and reports
  failed seats by row and seat label, not by seat id.
  `nearestFree($gameId, $gateId, $seatId, $count = 3)` returns the nearest
  free seats in the same gate, same row first, for the "just taken" offer.
  `releaseHolds($sessionKey, $gameId = null)`.
  `gateSeats($gameId, $gateId, $sessionKey)` returns seats with `state`.
  `gateSummary($gameId)` returns per gate totals. `checkUniqueness($venueId)`
  returns the duplicate count (must be 0). `adjacentSeats($gameId, $gateId,
  $count, $sessionKey)` returns seat ids for family seating.
- `GTS\Lib\Tickets`: `TYPES` map, `typeMultiplier($type)`,
  `priceFor($gameId, $sectionId, $type)`,
  `createOrder($gameId, $buyer, $items, $method, $sessionKey, &$errors)`
  where `$buyer` is `['name','email','phone']` and `$items` is a list of
  `['seat_id','ticket_type','holder_name']`. Returns the order row or null.
  `confirmPayment($orderId, $providerRef)` activates tickets and sends the
  email and the ticket SMS. `failPayment($orderId)`. `ticketsForOrder($orderId)`,
  `ordersForBuyer($email, $phone = '')`, `ordersForPhone($phone)` (the wallet
  key), `qrPayload($ticket)` returns the ticket's signed token
  (`GTS1:<base64url JSON>:<HMAC>`; the JSON binds ticket ID, ticket code,
  event, seat, gate, row, seat number, holder, buyer fingerprint and issue
  time),
  `verifyPayload($payload)` verifies the HMAC and checks every bound field
  against the ticket row and the order's buyer email,
  `decodeToken($payload)` returns `['kind','data','signature']` or null,
  `tokenSignature($ticket, $buyerEmail)`, `signatureMatches($ticket)`,
  `buyerFingerprint($email)` (keyed fingerprint, never the raw email),
  `validateAtGate($payload, $gateId, $staffUserId)`
  returns `['outcome','ticket','message']` with outcome admitted,
  already_used, invalid or refunded. The mark-used UPDATE only touches a
  ticket still valid, so two simultaneous scans admit once. `rotatingCode($ticket, $window = null)`
  returns the 6 character code that changes every minute;
  `verifyRotatingCode($ticketCode, $code)` checks ticket code plus rotating
  code together (current or last minute). `sealCode($ticket)` returns the
  6 character seal code taken from the ticket's own signed token;
  `verifySealCode($ticketCode, $code)` checks ticket code plus seal code
  together against the ticket record. The gate accepts the rotating code
  or the seal code in the same code entry. `signedManifest($gameId, $gateId =
  null)` returns rows plus an Ed25519 signature, the algorithm and the
  server public key; `verifyManifest($manifest)` requires the manifest
  public key to match the server's and verifies the detached signature
  with sodium. `syncOfflineScans($scans, $gateId, $staffUserId, $gameId = null)`
  syncs offline scans back (each scan `['code','scanned_at']`); a valid
  ticket is marked used with its original scan time, an already used ticket
  is reported with the first scan time and gate, and a pass code is
  admitted once per game for the given game. Returns `['results',
  'admitted','already_used','invalid']`. `transfer($ticketId, $toName, $toEmail,
  $fromName)`, `requestRefund($ticketId, $reason)` returns `['ok','message']`,
  `issueSeasonPass($workspaceId, $leagueId, $buyer, $price)`,
  `listForResale($ticketId, $sellerOrderId)`, `joinWaitlist($gameId, $buyer,
  $seatsWanted)`.
  Config keys for the manifest: `manifest_private_key` and
  `manifest_public_key` (base64 Ed25519 keys; tools/install.php generates
  them when empty).
- `GTS\Lib\Qr::toFile($text, $path, $size = 6, $margin = 2)`,
  `Qr::dataUri($text)`.

## Fixtures, leagues, analytics

- `GTS\Lib\FixtureImport`: `allowedExtensions()`,
  `detectType($filename)`, `extractText($path, $type)` (throws
  RuntimeException for .doc with a save as .docx message),
  `parseFixture($text)` returns `['games','skipped']` where each game is
  `['home','away','date','time','venue','stage','sport','raw']`, sport
  football, kickball or null when the line names no sport,
  `defaultPrices()`, `generate($workspaceId, $leagueId, $venueId, $games)`
  inserts hidden games with per section prices and the sport, returns inserted ids.
- `GTS\Lib\Analytics`: `totals($workspaceId)`,
  `salesByPeriod($workspaceId, $period, $from, $to)` with period minute,
  hour, day, week or month, `revenueByMethod($workspaceId, $from, $to)`,
  `salesByGate($gameId)`, `entriesByGate($gameId)`,
  `salesBySection($gameId)`, `exportCsv($filename, $header, $rows)`.
- `GTS\Lib\Schema::skdGates()` (gate plan), `Schema::rowsForGate($count)`,
  `Schema::install($pdo, $driver)`, `Schema::ddl($driver)`.
- `GTS\Lib\Seed::run($pdo, $driver, $demo = false)` returns ids and counts.

## Data the pages need

- The Ministry workspace: `SELECT * FROM workspaces WHERE slug = 'ministry-youth-sports'`.
- Published games for buyers: `games.status = 'published'` AND the league
  `status = 'published'`. Never show a hidden game or a game in a hidden
  league to a buyer. A helper is not provided; write the join in the page.
- Game sections and prices: `game_sections` joined to `sections`.
- Buyer identity: no account. My Tickets looks up by email (and phone).
  After a purchase the buyer sees the real ticket on screen at once, in
  My Tickets, and by email.
- Session key for holds: `session_id()`.

## Entry points

- `public/index.php`: buyer hub only. Pages: splash (dark, auto opens the
  hub), hub (four tiles), events (date chips, game cards with small icons),
  buy (pick a game, pick a gate, pick how many seats, pick the exact
  seats), checkout (name, email, phone only, ticket type radios, payment
  radios), ticket issued screen (shows the ticket at once), My Tickets
  (guest wallet keyed by phone: checkout unlocks it at once on the same
  device; on another device Find my tickets sits at the very top with a
  phone field, a one time code by WhatsApp loads the tickets; no account, no
  password; sample ticket before buying, real tickets after,
  transfer, refund, resale, waitlist, season pass), offline wallet note.
  Bottom nav with Home, Events, Buy Tickets, My Ticket. Hub tiles carry
  icon and label only, no descriptions; all four the same size; the Buy
  Tickets tile uses class "tile tile-buy" (blue background, white text).
  Every real ticket shows a Download button for its PDF
  (`ticket.php?code=<ticket_code>&format=pdf`).
- `public/staff.php`: staff sign in plus role views. Super Admin: everything
  (leagues, fixtures, games, venue manager, staff, audit log, settings).
  Ticket Monitor: ticket counts per event and section. Finance Monitor:
  money, totals, payment methods, reconciliation, every amount in
  Liberian dollars and in US dollars at the workspace rate `usd_rate_ld`
  (L$ per US$1, seeded 164.51, the Central Bank of Liberia reference rate
  on 2 December 2026, changeable by the Super Admin in Settings), with
  total revenue, refunds approved and net revenue in both currencies.
  A Refunds tab (Super Admin and Finance Monitor) lists every refund
  request with amounts in both currencies and Approve and Reject buttons
  (`refund_decide`, back to the view it came from). Seat Monitor: seats
  taken, held, available per section and gate. Analytics per minute, hour,
  day, week, month with charts and CSV export. Staff logins in the audit log.
  The fixture manager (Organizer::fixtureView) has a County flags card:
  upload a flag image per county (`flag_upload`: JPG, PNG, GIF or WebP,
  under 500 KB, getimagesize checked, filename from the county code only,
  stored under `public/assets/img/flags/`) or remove it (`flag_remove`,
  back to the colour badge). Table `flags` (code unique, name,
  image_path, created_at, updated_at), seeded with all 15 Liberian
  counties plus Sierra Leone, each with its real flag image.
- `public/staff-signin.php`: the staff sign in page for organizers and
  gate verifiers. Pick Organizer or Gate Verifier first, then email and
  password, then the matching portal. A pick that does not match the
  account is refused, and a Platform Owner pick is refused outright:
  the owner signs in at the console door.
- `public/console.php`: the Platform Owner sign in, the console entry
  point at console.gts.giin.co.rw. Platform Owner only; organizer and
  gate verifier accounts are refused here. A sign in here leads only
  to `platform.php`. Sign out from the platform portal returns here.
- `public/platform.php`: Platform Owner portal. It takes no sign in
  itself: anyone not signed in as the Platform Owner is sent to the
  console door. System health only
  (uptime, performance, errors, settings, configuration, integrations,
  audit log). Workspaces panel: create, rent, plan, suspend, reactivate,
  close, rent requests. Venue setup for an organiser. Organiser business
  data (ticket counts, buyers, amounts, revenue) is locked unless a
  consent request for that workspace is approved, or a court order is
  recorded. Consent request flow lives here. Public Rent a Workspace page
  (`platform.php?view=rent`): application form only, no workspace list,
  no workspace names, logos or details shown to a visitor. Filing the
  form creates a workspace with status pending, which is the rent request
  the Platform Owner approves inside the owner portal.
- `public/gate.php`: gate validation. Staff sign in or gate code. Enter a
  ticket code or QR payload, or scan with the phone camera (Scan with
  camera button, html5-qrcode 2.3.8 vendored in public/assets/js, rear
  camera, the code is read and the ticket is checked at once, typing the
  code stays as the fallback). Admit once, second scan shows already used
  with first scan time and gate. Steward sees name and seat only.
  Reconciliation panel: tickets sold, scanned in and still to come per
  gate and for the game, plus season passes sold and admitted, refreshing
  every 15 seconds from `gate.php?counts=1&game_id=N` (same session sign
  in, JSON). Several verifiers scan at the same time; every scan is
  checked against the same database. Offline manifest: download the day manifest (CSV, signed JSON and
  printable HTML) and a printed manifest fallback note; the manifest is
  signed with Ed25519 and can be checked on the same page. Sync offline
  scans form: paste one scan per line (code, original scan time) or
  upload a JSON list, and the scans sync back with their original times.
  Season passes need today's game picked first.
- `public/ticket.php`: public ticket view by signed code (`?code=`).
  `?code=<ticket_code>&format=pdf` sends the ticket PDF download
  (`TicketPdf::send`) for a valid ticket. The ticket view shows the
  rotating code below the card, refreshed without a full page reload, and
  a Download button for the PDF.
- `public/webhook.php`: provider callbacks (MTN, Orange). Verify the
  signature against config, mark the order paid via
  `Tickets::confirmPayment`, never trust an unsigned call.
- `tools/install.php`: CLI installer. Creates the schema, seeds the data,
  creates the platform owner account from CLI arguments. Never run from
  the web without a one time token.
- `tools/check.php`: CLI health check (config present, DB reachable,
  tables exist, seat uniqueness is zero, QR renders, mail test mode).
- `tests/smoke.php`: CLI smoke test on SQLite. Install, seed, render
  splash and hub, gate picking, seat selection, hold, checkout, ticket
  issue, QR verify, gate validation once then already used, league
  creation, fixture import of CSV and docx samples, Generate, publish
  and buyer visibility. Exit code 0 only when every step passes.
- `sql/schema.sql`: MySQL DDL generated from `Schema::ddl('mysql')`.
- `DEPLOY.md`: deployment guide written for Elena (she holds the
  ServerByt credentials and does the deploy with Rocky; Suku does not
  sign in to the panel). Steps: subdomain or folder, database and user,
  file upload, config values, installer run, smoke check, handover to
  the Ministry. Lists credentials still needed from elsewhere (MoMo API
  keys, SMTP details, SMS provider, WhatsApp Cloud API details).
- `README.md`: what the system is, how to run it locally, how to test.
- `.gitignore`: `config/config.php`, `storage/`, `*.sqlite`, `.DS_Store`.
