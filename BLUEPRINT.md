# GIIN Ticketing System (GTS) - Blueprint

Full name: GIIN Ticketing System. Short form: GTS. Platform name: GIIN Tickets.
Owner: Global Impact Innovators Ltd (GIIN). First workspace: Ministry of Youth
and Sports Liberia. Approved by Suku 2026-12-02: the prototype is perfect,
start the real build now.

## 1. Stack

- Plain PHP 8.1, no framework, no Composer, no Node, no long running process.
- MariaDB (MySQL) through PDO with prepared statements everywhere.
- Runs on ServerByt shared cPanel hosting (PHP 8.1, MySQL databases), the same
  shape as the GiinForm stack decision.
- QR codes: vendored phpqrcode library (LGPL 3) in `src/vendor/phpqrcode/`,
  rendered with GD. No external service is needed to draw a code.
- Fixture file reading: pure PHP. ZipArchive for .docx and .xlsx, a small
  built in text extractor for PDF, plain parsing for CSV and text.
- Mail: a small built in SMTP client (`src/Lib/Mailer.php`) plus a test mode
  that writes messages to `storage/outbox/` instead of sending.
- SMS and Mobile Money: integration points with clear config placeholders and
  an honest test mode while credentials are not yet supplied. The system never
  claims a live payment works without credentials. SMS lives in
  `src/Lib/Sms.php`: test mode writes to the outbox table and
  `storage/outbox/`, live mode posts to the configured provider endpoint.

## 2. Layout of the codebase

```
giin-tickets/
  BLUEPRINT.md            this file
  README.md               what the system is, how to run it locally
  DEPLOY.md               deployment guide, written for Elena (see section 9)
  .gitignore              config.php, storage/, uploads are never committed
  config/
    config.example.php    copy to config.php, fill in, keep outside the web root
  public/                 web root on the server (public_html/gts or a subdomain)
    index.php             buyer hub: splash, hub, events, buy flow, My Tickets
    console.php           Platform Owner sign in: the console entry point, leads only to platform.php
    staff-signin.php      staff sign in: pick Organizer or Gate Verifier first, then credentials, then your portal
    staff.php             staff portal entry point (separate from the buyer hub)
    platform.php          Super Super Admin portal entry point (separate from the sign in doors)
    gate.php              gate validation and offline manifest
    ticket.php            public ticket view by signed code (QR target)
    assets/css/app.css    one stylesheet, light default, dark theme
    assets/js/app.js      theme toggle, tooltips, countdown, seat picking
    assets/img/           GIIN Tickets logo (SVG), Ministry seal (JPG)
  src/
    bootstrap.php         loads config, starts session, wires the database
    Lib/                  Database, Auth, Csrf, Helpers, Mailer, Payments,
                          Qr, Seats, Tickets, FixtureImport, Audit, Analytics
    Pages/                one class per screen group, shared by the entry points
    vendor/phpqrcode/     vendored QR encoder (LGPL 3)
  sql/
    schema.sql            MySQL DDL, generated from src/Lib/Schema.php
    seed.sql              seed data (workspaces, SKD venue, gates, leagues)
  tools/
    install.php           CLI installer: creates schema and seed data
    check.php             CLI health check used before a deploy
  tests/
    smoke.php             CLI smoke test, SQLite backed, no live services
  storage/                outbox, uploads, logs (never committed, never public)
```

## 3. Entry points (separate by design)

- Buyer hub (`public/index.php`): splash, workspace picker, Home,
  Events, Buy Tickets, My Ticket. Buyer only. No staff, platform or
  console links inside it. After the splash the fan picks a workspace
  from the list of active workspaces, each with its logo and name;
  the pick is kept in the session (`gts_ws_id`) and everything the
  fan does after that, events, seat picking, checkout, wallet, Find
  My Tickets, belongs to that workspace only. A "Switch workspace"
  link on the hub returns to the list. The Rent a Workspace page
  still lists no existing workspaces; the picker is the only public
  list of workspaces.
- Console sign in (`public/console.php`): the Platform Owner entry
  point, reached at console.gts.giin.co.rw, a subdomain pointing at
  the same document root as gts.giin.co.rw. Only the Platform Owner
  (Super Super Admin, GIIN) signs in here, and it leads only to the
  platform portal. Organizer and gate verifier accounts are refused
  at this door. The console address is given only to the Platform
  Owner; it is never linked from the buyer hub or the staff door.
- Staff sign in (`public/staff-signin.php`): the entry point for
  organizers and gate verifiers, separate from the buyer hub and from
  the console door. The person picks who they are first (Organizer or
  Gate Verifier), then enters the email and password the admin gave
  them, and the page takes them to their own portal. A pick that does
  not match the account is refused, and a Platform Owner pick is
  refused outright: the owner signs in at the console door. The admin
  sets up organizers, gate verifiers and the other staff accounts in
  the staff portal and hands each person their credentials. The staff
  sign in URL is given directly to staff; it is never linked from the
  buyer hub, and no staff button appears on the fan side.
- Staff portal (`public/staff.php`): Ministry Super Admin and the three
  monitors sign in here. Each role sees only its own view.
- Platform Owner portal (`public/platform.php`): Super Super Admin (GIIN).
  System health only. It takes no sign in itself: anyone not signed in
  as the Platform Owner is sent to the console door. Organiser business
  data is locked unless the organiser grants consent or a court order
  is recorded, with a consent request flow. Sign out returns the owner
  to the console door; staff sign out returns to the staff sign in page.
- Gate validation (`public/gate.php`): scan or type a ticket code, admit once,
  reject a second scan with the first scan time and gate. The scanner
  window has a phone camera scan: the steward taps Scan with camera, the
  phone camera opens, and the QR code is read and checked at once
  (html5-qrcode 2.3.8, vendored in public/assets/js, so it loads with the
  page and needs no CDN; camera needs https and the camera permission,
  typing the code stays as the fallback). Several verifiers can scan at
  the same time at different gates: every scan is checked against the
  same database, so two stewards cannot admit the same ticket twice. A
  reconciliation panel shows tickets sold, scanned in and still to come
  for the game, per gate and for the whole game, plus season passes sold
  and admitted for the game, and it refreshes every 15 seconds from
  gate.php?counts=1, so the counts settle the question of how many
  tickets were sold as scans land. Works from a downloaded offline
  manifest and a printed manifest fallback.

## 4. Database schema (MariaDB)

- `workspaces`: id, name, slug, logo_path, plan, status, contact fields,
  created_at. Seeded with the Ministry of Youth and Sports Liberia and a
  sample workspace.
- `users`: id, workspace_id (null for the platform owner), name, email,
  password_hash (Argon2id), role (platform_owner, super_admin,
  ticket_monitor, finance_monitor, seat_monitor), status, last_login_at.
- `venues`: id, workspace_id, name, city, capacity, layout_note.
- `sections`: id, venue_id, name, side (north, south, east, west), sort.
- `gates`: id, venue_id, section_id, gate_number, label, seat_count,
  rows_json. Gate numbers are unique per venue.
- `seats`: id, gate_id, section_id, row_label, seat_number, accessible.
  Identity is section plus row plus seat number within the row. No two seats
  share one identity. The seed generates all 22,000 SKD seats.
- `leagues`: id, workspace_id, name, season, status (published, hidden),
  starts_at, ends_at.
- `games`: id, league_id, workspace_id, venue_id, home_team, away_team,
  home_flag, away_flag, starts_at, stage, status (published, hidden).
- `game_sections`: id, game_id, section_id, price, currency.
- `orders`: id, order_code, buyer_name, buyer_email, buyer_phone, game_id,
  total_amount, currency, payment_method, payment_ref, status, created_at.
- `tickets`: id, order_id, ticket_code, qr_signature, gate_id, seat_id,
  section_id, row_label, seat_number, ticket_type, price, status (valid,
  used, refunded, transferred, resold), scanned_at, scanned_gate_id,
  holder_name, created_at.
- `holds`: id, session_key, game_id, seat_id, expires_at. Ten minute holds,
  expired holds are released lazily on every seat read.
- `payments`: id, order_id, provider, provider_ref, amount, status,
  raw_response, created_at.
- `resale_listings`: id, ticket_id, seller_order_id, price, status.
- `transfers`: id, ticket_id, from_name, to_name, to_email, created_at.
- `refunds`: id, ticket_id, reason, amount, status, created_at.
- `season_passes`: id, workspace_id, league_id, buyer_name, buyer_email,
  buyer_phone, pass_code, price, status, created_at.
- `waitlist`: id, game_id, buyer_name, buyer_email, buyer_phone,
  seats_wanted, status, created_at.
- `fixture_imports`: id, workspace_id, league_id, filename, file_type,
  raw_text, parsed_json, status, created_at.
- `consent_requests`: id, workspace_id, requested_by, scope, status
  (pending, approved, declined), decided_by, decided_at, created_at.
- `audit_log`: id, user_id, workspace_id, action, entity, entity_id, ip,
  details, created_at. Staff logins are recorded here.
- `settings`: workspace_id, setting_key, setting_value (non secret config
  only; secrets live in config.php, never in the database).
- `outbox`: id, channel (email, sms), recipient, subject, body, status,
  created_at. Test mode deliveries are recorded here.

## 5. SKD Sports Complex, working layout

Working total 22,000 seats, 19 gates, labelled as the working layout pending
the Ministry official seating plan. Per section and per gate seat counts are
editable in the venue manager (Ministry admin and platform owner venue setup).

- VIP Stand, north stand centre, Gates 13 and 14, 600 seats each, 1,200 total.
- Main Grandstand, north side Gates 12 and 15 (1,200 each) and west side
  Gates 3, 4, 5 and 6 (1,100 each), 6,800 total.
- Popular Stand, east side Gates 7 to 11, 1,500 each, 7,500 total.
- Around the Field, west side Gates 1 and 2 (1,000 each) and south end
  centre Gates 16 to 19 (1,125 each), 6,500 total.
- Scoreboard at the west end centre. Main entrance on the north side.
- Rows A to H per gate, seats numbered in order along each row. A seat check
  runs after every venue save and reports zero duplicates.

## 6. Modules

1. Buyer flow: splash, hub, events by date, gate first buying, seat picking,
   10 minute hold with countdown, three field checkout, payment choice,
   ticket issue, My Tickets, ticket view with QR.
2. Tickets: signed QR token (HMAC SHA256 over the whole token with the
   server secret; the token binds ticket ID, event, seat, gate, row, seat
   number, holder, buyer fingerprint and issue time), one scan only,
   transfer, refund window, resale at face value, season pass, waitlist,
   offline manifest signed with Ed25519, offline scan sync.
3. Payments: gateway interface, test gateway, Orange Money and MTN Mobile
   Money stubs with config placeholders, card and USSD flows, reconciliation
   of provider settlements against sales.
4. Mail and SMS: SMTP client (multipart/mixed, PDF attachments), test mode
   outbox, ticket email with QR and one PDF attachment per ticket, match
   day SMS reminder, lost ticket resend by phone number.
5. Leagues and fixtures: league CRUD, fixture import (PDF, Word, Excel,
   CSV, text), review table, Generate (sorted game cards, no AI), publish
   and hide per league and per game. Buyers only ever see published games.
6. Staff portal: role views, ticket counts, money totals, seat states,
   analytics per minute, hour, day, week and month with charts and export,
   audit log view, venue manager.
7. Platform Owner portal: workspaces (create, rent, plan, suspend,
   reactivate, close), rent requests, system health (uptime, errors,
   performance, settings, integrations), consent request flow, venue setup
   for an organiser. No organiser sales, buyers or revenue without consent.
8. Gate operations: validation screen, steward privacy (name and seat only),
   entries per gate in real time, printed manifest fallback, offline scan
   sync (scans recorded offline sync back with their original scan time,
   first scan wins).
9. Rent a Workspace confidentiality: a new person opening the Rent a
   Workspace page must NOT see any workspaces already using the system.
   The existing workspaces list is removed from that page completely, no
   workspace names, logos or details shown to a visitor. The page shows
   only the application form. The Platform Owner's own Workspaces panel
   inside the owner portal stays, that is the owner's admin view.

## 7. Design rules (from the approved prototype)

- Liberia deep blue main, red accent, white backgrounds.
- Light mode is the primary mode: the system opens in light mode, clean
  white surfaces with the same blue and red accents, fully polished on
  every screen. Dark mode (the blue look) is secondary, reached only
  through the icon only sun and moon toggle at the top right of the navbar.
  Exception: the splash opens dark, dark navy with white lettering, just
  as it was. When the hub opens, it opens in light mode. So the splash is
  dark, everything after it is light by default.
- Ticket delivery: when a person buys a ticket, the ticket goes to their
  email and also sits in their wallet in My Tickets. Every real ticket has
  a Download button and the download comes as a PDF, unique and tailored
  to them, their name, seat, gate and QR code, so they can show it at the
  gate with no data. The PDF carries the official layout, the Ministry
  header with the seal, the fixture with the county flags, and the signed
  single-use QR code (TicketPdf, pure PHP, no library).
- Guest wallet: a buyer does not log in, they just buy. The ticket is tied
  to the phone number and email from the short checkout form. After
  purchase the ticket appears in My Tickets on that same device at once,
  and it is also sent to their email and by SMS. On another phone or after
  clearing the browser, Find my tickets sits at the very top of My Tickets,
  visible even when the wallet is empty, with a choice of phone number or
  email right there: the buyer picks one, enters it, gets a one time code
  by WhatsApp or by email, and the code loads the tickets into the wallet. No
  password, no account. The phone number or the email is the key to the
  wallet. Codes live in `phone_codes` (`src/Lib/PhoneCodes.php`) and
  `email_codes` (`src/Lib/EmailCodes.php`): 6 digits, 60 second expiry,
  one use only, stored as an HMAC with the server secret, at most 3 per
  phone or email per hour, 5 wrong guesses cancels the code.
- Season pass QR: a season pass for the whole league or tournament is a
  different ticket kind from a single game ticket. A single game ticket QR
  is used once and then it is dead. A season pass QR stays valid for the
  whole league, about a month for the County Meet, and it admits once per
  game: the gate records one admission for each game in `pass_admissions`
  (unique on pass and game), so the same pass works at every game, but a
  second scan at the same game is rejected as already used for that game.
  The pass expires at the end of the league, not after one use: the end
  comes from the league end date, or the last game in the league when no
  end date is set. The gate picks today's game first, then scans the pass.
  The pass card in My Tickets shows the league name, its end date, and how
  many games it has been used for.
- Hub buttons: increase the Buy Tickets button, and remove all the
  descriptions under the hub buttons. Each hub button carries only its
  icon and its label: Home, Events, Buy Tickets, My Ticket, nothing else
  under them. All four hub buttons are the same size as each other, equal
  to the size of the Home and Events buttons. The blue Buy Tickets button
  on the game cards stays blue. This supersedes the earlier hub tile
  description rule. The Buy Tickets hub tile stays blue background with
  white text (class "tile tile-buy").
- Gold OFFICIAL seal: a unique gold seal sits on the ticket at the spot
  where the SAMPLE pill sits, with the word OFFICIAL written inside the
  seal, so the seal itself shows the ticket is official and very unique.
  The seal appears on the official issued ticket and in the downloaded
  PDF. The sample ticket keeps its plain SAMPLE pill and does not carry
  the gold seal. The seal carries a security feature inside it that locks
  it to the ticket: the seal is generated fresh for each ticket, never a
  static image, and inside the seal, under OFFICIAL, it carries a short
  unique seal code taken from that ticket's own signed token, so the seal
  code and the QR code belong to the same ticket and match each other.
  Gate validation checks the seal code against the QR code and the ticket
  record; a seal copied onto another ticket does not match and fails.
- Ticket card: one clean ordered layout for the sample ticket and the
  real ticket, everything sitting well, only the essential details with
  short labels, no long wording, no paragraphs: event, teams, date,
  time, venue, gate, section, row, seat, price, QR code, ticket ID,
  buyer name. The header carries the organising workspace with its
  official seal at the top (Ministry of Youth and Sports Liberia, round
  seal badge). The fixture is designed, not plain text: the county flag
  badge beside each team name, well positioned and aligned, the same
  flags as the fixture cards (Layout::flagBadge).
- The toggle is an icon only, no text. Sun switches to light mode, moon
  switches to dark mode, tapping swaps the icon.
- Gate numbers are big and bold on the same line as the word Gate, with the
  word Gate and the number in different colours. Seat counts, row labels
  and the per seat amount are small so everything fits neatly.
- Seat colours: green available, red selected, grey sold, in the legend and
  on the map, in light and dark mode.
- Small icons beside venue, amount, date and time on fixture cards.
  Every button shows a clear press response. Hover tooltips on every
  control (long press on a phone).
- Admin views are icon first, short labels, full detail one tap away.
- Navbar shows the GIIN Tickets platform logo beside the current workspace
  logo. The Ministry seal is shown as a round badge. Clicking either logo,
  on any screen, light or dark, goes back to the start: the splash plays
  again, then the hub opens.
- Mobile first: the page fits the phone width exactly, no horizontal
  overflow anywhere, only vertical scrolling.
- Splash screen: only the logo of the system and the name of the system,
  GIIN Ticketing System. The logo animates first, then the name flies in
  letter by letter with an animated outline. No other text, no tagline,
  no partnership line, no distractions.
- No em dashes or en dashes anywhere in user facing copy or docs.

## 8. Security

- Prepared statements everywhere, no string built SQL with user input.
- CSRF tokens on every state changing form.
- Argon2id password hashing, secure session cookies (HttpOnly, SameSite
  Lax, Secure when HTTPS is on), session regeneration on sign in.
- Secrets only in `config.php`, which lives outside the web root and is
  never committed. `.gitignore` covers it, `storage/` and `uploads/`.
- QR codes carry a signed token, not a plain readable ID. The token is
  "GTS1:<base64url JSON>:<HMAC>", HMAC SHA256 over the base64url part
  with the server secret, which never appears in any page or client code.
  The JSON binds ticket ID, ticket code, event, seat, gate, row, seat
  number, holder, a buyer fingerprint (HMAC of the buyer email, never the
  raw email) and issue time. Gate validation checks the HMAC, then checks
  every bound field against the ticket row and the order's buyer email,
  plus the signature stored on the row. A token moved onto another ticket
  does not match and fails. Season passes use the same token shape with
  kind "pass", pass ID, pass code, league, buyer fingerprint and issue
  time. One scan only, first scan wins, later scans are rejected with the
  first scan time and gate. The ticket view shows a rotating 6 character
  code that changes every minute, so a screenshot of the ticket goes
  stale. The offline gate manifest is signed with Ed25519 (sodium):
  tools/install.php generates the keypair once and writes it into
  config.php as manifest_private_key and manifest_public_key. The private
  key signs on the server and never leaves it; the manifest carries the
  public key, and verification requires the manifest public key to match
  the server's, then verifies the detached signature. Scans recorded
  offline sync back through gate.php ("Sync offline scans") or
  Tickets::syncOfflineScans: each scan carries its original scan time,
  a valid ticket is marked used with that original time, and a ticket
  already used is reported, not admitted again. Honest limit: a QR image
  can always be copied as a picture, so the protection is server side,
  not in the image.
- Uniqueness guarantee: two people must never be able to book the same
  ticket or hold the same seat number. Enforced in the database, not only
  in code: seats are unique on (gate_id, row_label, seat_number), tickets
  are unique on (game_id, seat_id), holds are unique on (game_id,
  seat_id), ticket codes and order codes are unique. Holds and checkout
  run inside transactions that lock the seat rows (SELECT ... FOR UPDATE
  on MySQL; SQLite serialises writers in its write transaction), so two
  simultaneous bookings for the same seat cannot both succeed, and the
  second buyer gets a clear message with the nearest free seats in the
  same gate (Seats::nearestFree, same row first). Gate scans also only
  mark a ticket used when it is still valid, so two stewards scanning the
  same ticket at the same moment admit it once. A seat is held the moment
  a buyer picks it, disappears from availability once sold, and a reserved
  ticket (payment pending) also blocks the seat.
- County flags are the real flags, shipped with the system: all 15 Liberian counties (Bomi, Bong, Gbarpolu, Grand Bassa, Grand Cape Mount, Grand Gedeh, Grand Kru, Lofa, Margibi, Maryland, Montserrado, Nimba, Rivercess, River Gee, Sinoe) plus the Sierra Leone national flag for international matches. The images are the Wikimedia Commons renders, stored under public/assets/img/flags/ as PNG files named from the county code, and the flags table seeds all 16 with their image paths, so every fixture card, ticket, ticket email and ticket PDF shows the actual flag. Staff can still replace any flag in the fixture manager (County flags card): JPG, PNG, GIF or WebP under 500 KB, one image per county, stored under public/assets/img/flags/ with the filename from the county code only; removing an upload falls back to the colour badge with the county code.
- Revenue in two currencies, and a Refunds tab: every money figure on the staff portal shows in Liberian dollars and in US dollars. The US$ figure is the L$ amount divided by the workspace rate usd_rate_ld (Liberian dollars per US$1), seeded at 164.51, the Central Bank of Liberia reference rate on 2 December 2026, and changeable by the Super Admin in Settings; every US$ figure on screen names the rate it was computed with. The Money view shows total revenue, refunds approved and net revenue (gross minus approved refunds) in both currencies, plus revenue by payment method and the reconciliation list in both currencies. The Refunds tab sits beside Money in the staff portal (Super Admin and Finance Monitor) and lists every refund request with its amount in both currencies and Approve and Reject buttons; deciding a refund returns to the view it was made from. The buyer refund request itself is unchanged (Tickets::requestRefund, inside the refund window only).
- Official ticket marking: a real ticket carries a literal OFFICIAL TICKET
  pill under the header, next to the gold OFFICIAL seal. The sample ticket
  keeps its plain SAMPLE pill and carries neither.
- Ticket email: Mailer::send takes attachments; the ticket email attaches
  one PDF per ticket (GIIN-Ticket-<ticket_code>.pdf), so the buyer has the
  offline ticket in their inbox as well as in My Tickets. In test mode
  each attachment is saved under storage/outbox/ and noted in the .eml
  file; in SMTP mode the mail is multipart/mixed with base64 parts.
- Every staff action is written to the audit log with user, action,
  entity and IP.
- Output escaping on every value that came from a user or a file.
- Uploaded fixture files are checked by content, stored outside the web
  root, and parsed read only. No executable uploads.

## 9. Deployment (ServerByt cPanel)

- Deployment owner: Elena does the deployment, she holds all the ServerByt
  credentials. Rocky works with her on it. Suku does not sign in to the
  panel. Credentials never go in the shared folder.
- `DEPLOY.md` is written for Elena: subdomain or folder, database and
  database user, file upload, config values, installer run, smoke check,
  and the handover to the Ministry.
- GitHub repo: Suku asked for a repo in the GIIN org (same as GiinForm)
  kept updated alongside the control panel, so every update goes to both.
  The repo is created and pushed only by Rocky on Suku's word; nothing in
  this build pushes or deploys on its own.

## 10. What is still needed from elsewhere

- Orange Money API credentials (merchant account, API user, API key,
  environment) and MTN Mobile Money credentials (subscription key,
  API user, API key, environment), from the Ministry accounts.
- SMTP details (host, port, username, password, from address) for ticket
  email, or a Resend API key.
- SMS provider details for match day reminders and ticket resend.
- The Ministry official seating plan (exact per gate seat counts and
  numbering) to replace the working layout.
- ServerByt panel access at deploy time, held by Elena.

## 11. Verification plan

- `php -l` on every PHP file.
- `tests/smoke.php` runs the full journey against SQLite: install, seed,
  splash and hub render, gate picking, seat selection, hold, checkout,
  ticket issue, QR sign and verify, gate validation once then already
  used, league creation, fixture import of CSV and docx samples, Generate,
  publish and buyer visibility.
- `php -S localhost:8000 -t public` serves the app for a browser check.
- A deploy checklist lives in `DEPLOY.md` and is ticked by Elena and Rocky
  together, never assumed.
