<?php
// GIIN Ticketing System - staff portal pages.
// Sign in, role views for Ministry Super Admin and the three monitors,
// analytics, audit log and workspace settings. Every page checks the
// session role, every POST needs a CSRF token, every change writes an
// audit log entry, and all output is escaped. Light mode is the default.
// No em dashes or en dashes in this file.

namespace GTS\Pages;

use GTS\Lib\Analytics;
use GTS\Lib\Audit;
use GTS\Lib\Auth;
use GTS\Lib\Database;
use GTS\Lib\Helpers;
use GTS\Lib\Layout;
use GTS\Lib\Payments;
use GTS\Lib\Seats;
use GTS\Lib\Tickets;

class Staff
{
    // Organizer roles live in Auth::ORGANIZER_ROLES, the one list the
    // staff sign in page checks against too.

    /** Entry point for public/staff.php. Handles sign in, logout and routing. */
    public static function handle(): void
    {
        if (Helpers::isPost() && Helpers::post('action') === 'login') {
            Helpers::requireCsrf();
            $email = Helpers::post('email');
            $password = Helpers::post('password');
            $user = Auth::attempt($email, $password);
            if ($user === null) {
                Audit::log(null, null, 'staff_login_failed', 'users', null, 'Failed staff sign in for ' . $email);
                Helpers::flash('error', 'Email or password is not correct. Please try again.');
                echo self::signinPage();
                return;
            }
            if (!in_array($user['role'], Auth::ORGANIZER_ROLES, true)) {
                Auth::logout();
                Helpers::flash('error', 'That account does not open the staff portal. Use the staff sign in page and pick the role that matches your account.');
                echo self::signinPage();
                return;
            }
            Helpers::redirect('staff.php');
        }

        if (Helpers::isPost() && Helpers::post('action') === 'logout') {
            Helpers::requireCsrf();
            $u = Auth::user();
            if ($u !== null) {
                Audit::log((int) $u['id'], $u['workspace_id'] === null ? null : (int) $u['workspace_id'], 'staff_logout', 'users', (int) $u['id'], 'Staff sign out: ' . $u['role']);
            }
            Auth::logout();
            Helpers::redirect('staff-signin.php');
        }

        $user = Auth::user();
        if ($user === null || !in_array($user['role'], Auth::ORGANIZER_ROLES, true)) {
            echo self::signinPage();
            return;
        }

        $ws = null;
        if ($user['workspace_id'] !== null) {
            $ws = Database::fetch("SELECT * FROM workspaces WHERE id = ?", [(int) $user['workspace_id']]);
        }
        if ($ws === null) {
            Auth::logout();
            Helpers::flash('error', 'Your account has no workspace. Ask the Platform Owner for help.');
            echo self::signinPage();
            return;
        }

        $view = Helpers::get('view', 'dashboard');
        $role = $user['role'];

        // CSV export happens before any page output.
        if (Helpers::get('export') === 'csv' && ($view === 'analytics' || $view === 'finance')) {
            self::exportCsv($user, $ws, $view);
        }

        // POST actions for this portal.
        if (Helpers::isPost()) {
            if ($role === 'super_admin') {
                Organizer::handlePost($user, $ws);
            }
            self::handlePost($user, $ws);
        }

        $body = Layout::flashes() . self::roleBar($user, $ws);
        $allowed = self::viewsForRole($role);
        if (!in_array($view, $allowed, true)) {
            $view = $allowed[0];
        }
        switch ($view) {
            case 'tickets':
                $body .= self::ticketsView($user, $ws);
                break;
            case 'finance':
                $body .= self::financeView($user, $ws);
                break;
            case 'refunds':
                $body .= self::refundsView($user, $ws);
                break;
            case 'seats':
                $body .= self::seatsView($user, $ws);
                break;
            case 'analytics':
                $body .= self::analyticsView($user, $ws);
                break;
            case 'leagues':
                $body .= Organizer::leaguesView($user, $ws);
                break;
            case 'games':
                $body .= Organizer::gamesView($user, $ws);
                break;
            case 'fixtures':
                $body .= Organizer::fixtureView($user, $ws);
                break;
            case 'venue':
                $body .= Organizer::venueView($user, $ws);
                break;
            case 'staff':
                $body .= Organizer::staffView($user, $ws);
                break;
            case 'audit':
                $body .= self::auditView($user, $ws);
                break;
            case 'settings':
                $body .= self::settingsView($user, $ws);
                break;
            default:
                $body .= self::dashboard($user, $ws);
                break;
        }
        $title = 'Staff portal';
        echo Layout::page($title, $ws, $body, 'staff.php', 'Staff home');
    }

    private static function viewsForRole(string $role): array
    {
        if ($role === 'super_admin') {
            return ['dashboard', 'tickets', 'finance', 'refunds', 'seats', 'analytics', 'leagues', 'games', 'fixtures', 'venue', 'staff', 'audit', 'settings'];
        }
        if ($role === 'ticket_monitor') {
            return ['dashboard', 'tickets', 'analytics'];
        }
        if ($role === 'finance_monitor') {
            return ['dashboard', 'finance', 'refunds', 'analytics'];
        }
        return ['dashboard', 'seats', 'analytics'];
    }

    /** Staff sign in page. Separate from the buyer hub and the platform portal. */
    public static function signinPage(): string
    {
        $body = Layout::flashes()
            . '<h1>' . Layout::icon('shield') . ' Staff sign in</h1>'
            . '<p class="muted">Ministry Super Admin, Ticket Monitor, Finance Monitor and Seat Monitor sign in here. The Platform Owner signs in at the console door, not here. Gate verifiers sign in at the <a href="staff-signin.php">staff sign in page</a> and pick Gate Verifier. Buyers do not sign in here.</p>'
            . '<div class="card"><form class="form" method="post" action="staff.php">' . Helpers::csrfField()
            . '<input type="hidden" name="action" value="login">'
            . '<label for="email">Email</label><input id="email" name="email" type="email" required autocomplete="username" maxlength="200">'
            . '<label for="password">Password</label><input id="password" name="password" type="password" required autocomplete="current-password">'
            . '<p><button class="btn btn-block" type="submit" data-tip="Sign in to the staff portal">Sign in</button></p></form></div>'
            . '<p class="muted">Every sign in is written to the audit log. If you cannot sign in, ask the Ministry Super Admin to check your account.</p>';
        return Layout::page('Staff sign in', null, $body);
    }

    private static function roleBar(array $user, array $ws): string
    {
        $role = $user['role'];
        $tiles = [
            ['dashboard', 'home', 'Home', 'Your start page'],
            ['tickets', 'ticket', 'Tickets', 'Counts by event'],
            ['finance', 'money', 'Money', 'Revenue and refunds'],
            ['refunds', 'refund', 'Refunds', 'Refund requests'],
            ['seats', 'seat', 'Seats', 'Taken, held, free'],
            ['analytics', 'chart', 'Analytics', 'Sales over time'],
            ['leagues', 'list', 'Leagues', 'Create and publish'],
            ['games', 'calendar', 'Games', 'Teams and prices'],
            ['fixtures', 'list', 'Fixtures', 'Import a fixture'],
            ['venue', 'venue', 'Venue', 'Gates and seats'],
            ['staff', 'users', 'Staff', 'Accounts and roles'],
            ['audit', 'shield', 'Audit log', 'Who did what'],
            ['settings', 'settings', 'Settings', 'Workspace settings'],
        ];
        $allowed = self::viewsForRole($role);
        $out = '<p><b>' . Helpers::esc($user['name']) . '</b> <span class="pill">' . Helpers::esc(Auth::ROLES[$role] ?? $role) . '</span> '
            . '<span class="muted">' . Helpers::esc($ws['name']) . '</span></p>'
            . '<div class="adminhub">';
        foreach ($tiles as $t) {
            if (!in_array($t[0], $allowed, true)) {
                continue;
            }
            $out .= '<a class="ahub-card" href="staff.php?view=' . $t[0] . '" data-tip="' . Helpers::esc($t[3]) . '">' . Layout::icon($t[1]) . '<b>' . $t[2] . '</b><span>' . $t[3] . '</span></a>';
        }
        $out .= '</div>'
            . '<form method="post" action="staff.php" style="margin:10px 0">' . Helpers::csrfField()
            . '<input type="hidden" name="action" value="logout">'
            . '<button class="btn btn-ghost btn-sm" type="submit" data-tip="Sign out of the staff portal">Sign out</button></form>';
        return $out;
    }

    /** Handle monitor and settings POST actions. */
    private static function handlePost(array $user, array $ws): void
    {
        if (!Helpers::isPost()) {
            return;
        }
        $action = Helpers::post('action');
        $wsId = (int) $ws['id'];
        $uid = (int) $user['id'];
        Helpers::requireCsrf();

        if ($action === 'release_hold') {
            if (!in_array($user['role'], ['super_admin', 'seat_monitor'], true)) {
                Helpers::flash('error', 'Only a Seat Monitor or Super Admin can release a hold.');
                Helpers::redirect('staff.php?view=seats');
            }
            $holdId = Helpers::postInt('hold_id');
            $hold = Database::fetch(
                "SELECT h.* FROM holds h JOIN games g ON g.id = h.game_id WHERE h.id = ? AND g.workspace_id = ?",
                [$holdId, $wsId]
            );
            if ($hold === null) {
                Helpers::flash('error', 'That hold was not found, or it already expired.');
            } else {
                Database::run("DELETE FROM holds WHERE id = ?", [$holdId]);
                Audit::log($uid, $wsId, 'hold_release', 'holds', $holdId, 'Hold released for game ' . (int) $hold['game_id'] . ', seat ' . (int) $hold['seat_id']);
                Helpers::flash('ok', 'Hold released. The seat is free again.');
            }
            Helpers::redirect('staff.php?view=seats');
        }

        if ($action === 'refund_decide') {
            if (!in_array($user['role'], ['super_admin', 'finance_monitor'], true)) {
                Helpers::flash('error', 'Only a Finance Monitor or Super Admin can decide a refund.');
                Helpers::redirect('staff.php?view=finance');
            }
            $refundId = Helpers::postInt('refund_id');
            $decision = Helpers::post('decision');
            $back = Helpers::post('return_view', 'finance') === 'refunds' ? 'refunds' : 'finance';
            $refund = Database::fetch(
                "SELECT r.* FROM refunds r JOIN tickets t ON t.id = r.ticket_id JOIN orders o ON o.id = t.order_id WHERE r.id = ? AND o.game_id IN (SELECT id FROM games WHERE workspace_id = ?)",
                [$refundId, $wsId]
            );
            if ($refund === null) {
                Helpers::flash('error', 'That refund request was not found.');
            } else {
                $decided = Tickets::decideRefund($refundId, (string) $decision);
                if (!$decided['ok']) {
                    Helpers::flash('error', $decided['message']);
                } else {
                    Audit::log($uid, $wsId, 'refund_' . $decision, 'refunds', $refundId, 'Refund ' . $decision . ' for ticket ' . (int) $refund['ticket_id'] . ', amount L$' . number_format((float) $refund['amount'], 2));
                    Helpers::flash('ok', $decided['message']);
                }
            }
            Helpers::redirect('staff.php?view=' . $back);
        }

        if ($action === 'refund_mark_paid') {
            if (!in_array($user['role'], ['super_admin', 'finance_monitor'], true)) {
                Helpers::flash('error', 'Only a Finance Monitor or Super Admin can mark a refund paid.');
                Helpers::redirect('staff.php?view=finance');
            }
            $refundId = Helpers::postInt('refund_id');
            $back = Helpers::post('return_view', 'finance') === 'refunds' ? 'refunds' : 'finance';
            $refund = Database::fetch(
                "SELECT r.* FROM refunds r JOIN tickets t ON t.id = r.ticket_id JOIN orders o ON o.id = t.order_id WHERE r.id = ? AND o.game_id IN (SELECT id FROM games WHERE workspace_id = ?)",
                [$refundId, $wsId]
            );
            if ($refund === null) {
                Helpers::flash('error', 'That refund request was not found.');
            } else {
                $paid = Tickets::markRefundPaid($refundId, Helpers::post('paid_method', ''), Helpers::post('paid_reference', ''));
                if (!$paid['ok']) {
                    Helpers::flash('error', $paid['message']);
                } else {
                    Audit::log($uid, $wsId, 'refund_paid', 'refunds', $refundId, 'Refund paid for ticket ' . (int) $refund['ticket_id'] . ', amount L$' . number_format((float) $refund['amount'], 2) . ', ' . Helpers::post('paid_method', '') . ' ' . Helpers::post('paid_reference', ''));
                    Helpers::flash('ok', $paid['message']);
                }
            }
            Helpers::redirect('staff.php?view=' . $back);
        }

        if ($action === 'settings_save') {
            if ($user['role'] !== 'super_admin') {
                Helpers::flash('error', 'Only the Super Admin can change workspace settings.');
                Helpers::redirect('staff.php?view=settings');
            }
            $keys = ['currency', 'hold_minutes', 'refund_hours_before_kickoff', 'season_pass_price', 'resale_allowed', 'transfer_allowed', 'usd_rate_ld'];
            foreach ($keys as $key) {
                $value = Helpers::post($key, '');
                if ($value === '') {
                    continue;
                }
                $driver = Database::driver();
                if ($driver === 'sqlite') {
                    Database::run("INSERT OR REPLACE INTO settings (workspace_id, setting_key, setting_value) VALUES (?, ?, ?)", [$wsId, $key, $value]);
                } else {
                    Database::run(
                        "INSERT INTO settings (workspace_id, setting_key, setting_value) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)",
                        [$wsId, $key, $value]
                    );
                }
            }
            Audit::log($uid, $wsId, 'settings_save', 'settings', null, 'Workspace settings updated.');
            Helpers::flash('ok', 'Settings saved.');
            Helpers::redirect('staff.php?view=settings');
        }

        if ($action === 'consent_decide') {
            if ($user['role'] !== 'super_admin') {
                Helpers::flash('error', 'Only the Super Admin can answer a consent request.');
                Helpers::redirect('staff.php?view=settings');
            }
            $requestId = Helpers::postInt('request_id');
            $decision = Helpers::post('decision');
            $req = Database::fetch("SELECT * FROM consent_requests WHERE id = ? AND workspace_id = ? AND status = 'pending'", [$requestId, $wsId]);
            if ($req === null || !in_array($decision, ['approved', 'declined'], true)) {
                Helpers::flash('error', 'That consent request was not found, or it was already answered.');
            } else {
                Database::run(
                    "UPDATE consent_requests SET status = ?, decided_by = ?, decided_at = ? WHERE id = ?",
                    [$decision, $uid, Database::now(), $requestId]
                );
                Audit::log($uid, $wsId, 'consent_' . $decision, 'consent_requests', $requestId, 'Consent request ' . $decision . ' for scope ' . $req['scope']);
                Helpers::flash('ok', 'Consent request ' . $decision . '. The Platform Owner can see the new state at once.');
            }
            Helpers::redirect('staff.php?view=settings');
        }
    }

    /** Dashboard with totals, sliced by role. */
    private static function dashboard(array $user, array $ws): string
    {
        $wsId = (int) $ws['id'];
        $totals = Analytics::totals($wsId);
        $role = $user['role'];
        $rate = self::usdRate($ws);
        $out = '<h1>' . Layout::icon('home') . ' Staff home</h1>';
        $out .= '<p class="muted">Welcome, ' . Helpers::esc($user['name']) . '. Pick a card above. Each view shows only what your role needs.</p>';
        $out .= '<div class="stat-grid">';
        $out .= '<div class="stat"><b>' . number_format($totals['tickets']) . '</b><span>Tickets sold</span></div>';
        if ($role === 'super_admin' || $role === 'finance_monitor') {
            $out .= '<div class="stat"><b>' . Helpers::money((float) $totals['revenue']) . '</b><span>Revenue</span><span>' . Helpers::moneyUsd((float) $totals['revenue'], $rate) . '</span></div>';
        }
        $out .= '<div class="stat"><b>' . number_format($totals['entries']) . '</b><span>Entries at the gate</span></div>';
        $out .= '<div class="stat"><b>' . number_format($totals['games']) . '</b><span>Published games</span></div>';
        $out .= '</div>';
        $games = Database::fetchAll(
            "SELECT g.*, l.name AS league_name FROM games g JOIN leagues l ON l.id = g.league_id WHERE g.workspace_id = ? ORDER BY g.starts_at LIMIT 5",
            [$wsId]
        );
        $out .= '<div class="card"><h2>Next games</h2>';
        if ($games === []) {
            $out .= '<p class="muted">No games yet.</p>';
        } else {
            foreach ($games as $g) {
                $sold = (int) Database::fetchColumn(
                    "SELECT COUNT(*) FROM tickets t JOIN orders o ON o.id = t.order_id WHERE o.game_id = ? AND t.status IN ('valid','used')",
                    [(int) $g['id']]
                );
                $out .= '<div class="kv"><span>' . Helpers::esc($g['home_team']) . ' vs ' . Helpers::esc($g['away_team']) . ' <span class="muted">(' . Helpers::esc($g['league_name']) . ', ' . Helpers::esc($g['starts_at']) . ', ' . Helpers::esc($g['status']) . ')</span></span><b>' . number_format($sold) . ' tickets</b></div>';
            }
        }
        $out .= '</div>';
        if ($role === 'super_admin') {
            $pending = Database::fetchAll(
                "SELECT * FROM consent_requests WHERE workspace_id = ? AND status = 'pending' ORDER BY created_at DESC",
                [$wsId]
            );
            if ($pending !== []) {
                $out .= '<div class="card"><h2>Consent requests from the Platform Owner</h2><p class="muted">The Platform Owner asked to view business data for this workspace. Nothing is shared until you approve it here, or a court order is recorded.</p>';
                foreach ($pending as $p) {
                    $out .= '<div class="kv"><span>Scope: ' . Helpers::esc($p['scope']) . ' <span class="muted">(' . Helpers::esc($p['created_at']) . ')</span></span><b>Pending</b></div>';
                }
                $out .= '<p><a class="btn btn-sm" href="staff.php?view=settings">Answer in Settings</a></p></div>';
            }
        }
        return $out;
    }

    /** Ticket Monitor: counts per event, section and gate. No money shown. */
    private static function ticketsView(array $user, array $ws): string
    {
        $wsId = (int) $ws['id'];
        $gameId = Helpers::getInt('game_id');
        $games = Database::fetchAll(
            "SELECT g.*, l.name AS league_name FROM games g JOIN leagues l ON l.id = g.league_id WHERE g.workspace_id = ? ORDER BY g.starts_at",
            [$wsId]
        );
        $out = '<h1>' . Layout::icon('ticket') . ' Tickets</h1>';
        $out .= '<p class="muted">Ticket counts per event, per section and per gate. Sold, held and available. No money is shown in this view.</p>';
        $out .= '<div class="card"><form class="form" method="get" action="staff.php"><input type="hidden" name="view" value="tickets">'
            . '<label for="tk-game">Pick a game</label><select id="tk-game" name="game_id" onchange="this.form.submit()">';
        foreach ($games as $g) {
            $out .= '<option value="' . (int) $g['id'] . '"' . ($gameId === (int) $g['id'] ? ' selected' : '') . '>' . Helpers::esc($g['home_team']) . ' vs ' . Helpers::esc($g['away_team']) . ' (' . Helpers::esc($g['starts_at']) . ')</option>';
        }
        $out .= '</select></form></div>';
        if ($games === []) {
            return $out . '<p class="muted">No games yet.</p>';
        }
        if ($gameId === 0) {
            $gameId = (int) $games[0]['id'];
        }
        $game = Database::fetch("SELECT * FROM games WHERE id = ? AND workspace_id = ?", [$gameId, $wsId]);
        if ($game === null) {
            return $out . '<p class="muted">That game was not found.</p>';
        }
        Seats::releaseExpiredHolds();
        $sold = (int) Database::fetchColumn(
            "SELECT COUNT(*) FROM tickets t JOIN orders o ON o.id = t.order_id WHERE o.game_id = ? AND t.status IN ('valid','used')",
            [$gameId]
        );
        $held = (int) Database::fetchColumn("SELECT COUNT(*) FROM holds WHERE game_id = ?", [$gameId]);
        // Refund approved but not yet paid: the seat is held for the
        // fan until the money reaches them, so it is not available.
        $blocked = (int) Database::fetchColumn(
            "SELECT COUNT(*) FROM tickets t JOIN orders o ON o.id = t.order_id WHERE o.game_id = ? AND t.status = 'refunded'",
            [$gameId]
        );
        $capacity = (int) Database::fetchColumn(
            "SELECT COALESCE(SUM(g.seat_count),0) FROM gates g JOIN venues v ON v.id = g.venue_id WHERE v.id = ?",
            [(int) $game['venue_id']]
        );
        $out .= '<div class="stat-grid">'
            . '<div class="stat"><b>' . number_format($sold) . '</b><span>Sold</span></div>'
            . '<div class="stat"><b>' . number_format($held) . '</b><span>Held</span></div>'
            . '<div class="stat"><b>' . number_format($blocked) . '</b><span>Refund held</span></div>'
            . '<div class="stat"><b>' . number_format(max(0, $capacity - $sold - $held - $blocked)) . '</b><span>Available</span></div>'
            . '<div class="stat"><b>' . number_format($capacity) . '</b><span>Capacity</span></div></div>';
        $bySection = Analytics::salesBySection($gameId);
        $out .= '<div class="card"><h2>By section</h2><div class="table-wrap"><table class="data"><thead><tr><th>Section</th><th>Sold</th></tr></thead><tbody>';
        foreach ($bySection as $row) {
            $out .= '<tr><td>' . Helpers::esc($row['name']) . '</td><td>' . number_format((int) $row['sold']) . '</td></tr>';
        }
        $out .= '</tbody></table></div></div>';
        $byGate = Seats::gateSummary($gameId);
        $out .= '<div class="card"><h2>By gate</h2><div class="table-wrap"><table class="data"><thead><tr><th>Gate</th><th>Section</th><th>Sold</th><th>Held</th><th>Refund held</th><th>Available</th><th>Total</th></tr></thead><tbody>';
        foreach ($byGate as $row) {
            $g = $row['gate'];
            $out .= '<tr><td><span class="gatelab">Gate</span> <b>' . (int) $g['gate_number'] . '</b></td><td>' . Helpers::esc($row['gate']['section_name'] ?? '') . '</td><td>' . number_format((int) $row['sold']) . '</td><td>' . number_format((int) $row['held']) . '</td><td>' . number_format((int) $row['blocked']) . '</td><td>' . number_format((int) $row['available']) . '</td><td>' . number_format((int) $row['total']) . '</td></tr>';
        }
        $out .= '</tbody></table></div></div>';
        // Scans by verifier: how many codes each gate verifier has
        // scanned for this game, and the total across all of them. The
        // admin and the Ticket Monitor see this; it is ticket counts,
        // so it stays in this view and shows no money.
        $verifiers = Tickets::verifierCounts($gameId);
        $out .= '<div class="card"><h2>Scans by verifier</h2>'
            . '<p class="muted">How many codes each gate verifier has scanned for this game. A pass scan counts too.</p>';
        if ($verifiers['rows'] === []) {
            $out .= '<p class="muted">No scans recorded yet for this game.</p>';
        } else {
            $out .= '<div class="table-wrap"><table class="data"><thead><tr><th>Verifier</th><th>Gate</th><th>Tickets scanned</th><th>Passes admitted</th><th>Total scanned</th></tr></thead><tbody>';
            foreach ($verifiers['rows'] as $v) {
                $out .= '<tr><td><strong>' . Helpers::esc($v['name']) . '</strong></td><td>' . Helpers::esc($v['gates']) . '</td><td>' . number_format($v['tickets']) . '</td><td>' . number_format($v['passes']) . '</td><td><strong>' . number_format($v['total']) . '</strong></td></tr>';
            }
            $out .= '</tbody></table></div>';
        }
        $out .= '<p><strong>Total scanned for this game: ' . number_format($verifiers['total']) . '</strong></p></div>';
        return $out;
    }

    /**
     * Liberian dollars per US$1 for this workspace, from the workspace
     * setting usd_rate_ld. Default 164.51, the Central Bank of Liberia
     * reference rate on 2 December 2026 (1 US$ = L$164.51). The Super
     * Admin updates it in Settings when the rate moves, and every US$
     * figure on screen names the rate it was computed with, so the
     * conversion is always checkable.
     */
    private static function usdRate(array $ws): float
    {
        $row = Database::fetch(
            "SELECT setting_value FROM settings WHERE workspace_id = ? AND setting_key = 'usd_rate_ld' LIMIT 1",
            [(int) $ws['id']]
        );
        $rate = (float) ($row['setting_value'] ?? '164.51');
        return $rate > 0 ? $rate : 164.51;
    }

    /**
     * Refund requests table, shared by the Money view and the Refunds
     * tab. Amounts show in Liberian dollars and in US dollars at the
     * workspace rate. Approve and reject go back to the view the
     * decision was made from.
     */
    /** Plain words for a refund state, for staff and fans alike. */
    private static function refundStatusLabel(string $status): string
    {
        return match ($status) {
            'requested' => 'Waiting for a decision',
            'approved' => 'Approved, waiting for payment',
            'paid' => 'Paid, seat free again',
            'rejected' => 'Rejected',
            default => $status,
        };
    }

    private static function refundTable(int $wsId, string $returnView, float $rate): string
    {
        $refunds = Database::fetchAll(
            "SELECT r.*, t.ticket_code, t.holder_name, o.buyer_phone, o.buyer_email FROM refunds r JOIN tickets t ON t.id = r.ticket_id JOIN orders o ON o.id = t.order_id WHERE o.game_id IN (SELECT id FROM games WHERE workspace_id = ?) ORDER BY r.id DESC LIMIT 50",
            [$wsId]
        );
        $out = '<div class="card"><h2>Refund requests</h2>';
        if ($refunds === []) {
            $out .= '<p class="muted">No refund requests.</p>';
        } else {
            $out .= '<div class="table-wrap"><table class="data"><thead><tr><th>Ticket</th><th>Holder</th><th>Phone</th><th>Email</th><th>Reason</th><th>Amount (L$)</th><th>Amount (US$)</th><th>Status</th><th>Payment</th><th></th></tr></thead><tbody>';
            foreach ($refunds as $r) {
                $out .= '<tr><td>' . Helpers::esc($r['ticket_code']) . '</td><td>' . Helpers::esc($r['holder_name']) . '</td><td>' . Helpers::esc((string) ($r['buyer_phone'] ?? '')) . '</td><td>' . Helpers::esc((string) ($r['buyer_email'] ?? '')) . '</td><td>' . Helpers::esc((string) ($r['reason'] ?? '')) . '</td><td>' . Helpers::money((float) $r['amount']) . '</td><td>' . Helpers::moneyUsd((float) $r['amount'], $rate) . '</td><td>' . Helpers::esc(self::refundStatusLabel((string) $r['status'])) . '</td><td>';
                if ($r['status'] === 'paid') {
                    $out .= Helpers::esc((string) ($r['paid_method'] ?? '')) . '<br>' . Helpers::esc((string) ($r['paid_reference'] ?? '')) . '<br>' . Helpers::esc((string) ($r['paid_at'] ?? ''));
                } else {
                    $out .= '-';
                }
                $out .= '</td><td>';
                if ($r['status'] === 'requested') {
                    $out .= '<form method="post" action="staff.php?view=' . Helpers::esc($returnView) . '" style="display:inline">' . Helpers::csrfField()
                        . '<input type="hidden" name="action" value="refund_decide"><input type="hidden" name="refund_id" value="' . (int) $r['id'] . '"><input type="hidden" name="decision" value="approved"><input type="hidden" name="return_view" value="' . Helpers::esc($returnView) . '">'
                        . '<button class="btn btn-sm" type="submit">Approve</button></form> '
                        . '<form method="post" action="staff.php?view=' . Helpers::esc($returnView) . '" style="display:inline">' . Helpers::csrfField()
                        . '<input type="hidden" name="action" value="refund_decide"><input type="hidden" name="refund_id" value="' . (int) $r['id'] . '"><input type="hidden" name="decision" value="rejected"><input type="hidden" name="return_view" value="' . Helpers::esc($returnView) . '">'
                        . '<button class="btn btn-ghost btn-sm" type="submit">Reject</button></form>';
                }
                if ($r['status'] === 'approved') {
                    $out .= '<form method="post" action="staff.php?view=' . Helpers::esc($returnView) . '">' . Helpers::csrfField()
                        . '<input type="hidden" name="action" value="refund_mark_paid"><input type="hidden" name="refund_id" value="' . (int) $r['id'] . '"><input type="hidden" name="return_view" value="' . Helpers::esc($returnView) . '">'
                        . '<label>How paid <select name="paid_method" required><option value="">Pick one</option><option value="MTN Mobile Money">MTN Mobile Money</option><option value="Orange Money">Orange Money</option><option value="Bank transfer">Bank transfer</option><option value="Cash">Cash</option></select></label><br>'
                        . '<label>Reference <input type="text" name="paid_reference" required placeholder="Transaction or receipt number"></label><br>'
                        . '<button class="btn btn-sm" type="submit">Mark as paid</button></form>';
                }
                $out .= '</td></tr>';
            }
            $out .= '</tbody></table></div>';
        }
        $out .= '</div>';
        return $out;
    }

    /** Refunds tab: every refund request in one place, with decisions. */
    private static function refundsView(array $user, array $ws): string
    {
        $wsId = (int) $ws['id'];
        $rate = self::usdRate($ws);
        $requested = (int) Database::fetchColumn(
            "SELECT COUNT(*) FROM refunds r JOIN tickets t ON t.id = r.ticket_id JOIN orders o ON o.id = t.order_id WHERE o.game_id IN (SELECT id FROM games WHERE workspace_id = ?) AND r.status = 'requested'",
            [$wsId]
        );
        $approvedWaiting = (int) Database::fetchColumn(
            "SELECT COUNT(*) FROM refunds r JOIN tickets t ON t.id = r.ticket_id JOIN orders o ON o.id = t.order_id WHERE o.game_id IN (SELECT id FROM games WHERE workspace_id = ?) AND r.status = 'approved'",
            [$wsId]
        );
        $paidTotal = (float) Database::fetchColumn(
            "SELECT COALESCE(SUM(r.amount),0) FROM refunds r JOIN tickets t ON t.id = r.ticket_id JOIN orders o ON o.id = t.order_id WHERE o.game_id IN (SELECT id FROM games WHERE workspace_id = ?) AND r.status = 'paid'",
            [$wsId]
        );
        $out = '<h1>' . Layout::icon('refund') . ' Refunds</h1>';
        $out .= '<p class="muted">Every refund request for this workspace. Approving a refund marks the ticket refunded, but the seat stays held until the money has reached the fan. Mark the refund paid once the money is sent, with how it was paid and the payment reference, and only then does the seat become free again. Rejecting a request leaves the ticket valid. Amounts show in Liberian dollars and in US dollars at L$' . number_format($rate, 2) . ' per US$1, the rate in Settings.</p>';
        $out .= '<div class="stat-grid">'
            . '<div class="stat"><b>' . number_format($requested) . '</b><span>Requests waiting</span></div>'
            . '<div class="stat"><b>' . number_format($approvedWaiting) . '</b><span>Approved, waiting for payment</span></div>'
            . '<div class="stat"><b>' . Helpers::money($paidTotal) . '</b><span>Paid out (L$)</span></div>'
            . '<div class="stat"><b>' . Helpers::moneyUsd($paidTotal, $rate) . '</b><span>Paid out (US$)</span></div></div>';
        $out .= self::refundTable($wsId, 'refunds', $rate);
        return $out;
    }

    /** Finance Monitor: money totals, revenue by method, reconciliation, refunds, CSV export. */
    private static function financeView(array $user, array $ws): string
    {
        $wsId = (int) $ws['id'];
        $from = Helpers::get('from', gmdate('Y-m-d', strtotime('-30 days')));
        $to = Helpers::get('to', gmdate('Y-m-d'));
        $toEnd = $to . ' 23:59:59';
        $totals = Analytics::totals($wsId);
        $byMethod = Analytics::revenueByMethod($wsId, $from . ' 00:00:00', $toEnd);
        $paidOrders = (float) Database::fetchColumn(
            "SELECT COALESCE(SUM(total_amount),0) FROM orders WHERE game_id IN (SELECT id FROM games WHERE workspace_id = ?) AND status = 'paid' AND created_at BETWEEN ? AND ?",
            [$wsId, $from . ' 00:00:00', $toEnd]
        );
        $paidPayments = (float) Database::fetchColumn(
            "SELECT COALESCE(SUM(p.amount),0) FROM payments p JOIN orders o ON o.id = p.order_id WHERE o.game_id IN (SELECT id FROM games WHERE workspace_id = ?) AND p.status = 'success' AND p.created_at BETWEEN ? AND ?",
            [$wsId, $from . ' 00:00:00', $toEnd]
        );
        $rate = self::usdRate($ws);
        // Revenue is gross paid orders. Approved and paid refunds are shown beside
        // it, and net revenue is gross minus those refunds, so the
        // Ministry always sees what was taken in and what went back out.
        $refundedTotal = (float) Database::fetchColumn(
            "SELECT COALESCE(SUM(r.amount),0) FROM refunds r JOIN tickets t ON t.id = r.ticket_id JOIN orders o ON o.id = t.order_id WHERE o.game_id IN (SELECT id FROM games WHERE workspace_id = ?) AND r.status IN ('approved','paid')",
            [$wsId]
        );
        $out = '<h1>' . Layout::icon('money') . ' Money</h1>';
        $out .= '<p class="muted">Revenue totals, revenue by payment method, and reconciliation of provider settlements against sales. Every amount shows in Liberian dollars and in US dollars. Seat maps cannot be edited from this view.</p>';
        $out .= '<div class="stat-grid">'
            . '<div class="stat"><b>' . Helpers::money((float) $totals['revenue']) . '</b><span>Total revenue (L$)</span><span>' . Helpers::moneyUsd((float) $totals['revenue'], $rate) . ' (US$)</span></div>'
            . '<div class="stat"><b>' . Helpers::money($refundedTotal) . '</b><span>Refunds approved and paid (L$)</span><span>' . Helpers::moneyUsd($refundedTotal, $rate) . ' (US$)</span></div>'
            . '<div class="stat"><b>' . Helpers::money((float) $totals['revenue'] - $refundedTotal) . '</b><span>Net revenue (L$)</span><span>' . Helpers::moneyUsd((float) $totals['revenue'] - $refundedTotal, $rate) . ' (US$)</span></div>'
            . '<div class="stat"><b>' . Helpers::money($paidOrders) . '</b><span>Paid orders in range (L$)</span><span>' . Helpers::moneyUsd($paidOrders, $rate) . ' (US$)</span></div>'
            . '<div class="stat"><b>' . Helpers::money($paidPayments) . '</b><span>Provider payments in range (L$)</span><span>' . Helpers::moneyUsd($paidPayments, $rate) . ' (US$)</span></div>'
            . '<div class="stat"><b>' . Helpers::money($paidOrders - $paidPayments) . '</b><span>Difference (must be 0)</span><span>' . Helpers::moneyUsd($paidOrders - $paidPayments, $rate) . '</span></div></div>'
            . '<p class="muted">US$ figures use L$' . number_format($rate, 2) . ' per US$1, the rate in Settings. Change the rate there when it moves, and the US$ figures follow.</p>';
        $out .= '<div class="card"><form class="form" method="get" action="staff.php"><input type="hidden" name="view" value="finance">'
            . '<label for="fn-from">From</label><input id="fn-from" name="from" type="date" value="' . Helpers::esc($from) . '">'
            . '<label for="fn-to">To</label><input id="fn-to" name="to" type="date" value="' . Helpers::esc($to) . '">'
            . '<p><button class="btn btn-sm" type="submit">Show range</button> <a class="btn btn-ghost btn-sm" href="staff.php?view=finance&amp;export=csv&amp;from=' . Helpers::esc($from) . '&amp;to=' . Helpers::esc($to) . '" data-tip="Download this range as a CSV file">Export CSV</a></p></form></div>';
        $out .= '<div class="card"><h2>Revenue by payment method</h2><div class="table-wrap"><table class="data"><thead><tr><th>Method</th><th>Orders</th><th>Revenue (L$)</th><th>Revenue (US$)</th></tr></thead><tbody>';
        foreach ($byMethod as $row) {
            $out .= '<tr><td>' . Helpers::esc($row['label']) . '</td><td>' . number_format((int) $row['n']) . '</td><td>' . Helpers::money((float) $row['revenue']) . '</td><td>' . Helpers::moneyUsd((float) $row['revenue'], $rate) . '</td></tr>';
        }
        $out .= '</tbody></table></div></div>';
        $recon = Database::fetchAll(
            "SELECT o.order_code, o.buyer_name, o.total_amount, o.payment_method, o.status AS order_status, p.provider_ref, p.status AS payment_status FROM orders o LEFT JOIN payments p ON p.order_id = o.id WHERE o.game_id IN (SELECT id FROM games WHERE workspace_id = ?) AND o.created_at BETWEEN ? AND ? ORDER BY o.created_at DESC LIMIT 100",
            [$wsId, $from . ' 00:00:00', $toEnd]
        );
        $out .= '<div class="card"><h2>Reconciliation list</h2><p class="muted">Each paid order should have a matching successful provider payment. The newest 100 orders in the range are shown.</p><div class="table-wrap"><table class="data"><thead><tr><th>Order</th><th>Buyer</th><th>Amount (L$)</th><th>Amount (US$)</th><th>Method</th><th>Order</th><th>Payment</th></tr></thead><tbody>';
        foreach ($recon as $row) {
            $out .= '<tr><td>' . Helpers::esc($row['order_code']) . '</td><td>' . Helpers::esc($row['buyer_name']) . '</td><td>' . Helpers::money((float) $row['total_amount']) . '</td><td>' . Helpers::moneyUsd((float) $row['total_amount'], $rate) . '</td><td>' . Helpers::esc(Payments::methods()[$row['payment_method']] ?? $row['payment_method']) . '</td><td>' . Helpers::esc($row['order_status']) . '</td><td>' . Helpers::esc((string) ($row['payment_status'] ?? 'none')) . '</td></tr>';
        }
        $out .= '</tbody></table></div></div>';
        $out .= self::refundTable($wsId, 'finance', $rate);
        return $out;
    }

    /** Seat Monitor: seats taken, held and available per section and gate, hold expiry, release. No money. */
    private static function seatsView(array $user, array $ws): string
    {
        $wsId = (int) $ws['id'];
        $gameId = Helpers::getInt('game_id');
        $games = Database::fetchAll(
            "SELECT g.*, l.name AS league_name FROM games g JOIN leagues l ON l.id = g.league_id WHERE g.workspace_id = ? ORDER BY g.starts_at",
            [$wsId]
        );
        $out = '<h1>' . Layout::icon('seat') . ' Seats</h1>';
        $out .= '<p class="muted">Seats taken, held and available per section and gate, and the hold expiry list. No money is shown in this view.</p>';
        $out .= '<div class="card"><form class="form" method="get" action="staff.php"><input type="hidden" name="view" value="seats">'
            . '<label for="st-game">Pick a game</label><select id="st-game" name="game_id" onchange="this.form.submit()">';
        foreach ($games as $g) {
            $out .= '<option value="' . (int) $g['id'] . '"' . ($gameId === (int) $g['id'] ? ' selected' : '') . '>' . Helpers::esc($g['home_team']) . ' vs ' . Helpers::esc($g['away_team']) . ' (' . Helpers::esc($g['starts_at']) . ')</option>';
        }
        $out .= '</select></form></div>';
        if ($games === []) {
            return $out . '<p class="muted">No games yet.</p>';
        }
        if ($gameId === 0) {
            $gameId = (int) $games[0]['id'];
        }
        $game = Database::fetch("SELECT * FROM games WHERE id = ? AND workspace_id = ?", [$gameId, $wsId]);
        if ($game === null) {
            return $out . '<p class="muted">That game was not found.</p>';
        }
        $summary = Seats::gateSummary($gameId);
        $out .= '<div class="card"><h2>By gate</h2><div class="table-wrap"><table class="data"><thead><tr><th>Gate</th><th>Section</th><th>Taken</th><th>Held</th><th>Refund held</th><th>Available</th><th>Total</th></tr></thead><tbody>';
        $totSold = 0;
        $totHeld = 0;
        $totBlocked = 0;
        $totAvail = 0;
        $totCap = 0;
        foreach ($summary as $row) {
            $totSold += (int) $row['sold'];
            $totHeld += (int) $row['held'];
            $totBlocked += (int) $row['blocked'];
            $totAvail += (int) $row['available'];
            $totCap += (int) $row['total'];
            $out .= '<tr><td><span class="gatelab">Gate</span> <b>' . (int) $row['gate']['gate_number'] . '</b></td><td>' . Helpers::esc($row['gate']['section_name'] ?? '') . '</td><td>' . number_format((int) $row['sold']) . '</td><td>' . number_format((int) $row['held']) . '</td><td>' . number_format((int) $row['blocked']) . '</td><td>' . number_format((int) $row['available']) . '</td><td>' . number_format((int) $row['total']) . '</td></tr>';
        }
        $out .= '<tr><td><b>Total</b></td><td></td><td><b>' . number_format($totSold) . '</b></td><td><b>' . number_format($totHeld) . '</b></td><td><b>' . number_format($totBlocked) . '</b></td><td><b>' . number_format($totAvail) . '</b></td><td><b>' . number_format($totCap) . '</b></td></tr>';
        $out .= '</tbody></table></div></div>';
        $bySection = Database::fetchAll(
            "SELECT s.name, COUNT(se.id) AS total FROM seats se JOIN sections s ON s.id = se.section_id WHERE se.gate_id IN (SELECT id FROM gates WHERE venue_id = ?) GROUP BY s.name ORDER BY s.name",
            [(int) $game['venue_id']]
        );
        $out .= '<div class="card"><h2>By section</h2><div class="table-wrap"><table class="data"><thead><tr><th>Section</th><th>Seats in venue</th><th>Taken for this game</th></tr></thead><tbody>';
        foreach ($bySection as $row) {
            $taken = (int) Database::fetchColumn(
                "SELECT COUNT(*) FROM tickets t JOIN orders o ON o.id = t.order_id JOIN sections s ON s.id = t.section_id WHERE o.game_id = ? AND s.name = ? AND t.status IN ('valid','used')",
                [$gameId, $row['name']]
            );
            $out .= '<tr><td>' . Helpers::esc($row['name']) . '</td><td>' . number_format((int) $row['total']) . '</td><td>' . number_format($taken) . '</td></tr>';
        }
        $out .= '</tbody></table></div></div>';
        Seats::releaseExpiredHolds();
        $holds = Database::fetchAll(
            "SELECT h.*, s.row_label, s.seat_number, g.gate_number, sec.name AS section_name FROM holds h JOIN seats s ON s.id = h.seat_id JOIN gates g ON g.id = s.gate_id JOIN sections sec ON sec.id = s.section_id WHERE h.game_id = ? ORDER BY h.expires_at",
            [$gameId]
        );
        $out .= '<div class="card"><h2>Hold expiry list</h2><p class="muted">Holds last ' . Seats::holdMinutes() . ' minutes. Expired holds are released automatically.</p>';
        if ($holds === []) {
            $out .= '<p class="muted">No active holds for this game.</p>';
        } else {
            $out .= '<div class="table-wrap"><table class="data"><thead><tr><th>Gate</th><th>Section</th><th>Row</th><th>Seat</th><th>Expires at</th><th></th></tr></thead><tbody>';
            foreach ($holds as $h) {
                $out .= '<tr><td>Gate ' . (int) $h['gate_number'] . '</td><td>' . Helpers::esc($h['section_name']) . '</td><td>' . Helpers::esc($h['row_label']) . '</td><td>' . (int) $h['seat_number'] . '</td><td data-countdown-to="' . Helpers::esc($h['expires_at']) . '">' . Helpers::esc($h['expires_at']) . '</td><td>'
                    . '<form method="post" action="staff.php?view=seats" style="display:inline">' . Helpers::csrfField()
                    . '<input type="hidden" name="action" value="release_hold"><input type="hidden" name="hold_id" value="' . (int) $h['id'] . '">'
                    . '<button class="btn btn-sm" type="submit" data-tip="Release this hold now">Release hold</button></form></td></tr>';
            }
            $out .= '</tbody></table></div>';
        }
        $out .= '</div>';
        return $out;
    }

    /** Analytics: sales per minute, hour, day, week and month, plain HTML/CSS bars, CSV export. */
    private static function analyticsView(array $user, array $ws): string
    {
        $wsId = (int) $ws['id'];
        $period = Helpers::get('period', 'day');
        if (!in_array($period, ['minute', 'hour', 'day', 'week', 'month'], true)) {
            $period = 'day';
        }
        $from = Helpers::get('from', gmdate('Y-m-d', strtotime('-30 days')));
        $to = Helpers::get('to', gmdate('Y-m-d'));
        $buckets = Analytics::salesByPeriod($wsId, $period, $from . ' 00:00:00', $to . ' 23:59:59');
        $role = $user['role'];
        $showMoney = $role === 'super_admin' || $role === 'finance_monitor';
        $out = '<h1>' . Layout::icon('chart') . ' Analytics</h1>';
        $out .= '<p class="muted">Sales per ' . Helpers::esc($period) . '. ' . ($showMoney ? 'Ticket counts and revenue are shown.' : 'Ticket counts only. Money is not shown in your role.') . '</p>';
        $out .= '<div class="card"><form class="form" method="get" action="staff.php"><input type="hidden" name="view" value="analytics">'
            . '<label for="an-period">Period</label><select id="an-period" name="period">';
        foreach (['minute', 'hour', 'day', 'week', 'month'] as $p) {
            $out .= '<option value="' . $p . '"' . ($period === $p ? ' selected' : '') . '>' . ucfirst($p) . '</option>';
        }
        $out .= '</select><label for="an-from">From</label><input id="an-from" name="from" type="date" value="' . Helpers::esc($from) . '">'
            . '<label for="an-to">To</label><input id="an-to" name="to" type="date" value="' . Helpers::esc($to) . '">'
            . '<p><button class="btn btn-sm" type="submit">Show</button> <a class="btn btn-ghost btn-sm" href="staff.php?view=analytics&amp;export=csv&amp;period=' . Helpers::esc($period) . '&amp;from=' . Helpers::esc($from) . '&amp;to=' . Helpers::esc($to) . '" data-tip="Download these sales as a CSV file">Export CSV</a></p></form></div>';
        $out .= '<div class="card"><h2>Tickets sold per ' . Helpers::esc($period) . '</h2>' . self::barChart($buckets, 'tickets', 'tickets') . '</div>';
        if ($showMoney) {
            $out .= '<div class="card"><h2>Revenue per ' . Helpers::esc($period) . '</h2>' . self::barChart($buckets, 'revenue', 'revenue') . '</div>';
        }
        $out .= '<div class="card"><h2>Table</h2><div class="table-wrap"><table class="data"><thead><tr><th>Period</th><th>Tickets</th>' . ($showMoney ? '<th>Revenue</th>' : '') . '</tr></thead><tbody>';
        foreach ($buckets as $b) {
            $out .= '<tr><td>' . Helpers::esc($b['label']) . '</td><td>' . number_format((int) $b['tickets']) . '</td>' . ($showMoney ? '<td>' . Helpers::money((float) $b['revenue']) . '</td>' : '') . '</tr>';
        }
        $out .= '</tbody></table></div></div>';
        if ($buckets === []) {
            $out .= '<p class="muted">No paid sales in this range yet.</p>';
        }
        return $out;
    }

    /** Simple bar chart drawn with plain HTML and CSS, no external library. */
    private static function barChart(array $buckets, string $field, string $label): string
    {
        if ($buckets === []) {
            return '<p class="muted">No data in this range.</p>';
        }
        $max = 0.0;
        foreach ($buckets as $b) {
            $max = max($max, (float) $b[$field]);
        }
        if ($max <= 0) {
            $max = 1.0;
        }
        $out = '<div style="display:flex;align-items:flex-end;gap:4px;height:180px;padding:8px 0;border-bottom:1px solid var(--border)">';
        foreach ($buckets as $b) {
            $h = max(2, (int) round(((float) $b[$field] / $max) * 160));
            $value = $field === 'revenue' ? Helpers::money((float) $b[$field]) : number_format((int) $b[$field]);
            $out .= '<div style="flex:1;display:flex;flex-direction:column;align-items:center;justify-content:flex-end;min-width:0" data-tip="' . Helpers::esc($b['label']) . ': ' . Helpers::esc($value) . ' ' . $label . '">'
                . '<span style="font-size:10px;color:var(--muted);writing-mode:vertical-rl;transform:rotate(180deg);max-height:60px;overflow:hidden">' . Helpers::esc($value) . '</span>'
                . '<div style="width:100%;max-width:44px;height:' . $h . 'px;background:var(--blue);border-radius:4px 4px 0 0"></div>'
                . '<span style="font-size:10px;color:var(--muted);overflow:hidden;text-overflow:ellipsis;white-space:nowrap;max-width:100%">' . Helpers::esc($b['label']) . '</span></div>';
        }
        $out .= '</div>';
        return $out;
    }

    /** CSV export for analytics and finance. Money columns are included only for roles that may see money. */
    private static function exportCsv(array $user, array $ws, string $view): void
    {
        $wsId = (int) $ws['id'];
        $from = Helpers::get('from', gmdate('Y-m-d', strtotime('-30 days')));
        $to = Helpers::get('to', gmdate('Y-m-d'));
        $role = $user['role'];
        $showMoney = $role === 'super_admin' || $role === 'finance_monitor';
        if ($view === 'finance') {
            $rows = Database::fetchAll(
                "SELECT o.order_code, o.buyer_name, o.buyer_email, o.total_amount, o.payment_method, o.status, o.created_at FROM orders o WHERE o.game_id IN (SELECT id FROM games WHERE workspace_id = ?) AND o.created_at BETWEEN ? AND ? ORDER BY o.created_at",
                [$wsId, $from . ' 00:00:00', $to . ' 23:59:59']
            );
            $out = [];
            foreach ($rows as $r) {
                $out[] = [
                    'order_code' => $r['order_code'],
                    'buyer_name' => $r['buyer_name'],
                    'buyer_email' => $r['buyer_email'],
                    'amount' => number_format((float) $r['total_amount'], 2, '.', ''),
                    'payment_method' => $r['payment_method'],
                    'status' => $r['status'],
                    'created_at' => $r['created_at'],
                ];
            }
            Audit::log((int) $user['id'], $wsId, 'finance_export', 'orders', null, 'Finance CSV export for ' . $from . ' to ' . $to);
            Analytics::exportCsv('finance-' . $from . '-to-' . $to . '.csv', ['Order', 'Buyer', 'Email', 'Amount', 'Method', 'Status', 'Created'], $out);
        }
        $period = Helpers::get('period', 'day');
        if (!in_array($period, ['minute', 'hour', 'day', 'week', 'month'], true)) {
            $period = 'day';
        }
        $buckets = Analytics::salesByPeriod($wsId, $period, $from . ' 00:00:00', $to . ' 23:59:59');
        $out = [];
        $header = ['Period', 'Tickets'];
        foreach ($buckets as $b) {
            $row = ['label' => $b['label'], 'tickets' => (int) $b['tickets']];
            if ($showMoney) {
                $row['revenue'] = number_format((float) $b['revenue'], 2, '.', '');
            }
            $out[] = $row;
        }
        if ($showMoney) {
            $header[] = 'Revenue';
        }
        Audit::log((int) $user['id'], $wsId, 'analytics_export', 'orders', null, 'Analytics CSV export, period ' . $period . ', ' . $from . ' to ' . $to);
        Analytics::exportCsv('analytics-' . $period . '-' . $from . '-to-' . $to . '.csv', $header, $out);
    }

    /** Audit log view for the workspace. */
    private static function auditView(array $user, array $ws): string
    {
        $wsId = (int) $ws['id'];
        $rows = Audit::recent($wsId, 100);
        $out = '<h1>' . Layout::icon('shield') . ' Audit log</h1>';
        $out .= '<p class="muted">Every staff sign in and every staff action that changes data is recorded here. The newest 100 entries are shown.</p>';
        $out .= '<div class="card"><div class="table-wrap"><table class="data"><thead><tr><th>When</th><th>Who</th><th>Action</th><th>Details</th><th>IP</th></tr></thead><tbody>';
        foreach ($rows as $r) {
            $out .= '<tr><td>' . Helpers::esc($r['created_at']) . '</td><td>' . Helpers::esc((string) ($r['user_name'] ?? 'System')) . '</td><td>' . Helpers::esc($r['action']) . '</td><td>' . Helpers::esc((string) ($r['details'] ?? '')) . '</td><td>' . Helpers::esc((string) ($r['ip'] ?? '')) . '</td></tr>';
        }
        $out .= '</tbody></table></div></div>';
        if ($rows === []) {
            $out .= '<p class="muted">No audit entries yet.</p>';
        }
        return $out;
    }

    /** Workspace settings, plus consent requests waiting for an answer. */
    private static function settingsView(array $user, array $ws): string
    {
        $wsId = (int) $ws['id'];
        $settings = Database::fetchAll("SELECT * FROM settings WHERE workspace_id = ? ORDER BY setting_key", [$wsId]);
        $map = [];
        foreach ($settings as $s) {
            $map[$s['setting_key']] = $s['setting_value'];
        }
        $court = Database::fetch("SELECT * FROM settings WHERE workspace_id = ? AND setting_key = 'court_order_ref'", [$wsId]);
        $out = '<h1>' . Layout::icon('settings') . ' Settings</h1>';
        $out .= '<p class="muted">Settings for ' . Helpers::esc($ws['name']) . '. Only the Super Admin can change them. Secrets are never stored here; they live in config.php only.</p>';
        if ($court !== null) {
            $out .= '<div class="card"><h2>Court order on record</h2><p>A court order is recorded for this workspace, reference <b>' . Helpers::esc((string) $court['setting_value']) . '</b>. The Platform Owner may view business data for this workspace under that order. Ask the Platform Owner to remove it when the order ends.</p></div>';
        }
        $out .= '<div class="card"><h2>Workspace settings</h2><form class="form" method="post" action="staff.php?view=settings">' . Helpers::csrfField()
            . '<input type="hidden" name="action" value="settings_save">'
            . '<label for="set-currency">Currency</label><input id="set-currency" name="currency" type="text" maxlength="10" value="' . Helpers::esc($map['currency'] ?? 'LD') . '">'
            . '<label for="set-hold">Hold minutes</label><input id="set-hold" name="hold_minutes" type="number" min="1" max="60" value="' . Helpers::esc($map['hold_minutes'] ?? '10') . '">'
            . '<label for="set-refund">Refund window, hours before kickoff</label><input id="set-refund" name="refund_hours_before_kickoff" type="number" min="0" value="' . Helpers::esc($map['refund_hours_before_kickoff'] ?? '24') . '">'
            . '<label for="set-pass">Season pass price (L$)</label><input id="set-pass" name="season_pass_price" type="number" step="0.01" min="0" value="' . Helpers::esc($map['season_pass_price'] ?? '3500') . '">'
            . '<label for="set-resale">Resale allowed (1 yes, 0 no)</label><input id="set-resale" name="resale_allowed" type="number" min="0" max="1" value="' . Helpers::esc($map['resale_allowed'] ?? '1') . '">'
            . '<label for="set-transfer">Transfer allowed (1 yes, 0 no)</label><input id="set-transfer" name="transfer_allowed" type="number" min="0" max="1" value="' . Helpers::esc($map['transfer_allowed'] ?? '1') . '">'
            . '<label for="set-rate">US dollar rate, L$ per US$1</label><input id="set-rate" name="usd_rate_ld" type="number" step="0.01" min="0.01" value="' . Helpers::esc($map['usd_rate_ld'] ?? '164.51') . '">'
            . '<p class="muted">Every US$ figure in the staff portal is the Liberian dollar amount divided by this rate. Update it when the Central Bank rate moves, and the US$ figures follow.</p>'
            . '<p><button class="btn" type="submit">Save settings</button></p></form></div>';
        $pending = Database::fetchAll(
            "SELECT * FROM consent_requests WHERE workspace_id = ? ORDER BY created_at DESC LIMIT 20",
            [$wsId]
        );
        $out .= '<div class="card"><h2>Consent requests</h2><p class="muted">When the Platform Owner asks to view this workspace business data, the request appears here. Approve it to unlock the data for them, or decline it to keep it locked. A court order, if recorded, also unlocks it.</p>';
        if ($pending === []) {
            $out .= '<p class="muted">No consent requests.</p>';
        } else {
            $out .= '<div class="table-wrap"><table class="data"><thead><tr><th>Scope</th><th>Status</th><th>Asked</th><th>Decided</th><th></th></tr></thead><tbody>';
            foreach ($pending as $p) {
                $out .= '<tr><td>' . Helpers::esc($p['scope']) . '</td><td>' . Helpers::esc($p['status']) . '</td><td>' . Helpers::esc($p['created_at']) . '</td><td>' . Helpers::esc((string) ($p['decided_at'] ?? '')) . '</td><td>';
                if ($p['status'] === 'pending') {
                    $out .= '<form method="post" action="staff.php?view=settings" style="display:inline">' . Helpers::csrfField()
                        . '<input type="hidden" name="action" value="consent_decide"><input type="hidden" name="request_id" value="' . (int) $p['id'] . '"><input type="hidden" name="decision" value="approved">'
                        . '<button class="btn btn-sm" type="submit">Approve</button></form> '
                        . '<form method="post" action="staff.php?view=settings" style="display:inline">' . Helpers::csrfField()
                        . '<input type="hidden" name="action" value="consent_decide"><input type="hidden" name="request_id" value="' . (int) $p['id'] . '"><input type="hidden" name="decision" value="declined">'
                        . '<button class="btn btn-ghost btn-sm" type="submit">Decline</button></form>';
                }
                $out .= '</td></tr>';
            }
            $out .= '</tbody></table></div>';
        }
        $out .= '</div>';
        return $out;
    }
}
