<?php
// GIIN Ticketing System - organiser tools used by the Super Admin view.
// Leagues, games, fixture import, venue manager and staff management.
// All actions are scoped to the staff member's workspace, use prepared
// statements through the Lib classes, need a CSRF token, and write an
// audit log entry. No em dashes or en dashes in this file.

namespace GTS\Pages;

use GTS\Lib\Analytics;
use GTS\Lib\Audit;
use GTS\Lib\Auth;
use GTS\Lib\Database;
use GTS\Lib\FixtureImport;
use GTS\Lib\Helpers;
use GTS\Lib\Layout;
use GTS\Lib\Schema;
use GTS\Lib\Seats;

class Organizer
{
    /** Handle Super Admin POST actions. Redirects after every action. */
    public static function handlePost(array $user, array $ws): void
    {
        if (!Helpers::isPost()) {
            return;
        }
        $action = Helpers::post('action');
        $wsId = (int) $ws['id'];
        $uid = (int) $user['id'];
        Helpers::requireCsrf();

        if ($action === 'league_create') {
            $name = Helpers::post('name');
            $season = Helpers::post('season', '2026/27');
            $starts = Helpers::post('starts_at');
            $ends = Helpers::post('ends_at');
            if ($name === '') {
                Helpers::flash('error', 'Enter a league name.');
            } else {
                Database::run(
                    "INSERT INTO leagues (workspace_id, name, season, status, starts_at, ends_at, created_at) VALUES (?, ?, ?, 'hidden', ?, ?, ?)",
                    [$wsId, $name, $season, $starts === '' ? null : $starts, $ends === '' ? null : $ends, Database::now()]
                );
                $id = (int) Database::lastInsertId();
                Audit::log($uid, $wsId, 'league_create', 'leagues', $id, 'League created: ' . $name);
                Helpers::flash('ok', 'League created. It is hidden until you publish it.');
            }
            Helpers::redirect('staff.php?view=leagues');
        }

        if ($action === 'league_edit') {
            $id = Helpers::postInt('league_id');
            $name = Helpers::post('name');
            $season = Helpers::post('season', '2026/27');
            $starts = Helpers::post('starts_at');
            $ends = Helpers::post('ends_at');
            $league = Database::fetch("SELECT * FROM leagues WHERE id = ? AND workspace_id = ?", [$id, $wsId]);
            if ($league === null || $name === '') {
                Helpers::flash('error', 'That league was not found, or the name is empty.');
            } else {
                Database::run(
                    "UPDATE leagues SET name = ?, season = ?, starts_at = ?, ends_at = ? WHERE id = ? AND workspace_id = ?",
                    [$name, $season, $starts === '' ? null : $starts, $ends === '' ? null : $ends, $id, $wsId]
                );
                Audit::log($uid, $wsId, 'league_edit', 'leagues', $id, 'League edited: ' . $name);
                Helpers::flash('ok', 'League updated.');
            }
            Helpers::redirect('staff.php?view=leagues');
        }

        if ($action === 'league_publish' || $action === 'league_hide') {
            $id = Helpers::postInt('league_id');
            $league = Database::fetch("SELECT * FROM leagues WHERE id = ? AND workspace_id = ?", [$id, $wsId]);
            if ($league === null) {
                Helpers::flash('error', 'That league was not found.');
            } else {
                $status = $action === 'league_publish' ? 'published' : 'hidden';
                Database::run("UPDATE leagues SET status = ? WHERE id = ? AND workspace_id = ?", [$status, $id, $wsId]);
                if ($status === 'published') {
                    Database::run("UPDATE games SET status = 'published' WHERE league_id = ? AND workspace_id = ?", [$id, $wsId]);
                    Audit::log($uid, $wsId, 'league_publish', 'leagues', $id, 'League published, its games were published too: ' . $league['name']);
                    Helpers::flash('ok', 'League published. Its games are now published too.');
                } else {
                    Audit::log($uid, $wsId, 'league_hide', 'leagues', $id, 'League hidden: ' . $league['name']);
                    Helpers::flash('ok', 'League hidden. Buyers can no longer see it.');
                }
            }
            Helpers::redirect('staff.php?view=leagues');
        }

        if ($action === 'flag_upload') {
            $code = strtoupper(trim(Helpers::post('flag_code', '')));
            $flag = Database::fetch("SELECT * FROM flags WHERE code = ? LIMIT 1", [$code]);
            $file = $_FILES['flag_image'] ?? null;
            if ($flag === null) {
                Helpers::flash('error', 'That county was not found. Pick one from the list.');
            } elseif ($file === null || empty($file['tmp_name']) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                Helpers::flash('error', 'Choose a flag image file first.');
            } else {
                $info = @getimagesize($file['tmp_name']);
                $allowed = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_GIF => 'gif', IMAGETYPE_WEBP => 'webp'];
                if ($info === false || !isset($allowed[$info[2]])) {
                    Helpers::flash('error', 'That is not a flag image. Upload a JPG, PNG, GIF or WebP file.');
                } elseif ((int) $file['size'] > 500 * 1024) {
                    Helpers::flash('error', 'The flag image is too large. Keep it under 500 KB.');
                } else {
                    $dir = GTS_ROOT . '/public/assets/img/flags';
                    if (!is_dir($dir)) {
                        mkdir($dir, 0770, true);
                    }
                    $path = 'assets/img/flags/' . strtolower($code) . '.' . $allowed[$info[2]];
                    $old = $flag['image_path'];
                    if (!empty($old) && $old !== $path) {
                        $oldFile = GTS_ROOT . '/public/' . ltrim($old, '/');
                        if (is_file($oldFile)) {
                            unlink($oldFile);
                        }
                    }
                    if (!move_uploaded_file($file['tmp_name'], GTS_ROOT . '/public/' . $path)) {
                        Helpers::flash('error', 'Could not save the flag image. Try again.');
                    } else {
                        Database::run("UPDATE flags SET image_path = ?, updated_at = ? WHERE id = ?", [$path, Database::now(), (int) $flag['id']]);
                        Audit::log($uid, $wsId, 'flag_upload', 'flags', (int) $flag['id'], 'Flag uploaded for ' . $flag['name'] . ' (' . $code . ').');
                        Helpers::flash('ok', 'Flag uploaded for ' . $flag['name'] . '. It now shows on fixture cards and tickets.');
                    }
                }
            }
            Helpers::redirect('staff.php?view=fixtures');
        }

        if ($action === 'flag_remove') {
            $code = strtoupper(trim(Helpers::post('flag_code', '')));
            $flag = Database::fetch("SELECT * FROM flags WHERE code = ? LIMIT 1", [$code]);
            if ($flag === null) {
                Helpers::flash('error', 'That county was not found.');
            } elseif (empty($flag['image_path'])) {
                Helpers::flash('error', 'There is no uploaded flag to remove for ' . $flag['name'] . '.');
            } else {
                $file = GTS_ROOT . '/public/' . ltrim((string) $flag['image_path'], '/');
                if (is_file($file)) {
                    unlink($file);
                }
                Database::run("UPDATE flags SET image_path = NULL, updated_at = ? WHERE id = ?", [Database::now(), (int) $flag['id']]);
                Audit::log($uid, $wsId, 'flag_remove', 'flags', (int) $flag['id'], 'Flag removed for ' . $flag['name'] . ' (' . $code . '), back to the colour badge.');
                Helpers::flash('ok', 'Flag removed for ' . $flag['name'] . '. The colour badge shows again.');
            }
            Helpers::redirect('staff.php?view=fixtures');
        }

        if ($action === 'game_create') {
            $leagueId = Helpers::postInt('league_id');
            $venueId = Helpers::postInt('venue_id');
            $home = Helpers::post('home_team');
            $away = Helpers::post('away_team');
            $starts = Helpers::post('starts_at');
            $stage = Helpers::post('stage', 'Group stage');
            $league = Database::fetch("SELECT * FROM leagues WHERE id = ? AND workspace_id = ?", [$leagueId, $wsId]);
            $venue = Database::fetch("SELECT * FROM venues WHERE id = ? AND workspace_id = ?", [$venueId, $wsId]);
            if ($league === null || $venue === null || $home === '' || $away === '' || $starts === '') {
                Helpers::flash('error', 'Fill in both teams, the venue, the league and the date and time.');
            } else {
                Database::run(
                    "INSERT INTO games (league_id, workspace_id, venue_id, home_team, away_team, starts_at, stage, status, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, 'hidden', ?)",
                    [$leagueId, $wsId, $venueId, $home, $away, $starts, $stage, Database::now()]
                );
                $gameId = (int) Database::lastInsertId();
                $sections = Database::fetchAll("SELECT * FROM sections WHERE venue_id = ? ORDER BY sort", [$venueId]);
                $prices = FixtureImport::defaultPrices();
                foreach ($sections as $s) {
                    Database::run(
                        "INSERT INTO game_sections (game_id, section_id, price, currency) VALUES (?, ?, ?, 'LD')",
                        [$gameId, (int) $s['id'], $prices[$s['name']] ?? 500.00]
                    );
                }
                Audit::log($uid, $wsId, 'game_create', 'games', $gameId, 'Game created: ' . $home . ' vs ' . $away . ' on ' . $starts);
                Helpers::flash('ok', 'Game created. It is hidden until you publish it.');
            }
            Helpers::redirect('staff.php?view=games');
        }

        if ($action === 'game_edit') {
            $id = Helpers::postInt('game_id');
            $home = Helpers::post('home_team');
            $away = Helpers::post('away_team');
            $starts = Helpers::post('starts_at');
            $stage = Helpers::post('stage', 'Group stage');
            $venueId = Helpers::postInt('venue_id');
            $game = Database::fetch("SELECT * FROM games WHERE id = ? AND workspace_id = ?", [$id, $wsId]);
            $venue = Database::fetch("SELECT * FROM venues WHERE id = ? AND workspace_id = ?", [$venueId, $wsId]);
            if ($game === null || $venue === null || $home === '' || $away === '' || $starts === '') {
                Helpers::flash('error', 'That game was not found, or a field is empty.');
            } else {
                Database::run(
                    "UPDATE games SET home_team = ?, away_team = ?, starts_at = ?, stage = ?, venue_id = ? WHERE id = ? AND workspace_id = ?",
                    [$home, $away, $starts, $stage, $venueId, $id, $wsId]
                );
                Audit::log($uid, $wsId, 'game_edit', 'games', $id, 'Game edited: ' . $home . ' vs ' . $away);
                Helpers::flash('ok', 'Game updated.');
            }
            Helpers::redirect('staff.php?view=games');
        }

        if ($action === 'game_photo') {
            $id = Helpers::postInt('game_id');
            $game = Database::fetch("SELECT * FROM games WHERE id = ? AND workspace_id = ?", [$id, $wsId]);
            $file = $_FILES['game_photo'] ?? null;
            if ($game === null) {
                Helpers::flash('error', 'That game was not found.');
            } elseif ($file === null || empty($file['tmp_name']) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                Helpers::flash('error', 'Choose a photo file first.');
            } else {
                $info = @getimagesize($file['tmp_name']);
                $allowed = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_GIF => 'gif', IMAGETYPE_WEBP => 'webp'];
                if ($info === false || !isset($allowed[$info[2]])) {
                    Helpers::flash('error', 'That is not a photo. Upload a JPG, PNG, GIF or WebP file.');
                } elseif ((int) $file['size'] > 2 * 1024 * 1024) {
                    Helpers::flash('error', 'The photo is too large. Keep it under 2 MB.');
                } else {
                    $dir = GTS_ROOT . '/public/assets/img/games';
                    if (!is_dir($dir)) {
                        mkdir($dir, 0770, true);
                    }
                    $path = 'assets/img/games/' . $id . '.' . $allowed[$info[2]];
                    $old = (string) ($game['photo_path'] ?? '');
                    if ($old !== '' && $old !== $path) {
                        $oldFile = GTS_ROOT . '/public/' . ltrim($old, '/');
                        if (is_file($oldFile)) {
                            unlink($oldFile);
                        }
                    }
                    if (!move_uploaded_file($file['tmp_name'], GTS_ROOT . '/public/' . $path)) {
                        Helpers::flash('error', 'Could not save the photo. Try again.');
                    } else {
                        Database::run("UPDATE games SET photo_path = ? WHERE id = ? AND workspace_id = ?", [$path, $id, $wsId]);
                        Audit::log($uid, $wsId, 'game_photo', 'games', $id, 'Photo uploaded for game ' . $game['home_team'] . ' vs ' . $game['away_team'] . '.');
                        Helpers::flash('ok', 'Photo uploaded. It now shows on the fixture card and in the buy flow.');
                    }
                }
            }
            Helpers::redirect('staff.php?view=games');
        }

        if ($action === 'game_photo_remove') {
            $id = Helpers::postInt('game_id');
            $game = Database::fetch("SELECT * FROM games WHERE id = ? AND workspace_id = ?", [$id, $wsId]);
            if ($game === null) {
                Helpers::flash('error', 'That game was not found.');
            } elseif (empty($game['photo_path'])) {
                Helpers::flash('error', 'There is no photo to remove for this game.');
            } else {
                $file = GTS_ROOT . '/public/' . ltrim((string) $game['photo_path'], '/');
                if (is_file($file)) {
                    unlink($file);
                }
                Database::run("UPDATE games SET photo_path = NULL WHERE id = ? AND workspace_id = ?", [$id, $wsId]);
                Audit::log($uid, $wsId, 'game_photo_remove', 'games', $id, 'Photo removed for game ' . $game['home_team'] . ' vs ' . $game['away_team'] . '.');
                Helpers::flash('ok', 'Photo removed for this game.');
            }
            Helpers::redirect('staff.php?view=games');
        }

        if ($action === 'game_publish' || $action === 'game_hide') {
            $id = Helpers::postInt('game_id');
            $game = Database::fetch("SELECT * FROM games WHERE id = ? AND workspace_id = ?", [$id, $wsId]);
            if ($game === null) {
                Helpers::flash('error', 'That game was not found.');
            } else {
                $status = $action === 'game_publish' ? 'published' : 'hidden';
                Database::run("UPDATE games SET status = ? WHERE id = ? AND workspace_id = ?", [$status, $id, $wsId]);
                Audit::log($uid, $wsId, $status === 'published' ? 'game_publish' : 'game_hide', 'games', $id, 'Game ' . $status . ': ' . $game['home_team'] . ' vs ' . $game['away_team']);
                Helpers::flash('ok', $status === 'published' ? 'Game published. Buyers can now see it.' : 'Game hidden. Buyers can no longer see it.');
            }
            Helpers::redirect('staff.php?view=games');
        }

        if ($action === 'game_prices') {
            $id = Helpers::postInt('game_id');
            $game = Database::fetch("SELECT * FROM games WHERE id = ? AND workspace_id = ?", [$id, $wsId]);
            if ($game === null) {
                Helpers::flash('error', 'That game was not found.');
            } else {
                $prices = $_POST['price'] ?? [];
                foreach ($prices as $sectionId => $price) {
                    Database::run(
                        "UPDATE game_sections SET price = ? WHERE game_id = ? AND section_id = ?",
                        [(float) $price, $id, (int) $sectionId]
                    );
                }
                Audit::log($uid, $wsId, 'game_prices', 'games', $id, 'Prices per section updated for game ' . $game['home_team'] . ' vs ' . $game['away_team']);
                Helpers::flash('ok', 'Prices per section updated.');
            }
            Helpers::redirect('staff.php?view=games');
        }

        if ($action === 'fixture_upload') {
            $leagueId = Helpers::postInt('league_id');
            $league = Database::fetch("SELECT * FROM leagues WHERE id = ? AND workspace_id = ?", [$leagueId, $wsId]);
            $file = $_FILES['fixture_file'] ?? null;
            if ($league === null) {
                Helpers::flash('error', 'Pick a league first.');
                Helpers::redirect('staff.php?view=fixtures');
            }
            if ($file === null || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                Helpers::flash('error', 'No file was uploaded. Pick a PDF, Word, Excel, CSV or text file.');
                Helpers::redirect('staff.php?view=fixtures');
            }
            $maxBytes = (int) ((gts_config('max_upload_mb') ?? 10) * 1024 * 1024);
            if ((int) $file['size'] > $maxBytes) {
                Helpers::flash('error', 'That file is too large. The limit is ' . (int) (gts_config('max_upload_mb') ?? 10) . ' MB.');
                Helpers::redirect('staff.php?view=fixtures');
            }
            $type = FixtureImport::detectType((string) $file['name']);
            if (!in_array($type, FixtureImport::allowedExtensions(), true)) {
                Helpers::flash('error', 'File type .' . $type . ' is not supported. Use PDF, Word, Excel, CSV or text.');
                Helpers::redirect('staff.php?view=fixtures');
            }
            $uploadDir = (string) (gts_config('upload_dir') ?? '');
            if ($uploadDir !== '' && !is_dir($uploadDir)) {
                mkdir($uploadDir, 0770, true);
            }
            $stored = $uploadDir . '/' . Helpers::code(12) . '.' . $type;
            if (!move_uploaded_file((string) $file['tmp_name'], $stored)) {
                Helpers::flash('error', 'The file could not be stored. Please try again.');
                Helpers::redirect('staff.php?view=fixtures');
            }
            try {
                $text = FixtureImport::extractText($stored, $type);
            } catch (\RuntimeException $e) {
                Helpers::flash('error', $e->getMessage());
                Helpers::redirect('staff.php?view=fixtures');
            }
            $parsed = FixtureImport::parseFixture($text);
            Database::run(
                "INSERT INTO fixture_imports (workspace_id, league_id, filename, file_type, raw_text, parsed_json, status, created_at) VALUES (?, ?, ?, ?, ?, ?, 'review', ?)",
                [$wsId, $leagueId, (string) $file['name'], $type, $text, json_encode($parsed), Database::now()]
            );
            $importId = (int) Database::lastInsertId();
            Audit::log($uid, $wsId, 'fixture_upload', 'fixture_imports', $importId, 'Fixture uploaded: ' . $file['name'] . ', ' . count($parsed['games']) . ' games read, ' . count($parsed['skipped']) . ' lines skipped.');
            Helpers::flash('ok', count($parsed['games']) . ' games read from the file. Review them below, then tap Generate.');
            Helpers::redirect('staff.php?view=fixtures&import_id=' . $importId);
        }

        if ($action === 'fixture_generate') {
            $importId = Helpers::postInt('import_id');
            $venueId = Helpers::postInt('venue_id');
            $row = Database::fetch("SELECT * FROM fixture_imports WHERE id = ? AND workspace_id = ?", [$importId, $wsId]);
            $venue = Database::fetch("SELECT * FROM venues WHERE id = ? AND workspace_id = ?", [$venueId, $wsId]);
            if ($row === null || $venue === null) {
                Helpers::flash('error', 'That import or venue was not found.');
                Helpers::redirect('staff.php?view=fixtures');
            }
            $parsed = json_decode((string) $row['parsed_json'], true);
            $games = is_array($parsed['games'] ?? null) ? $parsed['games'] : [];
            if ($games === []) {
                Helpers::flash('error', 'There are no games to generate from this file.');
                Helpers::redirect('staff.php?view=fixtures&import_id=' . $importId);
            }
            $ids = FixtureImport::generate($wsId, (int) $row['league_id'], $venueId, $games);
            Database::run("UPDATE fixture_imports SET status = 'generated' WHERE id = ?", [$importId]);
            Audit::log($uid, $wsId, 'fixture_generate', 'fixture_imports', $importId, 'Fixture generated: ' . count($ids) . ' hidden games created, sorted by date and time.');
            Helpers::flash('ok', count($ids) . ' game cards created. They are hidden until you publish them.');
            Helpers::redirect('staff.php?view=games');
        }

        if ($action === 'venue_create') {
            $name = Helpers::post('name');
            $city = Helpers::post('city', 'Monrovia');
            if ($name === '') {
                Helpers::flash('error', 'Enter a venue name.');
            } else {
                Database::run(
                    "INSERT INTO venues (workspace_id, name, city, capacity, layout_note, created_at) VALUES (?, ?, ?, 0, ?, ?)",
                    [$wsId, $name, $city, 'Working layout. Pending the Ministry official seating plan.', Database::now()]
                );
                $id = (int) Database::lastInsertId();
                Audit::log($uid, $wsId, 'venue_create', 'venues', $id, 'Venue created: ' . $name);
                Helpers::flash('ok', 'Venue created. Add sections and gates from the venue manager.');
            }
            Helpers::redirect('staff.php?view=venue');
        }

        if ($action === 'venue_note') {
            $venueId = Helpers::postInt('venue_id');
            $note = Helpers::post('layout_note');
            $venue = Database::fetch("SELECT * FROM venues WHERE id = ? AND workspace_id = ?", [$venueId, $wsId]);
            if ($venue === null) {
                Helpers::flash('error', 'That venue was not found.');
            } else {
                Database::run("UPDATE venues SET layout_note = ? WHERE id = ? AND workspace_id = ?", [$note, $venueId, $wsId]);
                Audit::log($uid, $wsId, 'venue_note', 'venues', $venueId, 'Venue layout note updated for ' . $venue['name']);
                Helpers::flash('ok', 'Layout note saved.');
            }
            Helpers::redirect('staff.php?view=venue');
        }

        if ($action === 'gate_save') {
            $gateId = Helpers::postInt('gate_id');
            $seatCount = Helpers::postInt('seat_count');
            $label = Helpers::post('label', '');
            $gate = Database::fetch(
                "SELECT g.* FROM gates g JOIN venues v ON v.id = g.venue_id WHERE g.id = ? AND v.workspace_id = ?",
                [$gateId, $wsId]
            );
            if ($gate === null || $seatCount < 0) {
                Helpers::flash('error', 'That gate was not found, or the seat count is not valid.');
                Helpers::redirect('staff.php?view=venue');
            }
            $sold = (int) Database::fetchColumn(
                "SELECT COUNT(*) FROM tickets WHERE gate_id = ? AND status IN ('valid','used')",
                [$gateId]
            );
            if ($sold > 0 && $seatCount !== (int) $gate['seat_count']) {
                Helpers::flash('error', 'This gate already has ' . $sold . ' sold tickets, so its seat count cannot change. Ask the Platform Owner for help.');
                Helpers::redirect('staff.php?view=venue');
            }
            Database::begin();
            try {
                Database::run("UPDATE gates SET seat_count = ?, label = ? WHERE id = ?", [$seatCount, $label === '' ? 'Gate ' . $gate['gate_number'] : $label, $gateId]);
                if ($seatCount !== (int) $gate['seat_count']) {
                    Database::run("DELETE FROM seats WHERE gate_id = ?", [$gateId]);
                    $rows = Schema::rowsForGate($seatCount);
                    $batch = [];
                    foreach ($rows as $rowLabel => $count) {
                        for ($n = 1; $n <= $count; $n++) {
                            $batch[] = [$gateId, (int) $gate['section_id'], $rowLabel, $n, ($rowLabel === 'A' && $n <= 10) ? 1 : 0];
                        }
                    }
                    foreach (array_chunk($batch, 1000) as $chunk) {
                        $placeholders = [];
                        $params = [];
                        foreach ($chunk as $r) {
                            $placeholders[] = '(?, ?, ?, ?, ?)';
                            array_push($params, ...$r);
                        }
                        Database::run('INSERT INTO seats (gate_id, section_id, row_label, seat_number, `accessible`) VALUES ' . implode(',', $placeholders), $params);
                    }
                }
                Database::commit();
            } catch (\Throwable $e) {
                Database::rollback();
                Helpers::flash('error', 'The gate could not be saved. Please try again.');
                Helpers::redirect('staff.php?view=venue');
            }
            $dupes = Seats::checkUniqueness((int) $gate['venue_id']);
            Audit::log($uid, $wsId, 'gate_save', 'gates', $gateId, 'Gate ' . $gate['gate_number'] . ' saved with ' . $seatCount . ' seats. Duplicate seat check: ' . $dupes . '.');
            Helpers::flash('ok', 'Gate saved. Duplicate seat check: ' . $dupes . ' duplicates (must be 0).');
            Helpers::redirect('staff.php?view=venue');
        }

        if ($action === 'staff_create') {
            $name = Helpers::post('name');
            $email = Helpers::post('email');
            $password = Helpers::post('password');
            $role = Helpers::post('role');
            $staffRoles = ['super_admin', 'ticket_monitor', 'finance_monitor', 'seat_monitor', 'gate_verifier'];
            if ($name === '' || !Helpers::validEmail($email) || strlen($password) < 8 || !in_array($role, $staffRoles, true)) {
                Helpers::flash('error', 'Fill in a name, a valid email, a password of at least 8 characters, and a role.');
            } else {
                $exists = Database::fetch("SELECT id FROM users WHERE email = ? LIMIT 1", [$email]);
                if ($exists !== null) {
                    Helpers::flash('error', 'That email is already in use by another staff account.');
                } else {
                    $id = Auth::createUser($wsId, $name, $email, $password, $role);
                    Audit::log($uid, $wsId, 'staff_create', 'users', $id, 'Staff account created: ' . $name . ' (' . Auth::ROLES[$role] . ')');
                    Helpers::flash('ok', 'Staff account created for ' . $name . '.');
                }
            }
            Helpers::redirect('staff.php?view=staff');
        }

        if ($action === 'staff_disable' || $action === 'staff_enable') {
            $id = Helpers::postInt('user_id');
            if ($id === $uid) {
                Helpers::flash('error', 'You cannot disable your own account.');
                Helpers::redirect('staff.php?view=staff');
            }
            $target = Database::fetch("SELECT * FROM users WHERE id = ? AND workspace_id = ?", [$id, $wsId]);
            if ($target === null) {
                Helpers::flash('error', 'That staff account was not found.');
            } else {
                $status = $action === 'staff_disable' ? 'disabled' : 'active';
                Database::run("UPDATE users SET status = ? WHERE id = ? AND workspace_id = ?", [$status, $id, $wsId]);
                Audit::log($uid, $wsId, $status === 'disabled' ? 'staff_disable' : 'staff_enable', 'users', $id, 'Staff account ' . $status . ': ' . $target['name']);
                Helpers::flash('ok', $target['name'] . ' is now ' . $status . '.');
            }
            Helpers::redirect('staff.php?view=staff');
        }
    }

    /** Leagues: create, edit, publish, hide. */
    public static function leaguesView(array $user, array $ws): string
    {
        $wsId = (int) $ws['id'];
        $leagues = Database::fetchAll("SELECT * FROM leagues WHERE workspace_id = ? ORDER BY starts_at IS NULL, starts_at, name", [$wsId]);
        $out = '<h1>' . Layout::icon('list') . ' Leagues</h1>';
        $out .= '<p class="muted">Publishing a league publishes its games too. Hidden leagues and games are never shown to buyers.</p>';
        $out .= '<div class="card"><h2>New league</h2><form class="form" method="post" action="staff.php?view=leagues">' . Helpers::csrfField()
            . '<input type="hidden" name="action" value="league_create">'
            . '<label for="lg-name">League name</label><input id="lg-name" name="name" type="text" required maxlength="200">'
            . '<label for="lg-season">Season</label><input id="lg-season" name="season" type="text" value="2026/27" maxlength="50">'
            . '<label for="lg-start">Starts</label><input id="lg-start" name="starts_at" type="date">'
            . '<label for="lg-end">Ends</label><input id="lg-end" name="ends_at" type="date">'
            . '<p><button class="btn" type="submit" data-tip="Create this league">Create league</button></p></form></div>';
        foreach ($leagues as $l) {
            $count = (int) Database::fetchColumn("SELECT COUNT(*) FROM games WHERE league_id = ?", [(int) $l['id']]);
            $out .= '<div class="card"><div class="kv"><b>' . Helpers::esc($l['name']) . '</b><span class="pill ' . ($l['status'] === 'published' ? 'pill-green' : 'pill-grey') . '">' . Helpers::esc($l['status']) . '</span></div>'
                . '<div class="kv"><span>Season</span><b>' . Helpers::esc($l['season']) . '</b></div>'
                . '<div class="kv"><span>Dates</span><b>' . Helpers::esc((string) ($l['starts_at'] ?? '')) . ' to ' . Helpers::esc((string) ($l['ends_at'] ?? '')) . '</b></div>'
                . '<div class="kv"><span>Games</span><b>' . $count . '</b></div>'
                . '<p><form method="post" action="staff.php?view=leagues" style="display:inline">' . Helpers::csrfField()
                . '<input type="hidden" name="action" value="' . ($l['status'] === 'published' ? 'league_hide' : 'league_publish') . '">'
                . '<input type="hidden" name="league_id" value="' . (int) $l['id'] . '">'
                . '<button class="btn btn-sm" type="submit" data-tip="' . ($l['status'] === 'published' ? 'Hide this league from buyers' : 'Publish this league and its games') . '">' . ($l['status'] === 'published' ? 'Hide' : 'Publish') . '</button></form> '
                . '<a class="btn btn-ghost btn-sm" href="staff.php?view=games&amp;league_id=' . (int) $l['id'] . '" data-tip="See the games in this league">Games</a></p>'
                . '<details class="fold"><summary>' . Layout::icon('settings') . ' Edit league</summary>'
                . '<form class="form" method="post" action="staff.php?view=leagues">' . Helpers::csrfField()
                . '<input type="hidden" name="action" value="league_edit"><input type="hidden" name="league_id" value="' . (int) $l['id'] . '">'
                . '<label>Name</label><input name="name" type="text" required maxlength="200" value="' . Helpers::esc($l['name']) . '">'
                . '<label>Season</label><input name="season" type="text" value="' . Helpers::esc($l['season']) . '" maxlength="50">'
                . '<label>Starts</label><input name="starts_at" type="date" value="' . Helpers::esc((string) ($l['starts_at'] ?? '')) . '">'
                . '<label>Ends</label><input name="ends_at" type="date" value="' . Helpers::esc((string) ($l['ends_at'] ?? '')) . '">'
                . '<p><button class="btn btn-sm" type="submit">Save changes</button></p></form></details></div>';
        }
        if ($leagues === []) {
            $out .= '<p class="muted">No leagues yet. Create the first one above.</p>';
        }
        return $out;
    }

    /** Games: create, edit, publish, hide, price per section. */
    public static function gamesView(array $user, array $ws): string
    {
        $wsId = (int) $ws['id'];
        $leagueFilter = Helpers::getInt('league_id');
        $leagues = Database::fetchAll("SELECT * FROM leagues WHERE workspace_id = ? ORDER BY name", [$wsId]);
        $venues = Database::fetchAll("SELECT * FROM venues WHERE workspace_id = ? ORDER BY name", [$wsId]);
        $params = [$wsId];
        $sql = "SELECT g.*, l.name AS league_name, v.name AS venue_name FROM games g JOIN leagues l ON l.id = g.league_id JOIN venues v ON v.id = g.venue_id WHERE g.workspace_id = ?";
        if ($leagueFilter > 0) {
            $sql .= " AND g.league_id = ?";
            $params[] = $leagueFilter;
        }
        $sql .= " ORDER BY g.starts_at";
        $games = Database::fetchAll($sql, $params);
        $out = '<h1>' . Layout::icon('calendar') . ' Games</h1>';
        $out .= '<p class="muted">Publish a game to show it to buyers.</p>';
        $out .= '<div class="card"><h2>New game</h2><form class="form" method="post" action="staff.php?view=games">' . Helpers::csrfField()
            . '<input type="hidden" name="action" value="game_create">'
            . '<label for="gm-league">League</label><select id="gm-league" name="league_id">';
        foreach ($leagues as $l) {
            $out .= '<option value="' . (int) $l['id'] . '"' . ($leagueFilter === (int) $l['id'] ? ' selected' : '') . '>' . Helpers::esc($l['name']) . ' (' . Helpers::esc($l['season']) . ')</option>';
        }
        $out .= '</select><label for="gm-venue">Venue</label><select id="gm-venue" name="venue_id">';
        foreach ($venues as $v) {
            $out .= '<option value="' . (int) $v['id'] . '">' . Helpers::esc($v['name']) . '</option>';
        }
        $out .= '</select><label for="gm-home">Home team</label><input id="gm-home" name="home_team" type="text" required maxlength="100">'
            . '<label for="gm-away">Away team</label><input id="gm-away" name="away_team" type="text" required maxlength="100">'
            . '<label for="gm-starts">Date and time</label><input id="gm-starts" name="starts_at" type="datetime-local" required>'
            . '<label for="gm-stage">Stage</label><select id="gm-stage" name="stage"><option>Group stage</option><option>Quarterfinal</option><option>Semifinal</option><option>Final</option><option>Friendly</option></select>'
            . '<p><button class="btn" type="submit" data-tip="Create this game, hidden until published">Create game</button></p></form></div>';
        foreach ($games as $g) {
            $sections = Database::fetchAll(
                "SELECT gs.*, s.name AS section_name FROM game_sections gs JOIN sections s ON s.id = gs.section_id WHERE gs.game_id = ? ORDER BY s.sort",
                [(int) $g['id']]
            );
            $out .= '<div class="card"><div class="kv"><b>' . Helpers::esc($g['home_team']) . ' vs ' . Helpers::esc($g['away_team']) . '</b><span class="pill ' . ($g['status'] === 'published' ? 'pill-green' : 'pill-grey') . '">' . Helpers::esc($g['status']) . '</span></div>'
                . '<div class="kv"><span>League</span><b>' . Helpers::esc($g['league_name']) . '</b></div>'
                . '<div class="kv"><span>When</span><b>' . Helpers::esc($g['starts_at']) . '</b></div>'
                . '<div class="kv"><span>Where</span><b>' . Helpers::esc($g['venue_name']) . '</b></div>'
                . '<div class="kv"><span>Stage</span><b>' . Helpers::esc($g['stage']) . '</b></div>'
                . '<p><form method="post" action="staff.php?view=games" style="display:inline">' . Helpers::csrfField()
                . '<input type="hidden" name="action" value="' . ($g['status'] === 'published' ? 'game_hide' : 'game_publish') . '">'
                . '<input type="hidden" name="game_id" value="' . (int) $g['id'] . '">'
                . '<button class="btn btn-sm" type="submit" data-tip="' . ($g['status'] === 'published' ? 'Hide this game from buyers' : 'Publish this game for buyers') . '">' . ($g['status'] === 'published' ? 'Hide' : 'Publish') . '</button></form></p>'
                . '<details class="fold"><summary>' . Layout::icon('money') . ' Price per section</summary>'
                . '<form class="form" method="post" action="staff.php?view=games">' . Helpers::csrfField()
                . '<input type="hidden" name="action" value="game_prices"><input type="hidden" name="game_id" value="' . (int) $g['id'] . '">';
            foreach ($sections as $s) {
                $out .= '<label>' . Helpers::esc($s['section_name']) . ' (L$ per seat)</label><input name="price[' . (int) $s['section_id'] . ']" type="number" step="0.01" min="0" value="' . Helpers::esc(number_format((float) $s['price'], 2, '.', '')) . '">';
            }
            $out .= '<p><button class="btn btn-sm" type="submit">Save prices</button></p></form></details>'
                . '<details class="fold"><summary>' . Layout::icon('settings') . ' Edit game</summary>'
                . '<form class="form" method="post" action="staff.php?view=games">' . Helpers::csrfField()
                . '<input type="hidden" name="action" value="game_edit"><input type="hidden" name="game_id" value="' . (int) $g['id'] . '">'
                . '<label>Home team</label><input name="home_team" type="text" required maxlength="100" value="' . Helpers::esc($g['home_team']) . '">'
                . '<label>Away team</label><input name="away_team" type="text" required maxlength="100" value="' . Helpers::esc($g['away_team']) . '">'
                . '<label>Date and time</label><input name="starts_at" type="datetime-local" required value="' . Helpers::esc(substr((string) $g['starts_at'], 0, 16)) . '">'
                . '<label>Stage</label><select name="stage">';
            foreach (['Group stage', 'Quarterfinal', 'Semifinal', 'Final', 'Friendly'] as $stage) {
                $out .= '<option' . ($g['stage'] === $stage ? ' selected' : '') . '>' . $stage . '</option>';
            }
            $out .= '</select><label>Venue</label><select name="venue_id">';
            foreach ($venues as $v) {
                $out .= '<option value="' . (int) $v['id'] . '"' . ((int) $g['venue_id'] === (int) $v['id'] ? ' selected' : '') . '>' . Helpers::esc($v['name']) . '</option>';
            }
            $out .= '</select><p><button class="btn btn-sm" type="submit">Save changes</button></p></form></details>'
                . '<details class="fold"><summary>' . Layout::icon('venue') . ' Game photo</summary>'
                . (!empty($g['photo_path']) ? '<img class="game-photo" src="' . Helpers::esc($g['photo_path']) . '" alt="Photo for ' . Helpers::esc($g['home_team']) . ' vs ' . Helpers::esc($g['away_team']) . '">' : '<p class="muted">No photo yet. The fixture card shows without one.</p>')
                . '<form class="form" method="post" action="staff.php?view=games" enctype="multipart/form-data">' . Helpers::csrfField()
                . '<input type="hidden" name="action" value="game_photo"><input type="hidden" name="game_id" value="' . (int) $g['id'] . '">'
                . '<label>Photo (JPG, PNG, GIF or WebP, under 2 MB)</label><input name="game_photo" type="file" required accept=".jpg,.jpeg,.png,.gif,.webp">'
                . '<p><button class="btn btn-sm" type="submit" data-tip="Upload this photo for the game">Upload photo</button></p></form>';
            if (!empty($g['photo_path'])) {
                $out .= '<form class="form" method="post" action="staff.php?view=games">' . Helpers::csrfField()
                    . '<input type="hidden" name="action" value="game_photo_remove"><input type="hidden" name="game_id" value="' . (int) $g['id'] . '">'
                    . '<p><button class="btn btn-sm btn-ghost" type="submit" data-tip="Remove the photo from this game">Remove photo</button></p></form>';
            }
            $out .= '</details></div>';
        }
        if ($games === []) {
            $out .= '<p class="muted">No games yet for this view. Create one above, or import a fixture.</p>';
        }
        return $out;
    }

    /** Fixture import: upload, review table, Generate. */
    public static function fixtureView(array $user, array $ws): string
    {
        $wsId = (int) $ws['id'];
        $leagues = Database::fetchAll("SELECT * FROM leagues WHERE workspace_id = ? ORDER BY name", [$wsId]);
        $venues = Database::fetchAll("SELECT * FROM venues WHERE workspace_id = ? ORDER BY name", [$wsId]);
        $importId = Helpers::getInt('import_id');
        $out = '<h1>' . Layout::icon('list') . ' Fixture import</h1>';
        $out .= '<p class="muted">Upload a fixture file. Review what was read, then tap Generate.</p>';
        $out .= '<div class="card"><h2>Upload a fixture</h2><form class="form" method="post" action="staff.php?view=fixtures" enctype="multipart/form-data">' . Helpers::csrfField()
            . '<input type="hidden" name="action" value="fixture_upload">'
            . '<label for="fx-league">League</label><select id="fx-league" name="league_id">';
        foreach ($leagues as $l) {
            $out .= '<option value="' . (int) $l['id'] . '">' . Helpers::esc($l['name']) . ' (' . Helpers::esc($l['season']) . ')</option>';
        }
        $out .= '</select><label for="fx-file">Fixture file (PDF, Word, Excel, CSV, text)</label><input id="fx-file" name="fixture_file" type="file" required accept=".pdf,.docx,.doc,.xlsx,.xls,.csv,.txt">'
            . '<p class="muted">Old .doc files must be saved as .docx in Word first.</p>'
            . '<p><button class="btn" type="submit" data-tip="Read the file and show what was found">Upload and read</button></p></form></div>';
        if ($importId > 0) {
            $row = Database::fetch("SELECT * FROM fixture_imports WHERE id = ? AND workspace_id = ?", [$importId, $wsId]);
            if ($row !== null) {
                $parsed = json_decode((string) $row['parsed_json'], true);
                $games = is_array($parsed['games'] ?? null) ? $parsed['games'] : [];
                $skipped = is_array($parsed['skipped'] ?? null) ? $parsed['skipped'] : [];
                $out .= '<div class="card"><h2>Review: ' . Helpers::esc($row['filename']) . '</h2>'
                    . '<p><span class="pill pill-green">' . count($games) . ' games read</span> <span class="pill pill-grey">' . count($skipped) . ' lines skipped</span> <span class="pill">' . Helpers::esc($row['status']) . '</span></p>';
                if ($games !== []) {
                    $out .= '<div class="table-wrap"><table class="data"><thead><tr><th>Date</th><th>Time</th><th>Home</th><th>Away</th><th>Stage</th><th>Venue</th></tr></thead><tbody>';
                    foreach ($games as $g) {
                        $out .= '<tr><td>' . Helpers::esc($g['date']) . '</td><td>' . Helpers::esc($g['time']) . '</td><td>' . Helpers::esc($g['home']) . '</td><td>' . Helpers::esc($g['away']) . '</td><td>' . Helpers::esc($g['stage']) . '</td><td>' . Helpers::esc($g['venue']) . '</td></tr>';
                    }
                    $out .= '</tbody></table></div>';
                    if ($row['status'] === 'review') {
                        $out .= '<form class="form" method="post" action="staff.php?view=fixtures">' . Helpers::csrfField()
                            . '<input type="hidden" name="action" value="fixture_generate"><input type="hidden" name="import_id" value="' . (int) $row['id'] . '">'
                            . '<label for="fx-venue">Venue for these games</label><select id="fx-venue" name="venue_id">';
                        foreach ($venues as $v) {
                            $out .= '<option value="' . (int) $v['id'] . '">' . Helpers::esc($v['name']) . '</option>';
                        }
                        $out .= '</select><p><button class="btn" type="submit" data-tip="Build hidden game cards from the reviewed games">Generate ' . count($games) . ' game cards</button></p></form>';
                    } else {
                        $out .= '<p class="muted">These games were already generated. They are hidden until you publish them.</p>';
                    }
                }
                if ($skipped !== []) {
                    $out .= '<h3>Lines that could not be read</h3><ul>';
                    foreach ($skipped as $line) {
                        $out .= '<li>' . Helpers::esc($line) . '</li>';
                    }
                    $out .= '</ul><p class="muted">A line needs two teams and a date, for example: Montserrado vs Nimba, 2026-12-05, 16:00, SKD Sports Complex.</p>';
                }
                $out .= '</div>';
            }
        }
        $imports = Database::fetchAll(
            "SELECT f.*, l.name AS league_name FROM fixture_imports f JOIN leagues l ON l.id = f.league_id WHERE f.workspace_id = ? ORDER BY f.id DESC LIMIT 20",
            [$wsId]
        );
        if ($imports !== []) {
            $out .= '<div class="card"><h2>Past imports</h2><div class="table-wrap"><table class="data"><thead><tr><th>File</th><th>League</th><th>Type</th><th>Status</th><th></th></tr></thead><tbody>';
            foreach ($imports as $imp) {
                $out .= '<tr><td>' . Helpers::esc($imp['filename']) . '</td><td>' . Helpers::esc($imp['league_name']) . '</td><td>' . Helpers::esc($imp['file_type']) . '</td><td>' . Helpers::esc($imp['status']) . '</td><td><a href="staff.php?view=fixtures&amp;import_id=' . (int) $imp['id'] . '">Review</a></td></tr>';
            }
            $out .= '</tbody></table></div></div>';
        }
        // County flags: the same flag shows on fixture cards and tickets.
        // Upload a flag image per county, or remove it to go back to the
        // colour badge with the county code.
        $flags = Database::fetchAll("SELECT * FROM flags ORDER BY name");
        $out .= '<div class="card"><h2>County flags</h2><p class="muted">Flags show beside the team name on fixture cards and tickets. JPG, PNG, GIF or WebP, under 500 KB.</p><div class="table-wrap"><table class="data"><thead><tr><th>Flag</th><th>County</th><th>Code</th><th>Upload</th><th></th></tr></thead><tbody>';
        foreach ($flags as $f) {
            $out .= '<tr><td>' . Layout::flagBadge((string) $f['code']) . '</td><td>' . Helpers::esc($f['name']) . '</td><td>' . Helpers::esc($f['code']) . '</td>'
                . '<td><form class="form" method="post" action="staff.php?view=fixtures" enctype="multipart/form-data">' . Helpers::csrfField()
                . '<input type="hidden" name="action" value="flag_upload">'
                . '<input type="hidden" name="flag_code" value="' . Helpers::esc($f['code']) . '">'
                . '<input type="file" name="flag_image" required accept=".jpg,.jpeg,.png,.gif,.webp"> '
                . '<button class="btn btn-sm" type="submit" data-tip="Upload this flag image">Upload</button></form></td>'
                . '<td>';
            if (!empty($f['image_path'])) {
                $out .= '<form class="form" method="post" action="staff.php?view=fixtures">' . Helpers::csrfField()
                    . '<input type="hidden" name="action" value="flag_remove">'
                    . '<input type="hidden" name="flag_code" value="' . Helpers::esc($f['code']) . '">'
                    . '<button class="btn btn-sm btn-ghost" type="submit" data-tip="Remove the uploaded flag and go back to the colour badge">Remove</button></form>';
            }
            $out .= '</td></tr>';
        }
        $out .= '</tbody></table></div></div>';
        return $out;
    }

    /** Venue manager: sections and gates, per gate seat counts. */
    public static function venueView(array $user, array $ws): string
    {
        $wsId = (int) $ws['id'];
        $venues = Database::fetchAll("SELECT * FROM venues WHERE workspace_id = ? ORDER BY name", [$wsId]);
        $out = '<h1>' . Layout::icon('venue') . ' Venue manager</h1>';
        $out .= '<p class="muted">Working layout, pending the Ministry official seating plan.</p>';
        $out .= '<div class="card"><h2>New venue</h2><form class="form" method="post" action="staff.php?view=venue">' . Helpers::csrfField()
            . '<input type="hidden" name="action" value="venue_create">'
            . '<label for="vn-name">Venue name</label><input id="vn-name" name="name" type="text" required maxlength="200">'
            . '<label for="vn-city">City</label><input id="vn-city" name="city" type="text" value="Monrovia" maxlength="100">'
            . '<p><button class="btn" type="submit">Create venue</button></p></form></div>';
        foreach ($venues as $v) {
            $venueId = (int) $v['id'];
            $dupes = Seats::checkUniqueness($venueId);
            $sections = Database::fetchAll("SELECT * FROM sections WHERE venue_id = ? ORDER BY sort", [$venueId]);
            $gates = Database::fetchAll(
                "SELECT g.*, s.name AS section_name FROM gates g JOIN sections s ON s.id = g.section_id WHERE g.venue_id = ? ORDER BY g.gate_number",
                [$venueId]
            );
            $total = (int) Database::fetchColumn("SELECT COALESCE(SUM(seat_count),0) FROM gates WHERE venue_id = ?", [$venueId]);
            $out .= '<div class="card"><h2>' . Helpers::esc($v['name']) . '</h2>'
                . '<div class="kv"><span>City</span><b>' . Helpers::esc($v['city']) . '</b></div>'
                . '<div class="kv"><span>Total seats (working layout)</span><b>' . number_format($total) . '</b></div>'
                . '<div class="kv"><span>Duplicate seat check</span><b>' . $dupes . ' duplicates (must be 0)</b></div>'
                . '<p class="muted">' . Helpers::esc((string) ($v['layout_note'] ?? '')) . '</p>'
                . '<form class="form" method="post" action="staff.php?view=venue">' . Helpers::csrfField()
                . '<input type="hidden" name="action" value="venue_note"><input type="hidden" name="venue_id" value="' . $venueId . '">'
                . '<label>Layout note</label><textarea name="layout_note" rows="2">' . Helpers::esc((string) ($v['layout_note'] ?? '')) . '</textarea>'
                . '<p><button class="btn btn-sm" type="submit">Save note</button></p></form>';
            $out .= '<h3>Sections</h3><div class="table-wrap"><table class="data"><thead><tr><th>Section</th><th>Side</th><th>Seats</th></tr></thead><tbody>';
            foreach ($sections as $s) {
                $count = (int) Database::fetchColumn("SELECT COALESCE(SUM(seat_count),0) FROM gates WHERE section_id = ?", [(int) $s['id']]);
                $out .= '<tr><td>' . Helpers::esc($s['name']) . '</td><td>' . Helpers::esc($s['side']) . '</td><td>' . number_format($count) . '</td></tr>';
            }
            $out .= '</tbody></table></div>';
            $out .= '<h3>Gates</h3><div class="table-wrap"><table class="data"><thead><tr><th>Gate</th><th>Section</th><th>Side</th><th>Seats</th><th></th></tr></thead><tbody>';
            foreach ($gates as $g) {
                $sold = (int) Database::fetchColumn("SELECT COUNT(*) FROM tickets WHERE gate_id = ? AND status IN ('valid','used')", [(int) $g['id']]);
                $out .= '<tr><td><span class="gatelab">Gate</span> <b class="gatenum" style="font-size:22px">' . (int) $g['gate_number'] . '</b></td>'
                    . '<td>' . Helpers::esc($g['section_name']) . '</td><td>' . Helpers::esc($g['side']) . '</td>'
                    . '<td>' . number_format((int) $g['seat_count']) . ($sold > 0 ? ' (' . $sold . ' sold)' : '') . '</td>'
                    . '<td><details class="fold"><summary>Edit</summary><form class="form" method="post" action="staff.php?view=venue">' . Helpers::csrfField()
                    . '<input type="hidden" name="action" value="gate_save"><input type="hidden" name="gate_id" value="' . (int) $g['id'] . '">'
                    . '<label>Label</label><input name="label" type="text" maxlength="100" value="' . Helpers::esc($g['label']) . '">'
                    . '<label>Seat count</label><input name="seat_count" type="number" min="0" value="' . (int) $g['seat_count'] . '">'
                    . '<p><button class="btn btn-sm" type="submit">Save gate</button></p></form></details></td></tr>';
            }
            $out .= '</tbody></table></div></div>';
        }
        if ($venues === []) {
            $out .= '<p class="muted">No venue yet. Create one above.</p>';
        }
        return $out;
    }

    /** Staff management: create accounts per role, list, disable. */
    public static function staffView(array $user, array $ws): string
    {
        $wsId = (int) $ws['id'];
        $staff = Database::fetchAll("SELECT * FROM users WHERE workspace_id = ? ORDER BY role, name", [$wsId]);
        $out = '<h1>' . Layout::icon('users') . ' Staff</h1>';
        $out .= '<p class="muted">Each role sees only its own view. Never share a password by email or chat.</p>';
        $out .= '<div class="card"><h2>New staff account</h2><form class="form" method="post" action="staff.php?view=staff">' . Helpers::csrfField()
            . '<input type="hidden" name="action" value="staff_create">'
            . '<label for="st-name">Full name</label><input id="st-name" name="name" type="text" required maxlength="200">'
            . '<label for="st-email">Email</label><input id="st-email" name="email" type="email" required maxlength="200">'
            . '<label for="st-pass">Password (at least 8 characters)</label><input id="st-pass" name="password" type="password" required minlength="8" autocomplete="new-password">'
            . '<label for="st-role">Role</label><select id="st-role" name="role">'
            . '<option value="ticket_monitor">Ticket Monitor</option>'
            . '<option value="finance_monitor">Finance Monitor</option>'
            . '<option value="seat_monitor">Seat Monitor</option>'
            . '<option value="gate_verifier">Gate Verifier</option>'
            . '<option value="super_admin">Ministry Super Admin</option>'
            . '</select><p><button class="btn" type="submit" data-tip="Create this staff account">Create account</button></p></form></div>';
        $out .= '<div class="card"><h2>Staff in this workspace</h2><div class="table-wrap"><table class="data"><thead><tr><th>Name</th><th>Email</th><th>Role</th><th>Status</th><th>Last sign in</th><th></th></tr></thead><tbody>';
        foreach ($staff as $s) {
            $out .= '<tr><td>' . Helpers::esc($s['name']) . '</td><td>' . Helpers::esc($s['email']) . '</td><td>' . Helpers::esc(Auth::ROLES[$s['role']] ?? $s['role']) . '</td><td>' . Helpers::esc($s['status']) . '</td><td>' . Helpers::esc((string) ($s['last_login_at'] ?? '')) . '</td><td>';
            if ((int) $s['id'] !== (int) $user['id']) {
                $out .= '<form method="post" action="staff.php?view=staff" style="display:inline">' . Helpers::csrfField()
                    . '<input type="hidden" name="action" value="' . ($s['status'] === 'active' ? 'staff_disable' : 'staff_enable') . '">'
                    . '<input type="hidden" name="user_id" value="' . (int) $s['id'] . '">'
                    . '<button class="btn btn-sm ' . ($s['status'] === 'active' ? 'btn-red' : '') . '" type="submit" data-tip="' . ($s['status'] === 'active' ? 'Disable this account so it cannot sign in' : 'Enable this account again') . '">' . ($s['status'] === 'active' ? 'Disable' : 'Enable') . '</button></form>';
            } else {
                $out .= '<span class="muted">You</span>';
            }
            $out .= '</td></tr>';
        }
        $out .= '</tbody></table></div></div>';
        return $out;
    }
}
