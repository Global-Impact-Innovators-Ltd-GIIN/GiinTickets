# GIIN Tickets (GIIN Ticketing System, GTS)

Ticket sales for the Ministry of Youth and Sports Liberia, built by
Global Impact Innovators Ltd (GIIN). The first venue is the SKD Sports
Complex in Paynesville, Monrovia: 22,000 seats across 19 gates. Buyers
pick a gate first, then their exact seats, pay by Mobile Money, card or
USSD, and get a signed QR ticket. Gate stewards admit each ticket once:
a second scan is refused and shows the first scan time and gate.

## Stack

Plain PHP 8.1, no framework, no Composer, no Node, no long running
process. MariaDB (MySQL) through PDO with prepared statements
everywhere. SQLite only for the local smoke test. QR codes are drawn
locally with the vendored phpqrcode library and GD. Fixture files
(PDF, Word, Excel, CSV, text) are read in pure PHP. Mail uses a small
built in SMTP client plus a test mode that writes to `storage/outbox/`
instead of sending.

## Theme (frozen)

Light mode is the primary mode: the system opens in light mode. Dark
mode, the blue look, is secondary and is reached only through the icon
only sun and moon toggle at the top right of the navbar. Exception: the
splash opens dark, dark navy with white lettering, just as it was. When
the hub opens, it opens in light mode. Do not change the theme again.

## Uniqueness

Two people can never book the same seat. The database enforces it:
seats are unique on gate, row and seat number; tickets are unique on
game and seat; holds are unique on game and seat. A seat is held the
moment a buyer picks it, it disappears from availability once sold, and
any double booking attempt is refused with a clear message. Every
ticket has its own unique ID and QR code.

## Run it locally

```sh
cp config/config.example.php config/config.php
# Edit config.php: set app_secret to a long random string.
# For local use, set db.driver to sqlite and db.path to a local file,
# for example storage/local.sqlite.
php tools/install.php --email=owner@example.com --password='change-me-now' --demo
php tools/check.php
php -S localhost:8000 -t public
```

Then open http://localhost:8000 in a browser. The demo flag seeds
test staff accounts (password `Test1234!` for each): platform@test.gts,
admin@ministry.test, tickets@ministry.test, finance@ministry.test and
seats@ministry.test. Never use `--demo` on a live install.

## Test it

```sh
php -l public/gate.php
php -l public/webhook.php
php -l tools/install.php
php -l tools/check.php
php -l tests/smoke.php
php tools/check.php
php tests/smoke.php
```

`tests/smoke.php` runs the full journey against its own temp SQLite
file and never touches a live database: install, seed, splash and hub
render, gate summary, seat hold, double booking refusal, checkout with
the test gateway, ticket issue, QR verify, rotating code check, gate
validation once then already used, rotating code gate entry, manifest
signature check, league creation, fixture import of CSV and docx
samples, Generate, publish and buyer visibility. It exits 0 only when
every step passes.

## Entry points

- Buyer hub: `public/index.php` (splash, hub, events, buy, checkout,
  My Tickets).
- Console sign in: `public/console.php` (Platform Owner only, the
  console entry point at console.gts.giin.co.rw, leads only to the
  platform portal).
- Staff sign in: `public/staff-signin.php` (Organizer or Gate Verifier
  pick first, then email and password, then the matching portal).
- Staff portal: `public/staff.php` (Ministry Super Admin and the three
  monitors).
- Platform Owner portal: `public/platform.php` (Super Super Admin,
  GIIN; takes no sign in itself, unsigned visitors go to console.php).
- Gate validation: `public/gate.php` (staff sign in or gate code; scan
  a QR payload, type a ticket code, or enter the ticket code plus the
  rotating code; signed offline manifest download and check).
- Public ticket view: `public/ticket.php` (by signed code).
- Provider callbacks: `public/webhook.php` (MTN and Orange, signature
  verified, test mode only until real keys arrive).

## Gate entry methods

A steward at the gate can admit a ticket three ways: scan the QR
payload, type the ticket code, or enter the ticket code plus the 6
character rotating code shown on the buyer ticket screen. The rotating
code changes every minute, so a screenshot of a ticket goes stale. All
three go through the same single use path: first scan wins, a later
attempt shows already used with the first scan time and gate. The
steward sees name and seat only, never buyer email or phone.

## Offline manifest

Before match day, download the signed manifest from the gate page
(CSV for reading, JSON for checking). The manifest is signed with an
HMAC, and the gate page offers a check: paste or upload the manifest
and it tells you whether it was produced by this system and not edited.
A tampered row fails the check. Print the manifest as the fallback for
a network outage at the gate, and enter the hand marked scans in the
system when the network returns.

## What is still needed before going live

- MTN Mobile Money API keys (subscription key, API user, API key,
  environment) and Orange Money API keys (merchant key, API user, API
  key, environment), from the Ministry accounts. Until they arrive,
  payments run in test mode only: no real money moves, and the system
  never claims a live payment works.
- SMTP details (host, port, username, password, from address) for
  ticket email, or a Resend API key. Until then mail stays in test
  mode and ticket email is written to `storage/outbox/`.
- SMS provider details for match day reminders and ticket resend.
- The Ministry official seating plan (exact per gate seat counts and
  numbering) to replace the working layout.
- ServerByt panel access at deploy time, held by Elena. See
  `DEPLOY.md`.
