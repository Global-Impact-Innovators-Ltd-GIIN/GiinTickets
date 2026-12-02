<?php
// GIIN Ticketing System - seed data.
// SKD Sports Complex, 19 gates, 22,000 seats, five leagues, County Meet
// games and one hidden international match. Demo staff accounts are only
// created when $demo is true (smoke tests); a real install creates its own
// platform owner through tools/install.php. No em dashes or en dashes.

namespace GTS\Lib;

class Seed
{
    public static function run(\PDO $pdo, string $driver, bool $demo = false): array
    {
        $now = Database::now();
        $db = Database::class;

        // Workspaces.
        $db::run(
            "INSERT INTO workspaces (name, slug, logo_path, plan, status, contact_name, contact_email, contact_phone, created_at) VALUES (?, 'ministry-youth-sports', 'assets/img/ministry-logo.jpg', 'ministry', 'active', 'Ministry of Youth and Sports', 'info@moys.gov.lr', '', ?)",
            ['Ministry of Youth and Sports Liberia', $now]
        );
        $ministryId = (int) $db::lastInsertId();
        $db::run(
            "INSERT INTO workspaces (name, slug, logo_path, plan, status, contact_name, contact_email, contact_phone, created_at) VALUES (?, 'monrovia-live-concerts', NULL, 'standard', 'active', 'Monrovia Live Concerts', 'hello@example.com', '', ?)",
            ['Monrovia Live Concerts (sample workspace)', $now]
        );
        $sampleId = (int) $db::lastInsertId();

        // Venue: SKD Sports Complex.
        $db::run(
            "INSERT INTO venues (workspace_id, name, city, capacity, layout_note, created_at) VALUES (?, 'SKD Sports Complex', 'Paynesville, Monrovia', 22000, ?, ?)",
            [$ministryId, 'Working layout, 22,000 seats, 19 gates. Pending the Ministry official seating plan.', $now]
        );
        $venueId = (int) $db::lastInsertId();

        // Sections.
        $sections = [];
        foreach ([
            ['VIP Stand', 'north', 1],
            ['Main Grandstand', 'north', 2],
            ['Popular Stand', 'east', 3],
            ['Around the Field', 'south', 4],
        ] as $s) {
            $db::run(
                "INSERT INTO sections (venue_id, name, side, sort) VALUES (?, ?, ?, ?)",
                [$venueId, $s[0], $s[1], $s[2]]
            );
            $sections[$s[0]] = (int) $db::lastInsertId();
        }

        // Gates and seats.
        $gateIds = [];
        $seatRows = [];
        foreach (Schema::skdGates() as $g) {
            $rows = Schema::rowsForGate($g['seats']);
            $db::run(
                "INSERT INTO gates (venue_id, section_id, gate_number, label, side, seat_count, rows_json) VALUES (?, ?, ?, ?, ?, ?, ?)",
                [$venueId, $sections[$g['section']], $g['gate'], 'Gate ' . $g['gate'], $g['side'], $g['seats'], json_encode(array_keys($rows))]
            );
            $gateId = (int) $db::lastInsertId();
            $gateIds[$g['gate']] = $gateId;
            foreach ($rows as $rowLabel => $count) {
                for ($n = 1; $n <= $count; $n++) {
                    $accessible = ($rowLabel === 'A' && $n <= 10) ? 1 : 0;
                    $seatRows[] = [$gateId, $sections[$g['section']], $rowLabel, $n, $accessible];
                }
            }
        }
        foreach (array_chunk($seatRows, 1000) as $chunk) {
            $placeholders = [];
            $params = [];
            foreach ($chunk as $r) {
                $placeholders[] = '(?, ?, ?, ?, ?)';
                array_push($params, ...$r);
            }
            $db::run(
                'INSERT INTO seats (gate_id, section_id, row_label, seat_number, `accessible`) VALUES ' . implode(',', $placeholders),
                $params
            );
        }
        $seatCount = count($seatRows);

        // Leagues.
        $leagues = [];
        foreach ([
            ['National County Sports Meet', '2026/27', 'published', '2026-12-05', '2027-01-04'],
            ['First Division', '2026/27', 'hidden', null, null],
            ['Second Division', '2026/27', 'hidden', null, null],
            ['Third Division', '2026/27', 'hidden', null, null],
            ['International Matches', '2026/27', 'hidden', null, null],
        ] as $l) {
            $db::run(
                "INSERT INTO leagues (workspace_id, name, season, status, starts_at, ends_at, created_at) VALUES (?, ?, ?, ?, ?, ?, ?)",
                [$ministryId, $l[0], $l[1], $l[2], $l[3], $l[4], $now]
            );
            $leagues[$l[0]] = (int) $db::lastInsertId();
        }

        // Games: County Meet (published) and one hidden international match.
        // The seeded fixtures are the football fixtures of the Meet: the
        // 16:00 kickoff is the football slot. Kickball fixtures arrive
        // through fixture import, which reads the sport from the file.
        $games = [
            ['National County Sports Meet', 'Montserrado', 'MON', 'Nimba', 'NIM', '2026-12-05 16:00:00', 'Group stage', 'published', 1.0, 'football'],
            ['National County Sports Meet', 'Grand Bassa', 'GBA', 'Margibi', 'MAR', '2026-12-06 16:00:00', 'Group stage', 'published', 1.0, 'football'],
            ['National County Sports Meet', 'Rivercess', 'RIV', 'Sinoe', 'SIN', '2026-12-07 16:00:00', 'Group stage', 'published', 1.0, 'football'],
            ['National County Sports Meet', 'Lofa', 'LOF', 'Grand Gedeh', 'GGE', '2026-12-08 16:00:00', 'Group stage', 'published', 1.0, 'football'],
            ['National County Sports Meet', 'Montserrado', 'MON', 'Grand Bassa', 'GBA', '2026-12-12 16:00:00', 'Quarterfinal', 'published', 1.5, 'football'],
            ['National County Sports Meet', 'Montserrado', 'MON', 'Lofa', 'LOF', '2026-12-19 16:00:00', 'Semifinal', 'published', 2.0, 'football'],
            ['National County Sports Meet', 'Montserrado', 'MON', 'Nimba', 'NIM', '2026-12-27 16:00:00', 'Final', 'published', 3.0, 'football'],
            ['International Matches', 'Liberia', 'LIB', 'Sierra Leone', 'SLE', '2026-12-20 16:00:00', 'Friendly', 'hidden', 1.0, 'football'],
        ];
        $basePrices = ['Around the Field' => 500.00, 'Popular Stand' => 1000.00, 'Main Grandstand' => 1500.00, 'VIP Stand' => 2500.00];
        foreach ($games as $g) {
            $db::run(
                "INSERT INTO games (league_id, workspace_id, venue_id, home_team, away_team, home_flag, away_flag, starts_at, stage, sport, status, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                [$leagues[$g[0]], $ministryId, $venueId, $g[1], $g[3], $g[2], $g[4], $g[5], $g[6], $g[9], $g[7], $now]
            );
            $gameId = (int) $db::lastInsertId();
            foreach ($sections as $name => $sectionId) {
                $db::run(
                    "INSERT INTO game_sections (game_id, section_id, price, currency) VALUES (?, ?, ?, 'LD')",
                    [$gameId, $sectionId, round($basePrices[$name] * $g[8], 2)]
                );
            }
        }

        // Workspace settings (non secret config only).
        $settings = [
            [$ministryId, 'currency', 'LD'],
            [$ministryId, 'hold_minutes', '10'],
            [$ministryId, 'refund_hours_before_kickoff', '24'],
            [$ministryId, 'season_pass_price', '3500'],
            [$ministryId, 'resale_allowed', '1'],
            [$ministryId, 'transfer_allowed', '1'],
            [$ministryId, 'usd_rate_ld', '164.51'],
            // About text for the hub. This is the Ministry's own
            // description of the County Meet; other workspaces set
            // their own about_text, or none at all.
            [$ministryId, 'about_text', 'The Liberian National County Sports Meet is Liberia\'s premier annual inter-county sporting festival, inaugurated in 1956. Organised by the Ministry of Youth and Sports in partnership with the Ministry of Internal Affairs, it brings together teams from all 15 counties to promote national unity, peacebuilding, and reconciliation.'],
        ];
        foreach ($settings as $s) {
            $db::run("INSERT INTO settings (workspace_id, setting_key, setting_value) VALUES (?, ?, ?)", $s);
        }

        // Demo staff accounts, test only.
        if ($demo) {
            $pass = Auth::hashPassword('Test1234!');
            $demoUsers = [
                [null, 'Platform Owner (test)', 'platform@test.gts', $pass, 'platform_owner'],
                [$ministryId, 'Ministry Super Admin (test)', 'admin@ministry.test', $pass, 'super_admin'],
                [$ministryId, 'Ticket Monitor (test)', 'tickets@ministry.test', $pass, 'ticket_monitor'],
                [$ministryId, 'Finance Monitor (test)', 'finance@ministry.test', $pass, 'finance_monitor'],
                [$ministryId, 'Seat Monitor (test)', 'seats@ministry.test', $pass, 'seat_monitor'],
                [$ministryId, 'Gate Verifier (test)', 'gate@ministry.test', $pass, 'gate_verifier'],
            ];
            foreach ($demoUsers as $u) {
                $db::run(
                    "INSERT INTO users (workspace_id, name, email, password_hash, role, status, created_at) VALUES (?, ?, ?, ?, ?, 'active', ?)",
                    [$u[0], $u[1], $u[2], $u[3], $u[4], $now]
                );
            }
        }

        // County flags: the real flag of every Liberian county, plus the
        // Sierra Leone national flag for international matches. Images
        // are the Wikimedia Commons renders, shipped in
        // public/assets/img/flags, so every fixture card and ticket shows
        // the actual flag, not a colour badge. Staff can still replace
        // any flag in the fixture manager.
        $flags = [
            ['BOM', 'Bomi', 'assets/img/flags/bom.png'],
            ['BON', 'Bong', 'assets/img/flags/bon.png'],
            ['GBP', 'Gbarpolu', 'assets/img/flags/gbp.png'],
            ['GBA', 'Grand Bassa', 'assets/img/flags/gba.png'],
            ['GCM', 'Grand Cape Mount', 'assets/img/flags/gcm.png'],
            ['GGD', 'Grand Gedeh', 'assets/img/flags/ggd.png'],
            ['GKR', 'Grand Kru', 'assets/img/flags/gkr.png'],
            ['LOF', 'Lofa', 'assets/img/flags/lof.png'],
            ['MAR', 'Margibi', 'assets/img/flags/mar.png'],
            ['MYL', 'Maryland', 'assets/img/flags/myl.png'],
            ['MON', 'Montserrado', 'assets/img/flags/mon.png'],
            ['NIM', 'Nimba', 'assets/img/flags/nim.png'],
            ['RIV', 'Rivercess', 'assets/img/flags/riv.png'],
            ['RGE', 'River Gee', 'assets/img/flags/rge.png'],
            ['SIN', 'Sinoe', 'assets/img/flags/sin.png'],
            ['SLE', 'Sierra Leone', 'assets/img/flags/sle.png'],
        ];
        foreach ($flags as $f) {
            $db::run(
                "INSERT INTO flags (code, name, image_path, created_at) VALUES (?, ?, ?, ?)",
                [$f[0], $f[1], $f[2], $now]
            );
        }

        return [
            'ministry_workspace_id' => $ministryId,
            'sample_workspace_id' => $sampleId,
            'venue_id' => $venueId,
            'sections' => $sections,
            'gates' => $gateIds,
            'seats' => $seatCount,
            'leagues' => $leagues,
        ];
    }
}
