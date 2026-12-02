# DEPLOY.md: GIIN Tickets deployment guide for Elena

This guide is written for Elena. Elena holds the ServerByt credentials
and does the deploy together with Rocky. Suku does not sign in to the
panel. Credentials never go in the shared folder, never in the repo,
and never in chat. Anything secret lives only in `config/config.php`
on the server, which is outside the web root and is never committed.

## What is being deployed

GIIN Tickets (GIIN Ticketing System, GTS), plain PHP 8.1 with MySQL,
no framework, no Composer, no long running process. The buyer hub,
staff portal, platform portal, gate validation page and provider
webhooks all live in `public/`, which is the web root.

## Step 1: Create the subdomains

1. Sign in to the ServerByt cPanel.
2. Create the subdomain for the tickets system: `gts.giin.co.rw`.
   Note the document root. On cPanel this is usually
   `public_html/gts` or similar. That folder is the web root: only
   the contents of `public/` go there, nothing else.
3. Create a second subdomain for the Platform Owner entry point:
   `console.gts.giin.co.rw`, pointing at the SAME document root as
   `gts.giin.co.rw`. The console door (`console.php`) lives in the
   same `public/` folder; the subdomain only changes the address the
   Platform Owner uses to reach it. Do not give it a separate
   document root, or the two addresses serve different code.
4. Set the PHP version to 8.1 for both subdomains (cPanel, MultiPHP
   Manager). The code is plain PHP 8.1 and needs no extensions beyond
   the usual set: PDO MySQL, GD (for QR codes), sodium (for the Ed25519
   signed offline manifest; bundled with PHP 8.1), ZipArchive (for docx
   and xlsx fixture files), curl (for Mobile Money).

## Step 2: Create the MySQL database and user

1. In cPanel, open MySQL Databases.
2. Create a database. On this account the panel appends a suffix, so the live database is `giin_gts-313839fa63`, not `giin_gts`.
3. Create a database user (the panel creates a matching owner user for the database) with a long random
   password. Save the password in the password manager only, never in
   the shared folder.
4. Add the user to the database with ALL PRIVILEGES.
5. Write down the database name, username and password for Step 4.
   The database host is `sdb-i.hosting.stackcp.net`, not `localhost`, on this ServerByt account.

## Step 3: Upload the files

1. Upload the project files to the server, keeping this layout:
   - The contents of `public/` go into the document root from Step 1.
   - Everything else (`src/`, `config/`, `tools/`, `tests/`, `sql/`,
     `storage/`) goes one level above the document root, so it is
     outside the web root and cannot be reached from a browser.
   - The result looks like this (using `public_html/gts` as the
     document root):
     - `public_html/gts/index.php`, `gate.php`, `staff.php`,
       `staff-signin.php`, `console.php`, `platform.php`, `ticket.php`, `webhook.php`, `assets/`
     - `tickets-app/src/`, `tickets-app/config/`,
       `tickets-app/tools/`, `tickets-app/tests/`,
       `tickets-app/sql/`, `tickets-app/storage/`
   - If the folder layout above is not possible on the account, put
     the whole project in one folder above the web root and point the
     subdomain document root at its `public/` folder. Never put
     `config/` or `storage/` inside the web root.
2. Check the PHP version for the subdomain is 8.1 (cPanel, MultiPHP
   Manager). The code is plain PHP 8.1 and needs no extensions beyond
   the usual set: PDO MySQL, GD (for QR codes), sodium (for the Ed25519
   signed offline manifest; bundled with PHP 8.1), ZipArchive (for docx
   and xlsx fixture files), curl (for Mobile Money).
3. Make `storage/outbox/`, `storage/uploads/` and `storage/logs/`
   writable by the web server user.

## Step 4: Set the config values

1. Copy `config/config.example.php` to `config/config.php` on the
   server (outside the web root, never committed).
2. Fill in these values:
   - `db`: driver `mysql`, host `sdb-i.hosting.stackcp.net`, dbname `giin_gts-313839fa63` and user from
     Step 2, pass the database password from Step 2.
   - `base_url`: the live address, `https://gts.giin.co.rw`, no
     trailing slash.
   - `app_secret`: a long random string. Generate it once at install.
     Changing it later invalidates issued tickets, so do not change it
     after tickets are sold.
   - `manifest_private_key` and `manifest_public_key`: leave them empty.
     The installer generates the Ed25519 keypair and writes both values
     into `config/config.php` (the private key signs the offline manifest
     on the server and never leaves it). If the installer cannot write
     the file, it prints the two lines to paste in by hand. Do not change
     them after a match day, or downloaded manifests stop verifying.
   - `gate_code`: a short shared code for gate stewards who do not
     have a staff account, for example a 6 digit code for the match
     day. Leave it out if every steward signs in with a staff account.
     Change it per match day if the Ministry asks for that.
   - `install_token`: a long random one time token, used only if the
     installer ever has to run from the web. Leave it empty for a CLI
     install.
   - `mail`: leave mode `test` until the SMTP details in the
     "Still needed" section arrive.
   - `payments`: leave mode `test` until the MoMo keys in the
     "Still needed" section arrive.
   - `sms`: leave mode `test` until an SMS provider is chosen.
   - `whatsapp`: leave mode `test` until the Meta app, business number and approved template are set up (WhatsApp card in the console).
3. Double check that `config/config.php` is outside the web root and
   that `.gitignore` covers it. Try opening
   `https://gts.giin.co.rw/../config/config.php` in a browser: it
   must not load. (It must return a 404 or a 403, never the file.)

## Step 5: Run the installer

Run this from the server shell (cPanel Terminal, or SSH if the
account has it). Run it from the project folder, one level above the
web root:

```sh
php tools/install.php --email=owner@giin.co.rw --password='a-long-password-here'
```

- `--email` and `--password` create the platform owner account
  (Super Super Admin, GIIN). Use a GIIN owner email and a long
  password, and save both in the password manager only.
- Do NOT use `--demo` on the live install. Demo seeds test staff
  accounts that must never exist live.
- If the installer says the database already has workspaces, do not
  re-run it. Check whether a previous install already ran, and only
  re-run with `--force` if Rocky agrees, because `--force` drops the
  tables and reinstalls from scratch.
- The installer prints what it did: schema tables created, seed data
  (Ministry workspace, SKD venue, 22,000 seats, 19 gates, leagues),
  and the platform owner account.

## Step 6: Run the health check and the smoke test

```sh
php tools/check.php
php tests/smoke.php
```

- `tools/check.php` prints one line per check with PASS or FAIL and
  exits 0 only when all pass: config present, database reachable, all
  tables exist, seat uniqueness is zero, QR renders, mail test mode
  writes to the outbox, storage folders are writable. Fix any FAIL
  before going further.
- `tests/smoke.php` runs the full journey on its own temp SQLite file
  and never touches the live database. It must end with all steps
  PASS. If a step fails, stop and tell Rocky: do not hand over a
  system with a failing smoke test.
- Then open the live address in a browser and check by hand: the
  splash opens dark, the hub opens in light mode, the theme toggle
  switches to dark and back, and the buyer hub, staff sign in and gate
  page all load. Then check the three entry points: the buyer hub at
  `https://gts.giin.co.rw` shows no staff or console link; the staff
  sign in at `https://gts.giin.co.rw/staff-signin.php` offers only
  Organizer and Gate Verifier; the console door at
  `https://console.gts.giin.co.rw/console.php` signs the Platform
  Owner in and refuses an organizer or gate verifier account.

## Step 7: Hand over to the Ministry

1. Create the Ministry staff accounts in the staff portal
   (Super Admin, Ticket Monitor, Finance Monitor, Seat Monitor) or
   ask Rocky to create them. Give each person their own account and
   password, never a shared password.
2. Walk the Ministry through: creating a league, uploading a fixture
   file, Generate, publishing a league and a game, uploading county flag
   images in the fixture manager, and the gate page (sign in, pick a
   gate, pick today's game, scan a ticket, download the signed manifest,
   and sync offline scans back when the network returns). Season passes
   scan at the gate too, but only after today's game is picked, and a
   pass admits once per game. Buyers find their tickets in My Tickets
   with their phone number or email and a one time code by WhatsApp or email, no account needed.
3. Confirm the Ministry official seating plan. The system ships with
   the working layout (22,000 seats, 19 gates) pending the official
   plan. If the Ministry supplies different per gate counts, Rocky
   updates the venue manager before tickets go on sale.
4. Do not open ticket sales until the "Still needed" items below are
   decided: test mode means no real money moves and no real ticket
   email is sent.

## Credentials and keys still needed from elsewhere

Nothing below is a blocker for installing and testing. All of it is a
blocker for live payments and live email. Until these arrive, the
system runs in test mode, and that must be stated plainly to the
Ministry: no real money moves, no real ticket email is sent.

- MTN Mobile Money API keys, from the Ministry MTN account:
  subscription key, API user, API key, environment (sandbox or
  production). These fill `payments.mtn` in `config/config.php`.
- Orange Money API keys, from the Ministry Orange account: merchant
  key, API user, API key, environment (sandbox or production). These
  fill `payments.orange` in `config/config.php`.
- SMTP details for ticket email: host, port, username, password, from
  address (or a Resend API key). These fill `mail` in
  `config/config.php`. Until they arrive, mail stays in test mode and
  ticket email is written to `storage/outbox/` on the server.
- SMS provider details: provider name, API key, sender name. These
  fill `sms` in `config/config.php`. Until they arrive, SMS stays in
  test mode.
- WhatsApp details for the one time code: phone number ID, access token,
  template name, language. These fill `whatsapp` in `config/config.php`,
  or the WhatsApp card in the console. Until they arrive, codes stay in
  test mode and are only logged, never sent.
- Webhook URLs to give the providers once the live address is known:
  `https://gts.giin.co.rw/webhook.php?provider=mtn` and
  `https://gts.giin.co.rw/webhook.php?provider=orange`. The
  webhook verifies the provider signature against the configured keys
  and never marks an order paid on an unsigned call.

## If something goes wrong

- Installer fails on database: recheck the database name, username,
  password and host in `config/config.php` against Step 2, and check
  the user was added to the database with privileges.
- Health check FAIL on seat uniqueness: stop, tell Rocky. Do not open
  sales with duplicate seats.
- A page shows a blank screen: check `storage/logs/` on the server
  and the cPanel error log, then tell Rocky what the log says.
- Never edit files live in the panel to fix a bug. Tell Rocky, fix it
  in the repo, and deploy the fixed file the same way as Step 3, so
  the repo and the control panel stay in step. Every update goes to
  both the GitHub repo and the control panel.
