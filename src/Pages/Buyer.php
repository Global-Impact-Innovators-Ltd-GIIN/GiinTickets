<?php
// GIIN Ticketing System - buyer pages.
// Splash (dark), hub (light), events, gate first buying, seat map,
// 10 minute hold, three field checkout, ticket issue, My Tickets.
// Theme is frozen: dark splash, light hub, dark mode only through the
// toggle. No em dashes or en dashes in this file.

namespace GTS\Pages;

use GTS\Lib\Database;
use GTS\Lib\EmailCodes;
use GTS\Lib\Helpers;
use GTS\Lib\Layout;
use GTS\Lib\Mailer;
use GTS\Lib\Payments;
use GTS\Lib\PhoneCodes;
use GTS\Lib\PlatformSettings;
use GTS\Lib\Qr;
use GTS\Lib\Seats;
use GTS\Lib\TicketCard;
use GTS\Lib\Tickets;

class Buyer
{
    /** Payment method values to the exact labels buyers see. */
    private const PAYMENT_LABELS = [
        'mtn_momo' => 'MTN Mobile Money',
        'orange_momo' => 'Orange Money',
        'other_momo' => 'Other Mobile Money',
        'card' => 'Card',
        'ussd' => 'USSD *156*00#',
    ];

    /**
     * Tickets per order, the enforced limit. The count step clamps to
     * this number, and the event and seat pages state it up front.
     * Change the limit here and every display follows it.
     */
    private const MAX_TICKETS_PER_ORDER = 10;

    /**
     * Payment methods offered at checkout, after the Platform Owner test
     * mode toggles in Settings. MTN, Orange and Card follow their toggle;
     * Other Mobile Money and USSD are always offered.
     */
    private static function offeredPaymentLabels(): array
    {
        $labels = self::PAYMENT_LABELS;
        $toggles = [
            'mtn_momo' => 'pay_mtn_test',
            'orange_momo' => 'pay_orange_test',
            'card' => 'pay_card_test',
        ];
        foreach ($toggles as $method => $key) {
            if ((string) (PlatformSettings::get($key) ?? '1') !== '1') {
                unset($labels[$method]);
            }
        }
        return $labels;
    }

    // ---------- hub, currency and buy flow helpers ----------

    /** One workspace setting value, or null when it is not set. */
    private static function workspaceSetting(string $key): ?string
    {
        $row = Database::fetch(
            "SELECT setting_value FROM settings WHERE workspace_id = ? AND setting_key = ? LIMIT 1",
            [self::chosenWorkspaceId(), $key]
        );
        return $row === null ? null : (string) $row['setting_value'];
    }

    /** Liberian dollars per US$1 for this workspace, 0 when no rate
     * is configured. Prices are stored in L$, US$ is derived from it. */
    private static function workspaceRate(): float
    {
        return (float) (self::workspaceSetting('usd_rate_ld') ?? 0);
    }

    /** One amount in both currencies: "L$500.00 ($3.04)". L$ only
     * when no rate is configured, never a guessed conversion. */
    private static function moneyBoth(float $ld, float $rate): string
    {
        if ($rate <= 0) {
            return Helpers::money($ld);
        }
        return Helpers::money($ld) . ' (' . Helpers::moneyUsd($ld, $rate) . ')';
    }

    /**
     * One amount as a switchable span: the currency toggle flips
     * every .money-dual span on the page between its L$ and US$
     * text. The page shows L$ until the buyer picks US$.
     */
    private static function moneyDual(float $ld, float $rate): string
    {
        $ldText = Helpers::money($ld);
        $usdText = $rate > 0 ? Helpers::moneyUsd($ld, $rate) : $ldText;
        return '<span class="money-dual" data-ld="' . Helpers::esc($ldText) . '" data-usd="' . Helpers::esc($usdText) . '">' . Helpers::esc($ldText) . '</span>';
    }

    /** "2026/27" reads "2026/2027" on screen. A season already in
     * long form is left alone. */
    private static function seasonLabel(?string $season): string
    {
        if ($season === null || $season === '') {
            return '';
        }
        if (preg_match('/^(\d{4})\/(\d{2})$/', $season, $m)) {
            return $m[1] . '/' . (2000 + (int) $m[2]);
        }
        return $season;
    }

    /** League of the next published game: the tournament the hero
     * and the About section name. Null when nothing is published. */
    private static function heroLeague(): ?array
    {
        return Database::fetch(
            "SELECT l.name, l.season FROM games g JOIN leagues l ON l.id = g.league_id"
            . " WHERE g.status = 'published' AND l.status = 'published' AND g.workspace_id = ? ORDER BY g.starts_at LIMIT 1",
            [self::chosenWorkspaceId()]
        );
    }

    /** Live hero counts: distinct game days and county teams. */
    private static function heroCounts(): array
    {
        $days = (int) Database::fetchColumn(
            "SELECT COUNT(DISTINCT DATE(g.starts_at)) FROM games g JOIN leagues l ON l.id = g.league_id"
            . " WHERE g.status = 'published' AND l.status = 'published' AND g.workspace_id = ?",
            [self::chosenWorkspaceId()]
        );
        $teams = (int) Database::fetchColumn(
            "SELECT COUNT(*) FROM flags WHERE code <> 'SLE'"
        );
        return ['days' => $days, 'teams' => $teams];
    }

    /**
     * Hero for the hub: the stadium photo under a dark overlay, the
     * season, the tournament title, live game day and team counts,
     * and two calls to action. Shown only when the workspace has a
     * published game; a workspace with no games keeps the plain hub.
     */
    private static function hubHero(): string
    {
        $league = self::heroLeague();
        if ($league === null) {
            return '';
        }
        $counts = self::heroCounts();
        $season = self::seasonLabel($league['season'] ?? null);
        $days = $counts['days'];
        $teams = $counts['teams'];
        return '<section class="hub-hero" aria-label="' . Helpers::esc($league['name']) . '">'
            . '<img class="hub-hero-img" src="assets/img/stadium-hero.jpg" alt="SKD Sports Complex under floodlights at night">'
            . '<div class="hub-hero-overlay"></div>'
            . '<div class="hub-hero-content">'
            . ($season !== '' ? '<p class="hero-season">Season ' . Helpers::esc($season) . '</p>' : '')
            . '<h2 class="hero-title">' . Helpers::esc($league['name']) . '</h2>'
            . '<p class="hero-pills">'
            . '<span class="hero-pill">' . $days . ' game day' . ($days === 1 ? '' : 's') . '</span>'
            . '<span class="hero-pill">' . $teams . ' teams</span>'
            . '</p>'
            . '<p class="hero-ctas">'
            . '<a class="btn btn-red" href="index.php?page=events" data-tip="See the games and buy tickets">Get tickets</a> '
            . '<a class="btn btn-outline-light" href="#teams" data-tip="See all the county teams">Meet the teams</a>'
            . '</p>'
            . '</div>'
            . '</section>';
    }

    /**
     * Teams section for the hub: every Liberian county with its flag
     * and its next fixture from the published games. A county with no
     * upcoming fixture shows no Next line, never an invented one.
     * Shown only when the workspace has a published game.
     */
    private static function teamsSection(): string
    {
        if (self::heroLeague() === null) {
            return '';
        }
        $counties = Database::fetchAll(
            "SELECT code, name FROM flags WHERE code <> 'SLE' ORDER BY name"
        );
        if (empty($counties)) {
            return '';
        }
        $upcoming = Database::fetchAll(
            "SELECT g.* FROM games g JOIN leagues l ON l.id = g.league_id"
            . " WHERE g.status = 'published' AND l.status = 'published' AND g.workspace_id = ? AND g.starts_at >= ? ORDER BY g.starts_at",
            [self::chosenWorkspaceId(), Database::now()]
        );
        $nextByCounty = [];
        foreach ($upcoming as $game) {
            foreach ([(string) $game['home_team'], (string) $game['away_team']] as $team) {
                if (!isset($nextByCounty[$team])) {
                    $nextByCounty[$team] = $game;
                }
            }
        }
        $cards = '';
        foreach ($counties as $county) {
            $name = (string) $county['name'];
            $flag = Layout::flagBadge((string) $county['code']);
            $next = $nextByCounty[$name] ?? null;
            $nextLine = '';
            if ($next !== null) {
                $when = date('D j M, g:i A', strtotime($next['starts_at']));
                $nextLine = '<span class="team-next">Next: <a href="index.php?page=game&amp;game_id=' . (int) $next['id'] . '" data-tip="See this game">'
                    . Helpers::esc($next['home_team']) . ' vs ' . Helpers::esc($next['away_team']) . ', ' . Helpers::esc($when) . '</a></span>';
            }
            $cards .= '<div class="team-card" data-county="' . Helpers::esc($name) . '">'
                . '<span class="team-flag">' . $flag . '</span>'
                . '<span class="team-name">' . Helpers::esc($name) . '</span>'
                . $nextLine
                . '</div>';
        }
        return '<section id="teams" class="teams-section" aria-label="Meet the teams">'
            . '<h2>Meet the teams</h2>'
            . '<p class="muted">' . count($counties) . ' counties, each with its next game.</p>'
            . '<div class="teams-grid">' . $cards . '</div>'
            . '</section>';
    }

    /**
     * About section for the hub, from the workspace setting
     * about_text. No setting means no section, never a guess at
     * what the workspace is about.
     */
    private static function aboutSection(): string
    {
        $text = self::workspaceSetting('about_text');
        if ($text === null || trim($text) === '') {
            return '';
        }
        $league = self::heroLeague();
        $heading = $league !== null ? 'About ' . $league['name'] : 'About';
        return '<section class="card about-section" aria-label="About">'
            . '<h2>' . Helpers::esc($heading) . '</h2>'
            . '<p>' . Helpers::esc($text) . '</p>'
            . '</section>';
    }

    /**
     * Sponsor strip for the hub: the workspace sponsor, logo and
     * name, only when a sponsor is configured. No sponsor means no
     * strip, never an invented one.
     */
    private static function sponsorSection(): string
    {
        $name = self::workspaceSetting('sponsor_name');
        if ($name === null || trim($name) === '') {
            return '';
        }
        $logo = self::workspaceSetting('sponsor_logo');
        $mark = ($logo !== null && trim($logo) !== '')
            ? '<img class="sponsor-logo" src="' . Helpers::esc($logo) . '" alt="' . Helpers::esc($name) . ' logo">'
            : '';
        return '<section class="card sponsor-strip" aria-label="Partners">'
            . '<h2>Partners</h2>'
            . '<p class="sponsor-line">' . $mark . '<span>' . Helpers::esc($name) . '</span></p>'
            . '</section>';
    }

    /**
     * Event details as a horizontal strip of chips: date, kickoff,
     * gates open when the time is known, venue with Get directions,
     * and the organiser. The same strip repeats on the seat picking
     * and checkout pages, so the buyer sees the details while buying.
     */
    private static function eventInfoStrip(array $game): string
    {
        $venueName = (string) ($game['venue_name'] ?? '');
        $venueCity = (string) ($game['venue_city'] ?? '');
        $venueLabel = trim($venueName . ($venueCity !== '' ? ', ' . $venueCity : ''));
        $directions = 'https://www.google.com/maps/search/?api=1&query=' . urlencode($venueLabel);
        $ws = self::workspaceForGame($game);
        $organiser = $ws !== null ? (string) $ws['name'] : '';
        $date = date('D, j M Y', strtotime($game['starts_at']));
        $time = date('g:i A', strtotime($game['starts_at']));
        $chips = '<span class="info-chip">' . Layout::icon('calendar') . Helpers::esc($date) . '</span>'
            . '<span class="info-chip">' . Layout::icon('clock') . 'Kickoff ' . Helpers::esc($time) . '</span>';
        if (!empty($game['gates_open_at'])) {
            $chips .= '<span class="info-chip">' . Layout::icon('gate') . 'Gates open ' . Helpers::esc(date('g:i A', strtotime($game['gates_open_at']))) . '</span>';
        }
        $chips .= '<span class="info-chip">' . Layout::icon('venue') . Helpers::esc($venueLabel)
            . ' <a href="' . Helpers::esc($directions) . '" target="_blank" rel="noopener" data-tip="Open this venue in Google Maps">Get directions</a></span>';
        if ($organiser !== '') {
            $chips .= '<span class="info-chip">' . Layout::icon('users') . Helpers::esc($organiser) . '</span>';
        }
        return '<div class="info-strip" aria-label="Event details">' . $chips . '</div>';
    }

    /**
     * The four buy steps: Seats, Details, Pay, Done. The step the
     * buyer is on is active, earlier steps are done. The game, side,
     * count and seats pages are step 1, checkout is step 2, waiting
     * for payment is step 3, the issued ticket is step 4.
     */
    private static function buySteps(int $current): string
    {
        $steps = ['Seats', 'Details', 'Pay', 'Done'];
        $out = '<ol class="buy-steps" aria-label="Buy steps">';
        foreach ($steps as $i => $label) {
            $n = $i + 1;
            $cls = $n < $current ? ' class="done"' : ($n === $current ? ' class="active"' : '');
            $out .= '<li' . $cls . '>' . Helpers::esc($label) . '</li>';
        }
        return $out . '</ol>';
    }

    /**
     * L$ and US$ toggle for the seat picking and checkout pages.
     * Prices are stored in L$; the toggle flips every .money-dual
     * amount on the page to US$ at the workspace rate. No rate means
     * no toggle, and amounts stay in L$ only.
     */
    private static function currencyToggle(float $rate): string
    {
        if ($rate <= 0) {
            return '';
        }
        return '<div class="currency-toggle" role="group" aria-label="Currency">'
            . '<span class="muted">Prices in</span>'
            . '<button type="button" data-currency="LD" class="active" data-tip="Show prices in Liberian dollars">L$</button>'
            . '<button type="button" data-currency="USD" data-tip="Show prices in US dollars">$</button>'
            . '<span class="muted">US$ at L$' . number_format($rate, 2) . ' per $1</span>'
            . '</div>';
    }

    /** Absolute link to one game, for the Share button. */
    private static function eventUrl(int $gameId): string
    {
        $base = rtrim((string) (gts_config('base_url') ?? ''), '/');
        return $base . '/index.php?page=game&game_id=' . $gameId;
    }

    /** The per order ticket limit, stated up front. The number is
     * the enforced limit, read from the same constant the count step
     * clamps to. */
    private static function limitNote(): string
    {
        return '<p class="muted">Up to ' . self::MAX_TICKETS_PER_ORDER . ' tickets per order.</p>';
    }

    /** True when this request came in on the console host (console.gts.giin.co.rw). */
    private static function isConsoleHost(): bool
    {
        $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
        return str_starts_with($host, 'console.');
    }

    /** Main dispatch. Returns the full page HTML. */
    public static function handle(): string
    {
        $page = Helpers::get('page', '');
        if ($page === '') {
            $page = 'splash';
        }
        // On the console host there is no buyer hub: the splash leads to
        // the Platform Owner sign in, and any other buyer page goes
        // straight there. The sign in lives in public/console.php.
        if (self::isConsoleHost() && $page !== 'splash') {
            Helpers::redirect('console.php');
        }
        if ($page === 'rotating') {
            self::rotatingJson();
        }
        if ($page === 'availability') {
            self::availabilityJson();
        }
        // No workspace picked yet: the fan must pick one first, except
        // on the splash, the picker and the pick action itself. The
        // rotating code endpoint needs no workspace either.
        if (!in_array($page, ['splash', 'picker', 'pick', 'rotating'], true) && self::chosenWorkspaceId() <= 0) {
            Helpers::flash('info', 'Pick where you are going first.');
            Helpers::redirect('index.php?page=picker');
        }
        if (Helpers::isPost()) {
            self::handlePost();
        }
        return match ($page) {
            'splash' => self::splash(),
            'picker' => self::picker(),
            'pick' => self::pickPage(),
            'hub', 'home' => self::hub(),
            'events' => self::events(),
            'game' => self::gamePage(),
            'side' => self::sidePage(),
            'count' => self::countPage(),
            'seats' => self::seatsPage(),
            'checkout' => self::checkoutPage(),
            'pending' => self::pendingPage(),
            'issued' => self::issuedPage(),
            'mytickets', 'myticket' => self::myTicketsPage(),
            default => self::hub(),
        };
    }

    /** JSON endpoint for the rotating gate code. No page reload needed. */
    private static function rotatingJson(): void
    {
        header('Content-Type: application/json');
        $code = trim(Helpers::get('code', ''));
        $ticket = $code === '' ? null : Database::fetch(
            "SELECT * FROM tickets WHERE ticket_code = ? LIMIT 1",
            [$code]
        );
        if ($ticket === null || !in_array($ticket['status'], ['valid', 'used'], true)) {
            http_response_code(404);
            echo json_encode(['error' => 'Ticket not found.']);
            exit;
        }
        echo json_encode([
            'ticket_code' => $ticket['ticket_code'],
            'code' => Tickets::rotatingCode($ticket),
        ]);
        exit;
    }

    // ---------- shared data ----------

    /** The workspace the fan picked for this session, or null before picking. */
    private static function workspace(): ?array
    {
        $id = self::chosenWorkspaceId();
        if ($id <= 0) {
            return null;
        }
        return Database::fetch("SELECT * FROM workspaces WHERE id = ? LIMIT 1", [$id]);
    }

    /** Id of the workspace the fan picked for this session, 0 before picking. */
    public static function chosenWorkspaceId(): int
    {
        return (int) ($_SESSION['gts_ws_id'] ?? 0);
    }

    /**
     * Pick a workspace for this fan session. Only an active workspace
     * can be picked. Seats held in another workspace never carry over:
     * the buy state is cleared when the workspace changes, so a hold
     * made in one workspace cannot be paid for in another.
     */
    public static function setWorkspace(int $id): ?array
    {
        $row = $id > 0 ? Database::fetch(
            "SELECT * FROM workspaces WHERE id = ? AND status = 'active' LIMIT 1",
            [$id]
        ) : null;
        if ($row === null) {
            return null;
        }
        if (self::chosenWorkspaceId() !== (int) $row['id']) {
            $_SESSION['gts_buy'] = [];
            unset($_SESSION['gts_checkout']);
        }
        $_SESSION['gts_ws_id'] = (int) $row['id'];
        return $row;
    }

    /** Active workspaces for the fan picker, in name order. */
    private static function activeWorkspaces(): array
    {
        return Database::fetchAll("SELECT * FROM workspaces WHERE status = 'active' ORDER BY name");
    }

    /** Workspace row for a game, for the ticket header seal and name. */
    private static function workspaceForGame(array $game): ?array
    {
        $id = (int) ($game['workspace_id'] ?? 0);
        if ($id <= 0) {
            return self::workspace();
        }
        $row = Database::fetch("SELECT * FROM workspaces WHERE id = ? LIMIT 1", [$id]);
        return $row ?? self::workspace();
    }

    /**
     * Published games of the workspace the fan picked, nothing from
     * any other workspace. Before a workspace is picked there is
     * nothing to list, so the fan cannot see another workspace's games.
     */
    private static function publishedGames(?string $date = null, ?string $sport = null): array
    {
        $wsId = self::chosenWorkspaceId();
        if ($wsId <= 0) {
            return [];
        }
        $sql = "SELECT g.*, l.name AS league_name, v.name AS venue_name, v.city AS venue_city"
            . " FROM games g JOIN leagues l ON l.id = g.league_id"
            . " JOIN venues v ON v.id = g.venue_id"
            . " WHERE g.status = 'published' AND l.status = 'published' AND g.workspace_id = ?";
        $params = [$wsId];
        if ($date !== null && $date !== '') {
            $sql .= " AND DATE(g.starts_at) = ?";
            $params[] = $date;
        }
        if ($sport !== null && $sport !== '') {
            $sql .= " AND g.sport = ?";
            $params[] = $sport;
        }
        $sql .= " ORDER BY g.starts_at";
        return Database::fetchAll($sql, $params);
    }

    private static function gameRow(int $gameId): ?array
    {
        return Database::fetch(
            "SELECT g.*, l.name AS league_name, v.name AS venue_name, v.id AS venue_id, v.city AS venue_city"
            . " FROM games g JOIN leagues l ON l.id = g.league_id"
            . " JOIN venues v ON v.id = g.venue_id"
            . " WHERE g.id = ? AND g.status = 'published' AND l.status = 'published' AND g.workspace_id = ? LIMIT 1",
            [$gameId, self::chosenWorkspaceId()]
        );
    }

    private static function venueFor(array $game): array
    {
        $venue = Database::fetch("SELECT * FROM venues WHERE id = ? LIMIT 1", [(int) $game['venue_id']]);
        return $venue ?? ['id' => 0, 'name' => $game['venue_name'] ?? 'SKD Sports Complex'];
    }

    private static function gameSections(int $gameId): array
    {
        return Database::fetchAll(
            "SELECT gs.*, s.name AS section_name FROM game_sections gs"
            . " JOIN sections s ON s.id = gs.section_id WHERE gs.game_id = ? ORDER BY s.sort",
            [$gameId]
        );
    }

    private static function buyState(): array
    {
        return $_SESSION['gts_buy'] ?? [];
    }

    private static function saveBuyState(array $state): void
    {
        $_SESSION['gts_buy'] = $state;
    }

    private static function buyerEmail(): string
    {
        return (string) ($_SESSION['gts_buyer_email'] ?? '');
    }

    private static function buyerPhone(): string
    {
        return (string) ($_SESSION['gts_buyer_phone'] ?? '');
    }

    /**
     * The guest wallet. The phone number or the email is the key: the
     * wallet is open when this device bought a ticket (checkout unlocks
     * it at once) or when the buyer proved the number or the email with
     * a one time code by WhatsApp or by email.
     */
    private static function walletPhone(): string
    {
        if (!empty($_SESSION['gts_wallet_verified']) && !empty($_SESSION['gts_wallet_phone'])) {
            return (string) $_SESSION['gts_wallet_phone'];
        }
        return '';
    }

    private static function walletEmail(): string
    {
        if (!empty($_SESSION['gts_wallet_verified']) && !empty($_SESSION['gts_wallet_email'])) {
            return (string) $_SESSION['gts_wallet_email'];
        }
        return '';
    }

    /** 'phone', 'email', or '' when the wallet is closed. */
    private static function walletChannel(): string
    {
        if (self::walletPhone() !== '') {
            return 'phone';
        }
        if (self::walletEmail() !== '') {
            return 'email';
        }
        return '';
    }

    private static function unlockWallet(string $phone): void
    {
        $phone = PhoneCodes::normalize($phone);
        $_SESSION['gts_wallet_phone'] = $phone;
        $_SESSION['gts_wallet_verified'] = true;
        $_SESSION['gts_buyer_phone'] = $phone;
    }

    private static function unlockWalletEmail(string $email): void
    {
        $email = EmailCodes::normalize($email);
        $_SESSION['gts_wallet_email'] = $email;
        $_SESSION['gts_wallet_verified'] = true;
        $_SESSION['gts_buyer_email'] = $email;
    }

    private static function lockWallet(): void
    {
        unset($_SESSION['gts_wallet_phone'], $_SESSION['gts_wallet_email'], $_SESSION['gts_wallet_verified'], $_SESSION['gts_wallet_code_sent_to'], $_SESSION['gts_wallet_code_channel']);
    }

    private static function myTicketCount(): int
    {
        $phone = self::walletPhone();
        $email = self::walletEmail();
        if ($phone === '' && $email === '') {
            return 0;
        }
        return (int) Database::fetchColumn(
            "SELECT COUNT(*) FROM tickets t JOIN orders o ON o.id = t.order_id JOIN games g ON g.id = o.game_id"
            . " WHERE (o.buyer_phone = ? OR o.buyer_email = ?) AND t.status = 'valid' AND g.workspace_id = ?",
            [$phone, $email, self::chosenWorkspaceId()]
        );
    }

    private static function offlineNote(): string
    {
        return '<p class="muted" data-tip="Gate staff can check tickets without internet">Gate staff can validate tickets offline with the printed manifest.</p>';
    }

    /** Maintenance notice, shown while the Platform Owner paused sales. */
    private static function maintenanceBanner(): string
    {
        if (!PlatformSettings::isMaintenance()) {
            return '';
        }
        return '<div class="flash flash-error">' . Helpers::esc(PlatformSettings::maintenanceMessage()) . '</div>';
    }

    private static function bottomNav(string $active): string
    {
        $count = self::myTicketCount();
        $badge = $count > 0 ? '<span class="badge-count">' . $count . '</span>' : '';
        $link = function (string $page, string $icon, string $label, string $extra = '') use ($active): string {
            $cls = $active === $page ? ' class="active"' : '';
            return '<a href="index.php?page=' . $page . '"' . $cls . ' data-tip="' . Helpers::esc($label) . '">'
                . Layout::icon($icon) . '<span>' . Helpers::esc($label) . $extra . '</span></a>';
        };
        return '<nav class="bottom-nav">'
            . $link('hub', 'home', 'Home')
            . $link('events', 'calendar', 'Events')
            . $link('events', 'ticket', 'Buy Tickets')
            . $link('mytickets', 'users', 'My Ticket', $badge)
            . '</nav>';
    }

    private static function wrap(string $title, string $body, string $backUrl, string $activeNav): string
    {
        return Layout::page($title, self::workspace(), Layout::flashes() . $body, $backUrl, 'Back')
            . self::bottomNav($activeNav);
    }

    // ---------- rotating gate code ----------

    /** Rotating code block shown BELOW the ticket card, never inside it. */
    public static function rotatingBlock(array $ticket): string
    {
        $code = Tickets::rotatingCode($ticket);
        return '<div class="card" data-tip="Gate code, changes every minute">'
            . '<p><strong>Gate code</strong></p>'
            . '<p style="font-size:28px;letter-spacing:4px;font-weight:800;margin:4px 0;"'
            . ' data-rotating-code="' . Helpers::esc($ticket['ticket_code']) . '">'
            . Helpers::esc($code) . '</p>'
            . '<p class="muted">This code changes every minute. A screenshot of this ticket goes stale.</p>'
            . '</div>';
    }

    /** Polls the rotating code endpoint every 30 seconds, no reload. */
    public static function rotatingScript(): string
    {
        return '<script>(function(){function refresh(){document.querySelectorAll("[data-rotating-code]").forEach(function(el){var code=el.getAttribute("data-rotating-code");fetch("index.php?page=rotating&code="+encodeURIComponent(code)).then(function(r){return r.json();}).then(function(d){if(d.code){el.textContent=d.code;}}).catch(function(){});});}setInterval(refresh,30000);})();</script>';
    }

    // ---------- splash and hub ----------

    public static function splash(): string
    {
        $name = 'GIIN Ticketing System';
        $letters = '';
        $delay = 0.0;
        $len = strlen($name);
        for ($i = 0; $i < $len; $i++) {
            $ch = $name[$i];
            if ($ch === ' ') {
                $letters .= '<span style="animation-delay:' . number_format($delay, 2) . 's">&nbsp;</span>';
            } else {
                $letters .= '<span style="animation-delay:' . number_format($delay, 2) . 's">' . Helpers::esc($ch) . '</span>';
            }
            $delay += 0.06;
        }
        // On the console host the splash leads to the Platform Owner sign
        // in, not to the fan workspace picker. Both the timer and the tap
        // go to the same place.
        $next = self::isConsoleHost() ? 'console.php' : 'index.php?page=picker';
        $body = '<main class="splash" id="splash" data-tip="Tap to continue">'
            . '<div class="splash-rings"><img src="assets/img/giin-tickets-logo.svg" alt="GIIN Tickets logo" class="splash-logo"></div>'
            . '<h1 class="splash-name">' . $letters . '</h1>'
            . '</main>'
            . '<script>setTimeout(function(){window.location.href="' . $next . '";},2800);'
            . 'document.getElementById("splash").addEventListener("click",function(){window.location.href="' . $next . '";});</script>'
            . '</body></html>';
        return Layout::head('GIIN Ticketing System', '', 'dark') . $body;
    }

    // ---------- workspace picker ----------

    /**
     * Where are you going? The fan picks a workspace after the splash.
     * Every workspace the system has is listed here, each with its logo
     * and name. This list is the only public list of workspaces: the
     * Rent a Workspace page still shows no existing workspaces.
     */
    public static function picker(): string
    {
        $workspaces = self::activeWorkspaces();
        $current = self::workspace();
        $body = '<h1>Where are you going?</h1>'
            . Layout::flashes()
            . '<p class="muted">Pick where you are going.</p>';
        if ($current !== null) {
            $body .= '<div class="card"><p><strong>You are in ' . Helpers::esc($current['name']) . '.</strong></p>'
                . '<p><a class="btn" href="index.php?page=hub" data-tip="Continue in this workspace">Continue to ' . Helpers::esc($current['name']) . '</a></p></div>';
        }
        if (empty($workspaces)) {
            $body .= '<p class="muted">No workspaces are open yet. Check back soon.</p>';
        } else {
            $body .= '<div class="ws-list">';
            foreach ($workspaces as $ws) {
                $logo = !empty($ws['logo_path'])
                    ? '<img class="ws-card-logo" src="' . Helpers::esc($ws['logo_path']) . '" alt="' . Helpers::esc($ws['name']) . ' logo">'
                    : '<span class="ws-card-initial">' . Helpers::esc(substr((string) $ws['name'], 0, 1)) . '</span>';
                $isCurrent = $current !== null && (int) $current['id'] === (int) $ws['id'];
                $body .= '<a class="ws-card" href="index.php?page=pick&amp;ws=' . (int) $ws['id'] . '" data-tip="Go to ' . Helpers::esc($ws['name']) . '">'
                    . $logo
                    . '<span class="ws-card-name">' . Helpers::esc($ws['name']) . '</span>'
                    . ($isCurrent ? '<span class="pill pill-green">You are here</span>' : '<span class="ws-card-go">Go &rarr;</span>')
                    . '</a>';
            }
            $body .= '</div>';
        }
        return Layout::page('Where are you going?', null, $body, 'index.php?page=splash', 'Back');
    }

    /** Tap a workspace on the picker: enter that workspace's hub. */
    public static function pickPage(): string
    {
        $ws = self::setWorkspace(Helpers::getInt('ws', 0));
        if ($ws === null) {
            Helpers::flash('error', 'Pick a workspace from the list.');
            Helpers::redirect('index.php?page=picker');
        }
        Helpers::redirect('index.php?page=hub');
        return '';
    }

    public static function hub(): string
    {
        $count = self::myTicketCount();
        $badge = $count > 0 ? ' <span class="badge-count">' . $count . '</span>' : '';
        $body = '<h1>' . Helpers::esc(PlatformSettings::platformName()) . '</h1>'
            . self::maintenanceBanner()
            . self::hubHero()
            . '<div class="hub">'
            . '<a class="tile" href="index.php?page=hub" data-tip="Home"><span>' . Layout::icon('home') . '</span><b>Home</b></a>'
            . '<a class="tile" href="index.php?page=events" data-tip="See all matches"><span>' . Layout::icon('calendar') . '</span><b>Events</b></a>'
            . '<a class="tile tile-buy" href="index.php?page=events&amp;buy=1" data-tip="Buy tickets for a match"><span>' . Layout::icon('ticket') . '</span><b>Buy Tickets</b></a>'
            . '<a class="tile" href="index.php?page=mytickets" data-tip="Your tickets"><span>' . Layout::icon('users') . '</span><b>My Ticket' . $badge . '</b></a>'
            . '</div>'
            . '<p><a href="index.php?page=picker" data-tip="Go back to the workspace list and pick a different workspace">Switch workspace</a></p>'
            . self::teamsSection()
            . self::aboutSection()
            . self::sponsorSection()
            . self::offlineNote();
        return self::wrap('Home', $body, 'index.php?page=splash', 'hub');
    }

    // ---------- events ----------

    public static function events(): string
    {
        $date = Helpers::get('date', '');
        $buying = Helpers::get('buy', '') !== '';
        $sport = Helpers::get('sport', 'all');
        if (!in_array($sport, ['all', 'kickball', 'football'], true)) {
            $sport = 'all';
        }
        $sportParam = $sport !== 'all' ? '&amp;sport=' . $sport : '';
        $dateParam = $date !== '' ? '&amp;date=' . Helpers::esc($date) : '';
        $datesSql = "SELECT DISTINCT DATE(g.starts_at) AS d FROM games g JOIN leagues l ON l.id = g.league_id"
            . " WHERE g.status = 'published' AND l.status = 'published' AND g.workspace_id = ?";
        $datesParams = [self::chosenWorkspaceId()];
        if ($sport !== 'all') {
            $datesSql .= " AND g.sport = ?";
            $datesParams[] = $sport;
        }
        $dates = Database::fetchAll($datesSql . " ORDER BY d", $datesParams);
        $chips = '<p><a class="date-chip' . ($date === '' ? ' active' : '') . '" href="index.php?page=events' . $sportParam . '" data-tip="All dates">All dates</a> ';
        foreach ($dates as $row) {
            $d = $row['d'];
            $label = date('D j M', strtotime($d));
            $chips .= '<a class="date-chip' . ($date === $d ? ' active' : '') . '" href="index.php?page=events&amp;date=' . Helpers::esc($d) . $sportParam . '" data-tip="Games on ' . Helpers::esc($label) . '">' . Helpers::esc($label) . '</a> ';
        }
        $chips .= '</p>';
        // Sport toggle: All, Kickball, Football. The chosen filter
        // stays visible, and stays in the link when a date is picked.
        $toggle = '<p class="sport-toggle" role="group" aria-label="Sport">'
            . '<a class="date-chip' . ($sport === 'all' ? ' active' : '') . '" href="index.php?page=events' . $dateParam . '" data-tip="All sports">All</a> '
            . '<a class="date-chip' . ($sport === 'kickball' ? ' active' : '') . '" href="index.php?page=events&amp;sport=kickball' . $dateParam . '" data-tip="Kickball games only">Kickball</a> '
            . '<a class="date-chip' . ($sport === 'football' ? ' active' : '') . '" href="index.php?page=events&amp;sport=football' . $dateParam . '" data-tip="Football games only">Football</a>'
            . '</p>';
        $games = self::publishedGames($date === '' ? null : $date, $sport === 'all' ? null : $sport);
        $cards = '';
        foreach ($games as $game) {
            $cards .= self::gameCard($game);
        }
        if ($cards === '') {
            $empty = $sport !== 'all'
                ? 'No ' . $sport . ' games on this date yet. Check back soon.'
                : 'No published games on this date yet. Check back soon.';
            $cards = '<p class="muted">' . $empty . '</p>';
        } else {
            $cards = '<div class="game-grid">' . $cards . '</div>';
        }
        $body = '<h1>' . ($buying ? 'Buy Tickets' : 'Events') . '</h1>'
            . self::maintenanceBanner()
            . $toggle . $chips . $cards;
        return self::wrap($buying ? 'Buy Tickets' : 'Events', $body, 'index.php?page=hub', 'events');
    }

    private static function gameCard(array $game): string
    {
        $rate = self::workspaceRate();
        $sections = self::gameSections((int) $game['id']);
        $from = 0.0;
        foreach ($sections as $s) {
            $from = $from === 0.0 ? (float) $s['price'] : min($from, (float) $s['price']);
        }
        $avail = Seats::gameAvailability((int) $game['id'], (int) $game['venue_id']);
        $left = (int) $avail['available'];
        $when = date('l, j F Y', strtotime($game['starts_at']));
        $time = date('g:i A', strtotime($game['starts_at']));
        $badge = date('D j M', strtotime($game['starts_at']));
        $venue = Helpers::esc($game['venue_name']) . (!empty($game['venue_city']) ? ', ' . Helpers::esc($game['venue_city']) : '');
        // Media: the game photo when one is set, else a blue band
        // with the two flags. The date badge overlaps the top of it.
        if (!empty($game['photo_path'])) {
            $media = '<img class="game-photo" src="' . Helpers::esc($game['photo_path']) . '" alt="' . Helpers::esc($game['home_team']) . ' vs ' . Helpers::esc($game['away_team']) . '">';
        } else {
            $media = '<span class="game-media-fallback"><span>' . Layout::flagBadge((string) ($game['home_flag'] ?? '')) . '</span><span class="game-media-vs">vs</span><span>' . Layout::flagBadge((string) ($game['away_flag'] ?? '')) . '</span></span>';
        }
        $leftText = $left > 0 ? number_format($left) . ' tickets left' : 'Sold out';
        return '<a class="card game-card" href="index.php?page=game&amp;game_id=' . (int) $game['id'] . '" data-tip="Buy tickets for this game">'
            . '<span class="game-card-media">' . $media . '<span class="game-date-badge">' . Helpers::esc($badge) . '</span></span>'
            . '<span class="pill">' . Helpers::esc($game['league_name']) . ' - ' . Helpers::esc($game['stage']) . '</span>'
            . '<span class="teams"><span>' . Layout::flagBadge((string) ($game['home_flag'] ?? '')) . ' ' . Helpers::esc($game['home_team']) . '</span>'
            . '<span>vs</span>'
            . '<span>' . Helpers::esc($game['away_team']) . ' ' . Layout::flagBadge((string) ($game['away_flag'] ?? '')) . '</span></span>'
            . '<span class="meta-row">'
            . '<span>' . Layout::icon('calendar') . Helpers::esc($when) . '</span>'
            . '<span>' . Layout::icon('clock') . Helpers::esc($time) . '</span>'
            . '<span>' . Layout::icon('venue') . $venue . '</span>'
            . '</span>'
            . '<span class="game-card-foot">'
            . '<span class="game-left">' . Helpers::esc($leftText) . '</span>'
            . '<span class="game-from">From ' . self::moneyBoth($from, $rate) . '</span>'
            . '</span>'
            . '<span class="btn btn-sm game-card-btn">Choose seats</span>'
            . '</a>';
    }

    /**
     * The four sides of the stadium, in the corrected layout: VIP stand
     * and grandstand north with the main entrance, Popular Stand east,
     * Around the Field south, grandstand and the scoreboard west.
     */
    private static function stadiumSides(): array
    {
        return [
            'north' => ['label' => 'North', 'stands' => 'VIP Stand and Grandstand', 'note' => 'Main entrance'],
            'east' => ['label' => 'East', 'stands' => 'Popular Stand', 'note' => ''],
            'south' => ['label' => 'South', 'stands' => 'Around the Field', 'note' => ''],
            'west' => ['label' => 'West', 'stands' => 'Grandstand and Around the Field', 'note' => 'Scoreboard'],
        ];
    }

    /** Gate cards for a list of gate summary rows, in gate number order. */
    private static function gateCardsHtml(array $game, array $rows): string
    {
        $rate = self::workspaceRate();
        $cards = '<div class="gate-grid">';
        foreach ($rows as $row) {
            $gate = $row['gate'];
            $available = (int) $row['available'];
            $perSeat = Tickets::priceFor((int) $game['id'], (int) $gate['section_id'], 'around_field');
            $line = '<span class="gate-line"><span class="gatelab">Gate</span><span class="gatenum">' . (int) $gate['gate_number'] . '</span></span>'
                . '<span class="gate-details"><b>' . number_format((int) $gate['seat_count']) . ' seats</b><br>'
                . Helpers::esc($gate['section_name']) . '<br>'
                . '<span class="gate-price">From ' . self::moneyDual($perSeat, $rate) . ' per seat</span><br>'
                . $available . ' available</span>';
            if ($available <= 0) {
                $cards .= '<span class="gate-card" data-tip="This gate is full">' . $line . '<br><span class="pill pill-red">Full</span></span>';
            } else {
                $cards .= '<a class="gate-card" href="index.php?page=count&amp;game_id=' . (int) $game['id'] . '&amp;gate_id=' . (int) $gate['id'] . '" data-tip="Pick Gate ' . (int) $gate['gate_number'] . '">' . $line . '</a>';
            }
        }
        $cards .= '</div>';
        return $cards;
    }

    /**
     * Stadium map for a game: the real SKD from above, with a tappable
     * zone over each stand and live seat counts that refresh in place.
     * The aerial photo is the Esri and Maxar satellite view of the real
     * stadium, north up, cropped to the bowl. If the photo cannot load,
     * the drawn diagram below it takes over instead.
     */
    private static function stadiumMapHtml(array $game, array $summary): string
    {
        $bySide = [];
        foreach ($summary as $row) {
            $side = (string) ($row['gate']['side'] ?? '');
            if (!isset($bySide[$side])) {
                $bySide[$side] = ['gates' => [], 'seats' => 0, 'available' => 0];
            }
            $bySide[$side]['gates'][] = (int) $row['gate']['gate_number'];
            $bySide[$side]['seats'] += (int) $row['total'];
            $bySide[$side]['available'] += (int) $row['available'];
        }
        $sides = self::stadiumSides();
        $gateRange = function (string $side) use ($bySide): string {
            $gates = $bySide[$side]['gates'] ?? [];
            sort($gates);
            return $gates === [] ? 'No gates' : 'Gates ' . $gates[0] . ' to ' . $gates[count($gates) - 1];
        };
        // Fixed geometry for the 480 by 520 aerial crop, north up. Each
        // path is a ring sector over one stand: outer arc, inner arc back.
        $paths = [
            'north' => 'M 121.9 110.0 A 160 222 0 0 1 348.1 110.0 L 323.4 138.3 A 125 182 0 0 0 146.6 138.3 Z',
            'east' => 'M 348.1 110.0 A 160 222 0 0 1 348.1 424.0 L 323.4 395.7 A 125 182 0 0 0 323.4 138.3 Z',
            'south' => 'M 348.1 424.0 A 160 222 0 0 1 121.9 424.0 L 146.6 395.7 A 125 182 0 0 0 323.4 395.7 Z',
            'west' => 'M 121.9 424.0 A 160 222 0 0 1 121.9 110.0 L 146.6 138.3 A 125 182 0 0 0 146.6 395.7 Z',
        ];
        // Label pill centres: middle of each stand band.
        $labels = [
            'north' => [235, 65],
            'east' => [378, 267],
            'south' => [235, 469],
            'west' => [92, 267],
        ];
        $zone = function (string $side) use ($game, $bySide, $sides, $gateRange, $paths, $labels): string {
            $info = $bySide[$side] ?? ['gates' => [], 'seats' => 0, 'available' => 0];
            $label = $sides[$side]['label'] . ' - ' . $sides[$side]['stands'] . ($sides[$side]['note'] !== '' ? ', ' . $sides[$side]['note'] : '');
            $avail = (int) $info['available'];
            $availText = $avail > 0 ? number_format($avail) . ' left' : 'Sold out';
            [$lx, $ly] = $labels[$side];
            $pill = $side === 'north' ? 'rgba(191,10,48,0.93)' : 'rgba(11,42,107,0.93)';
            $polyClass = $side === 'north' ? 'zone-poly zone-poly-vip' : 'zone-poly';
            // Fill and stroke live on the path itself, not only in the
            // stylesheet, so the zones stay translucent even if the CSS
            // file fails to load. The stylesheet only deepens them.
            $polyFill = $side === 'north' ? 'rgba(191,10,48,0.26)' : 'rgba(11,42,107,0.20)';
            return '<a class="zone-link" href="index.php?page=side&amp;game_id=' . (int) $game['id'] . '&amp;side=' . $side . '"><title>' . Helpers::esc($label) . ', ' . Helpers::esc($gateRange($side)) . ', ' . number_format((int) $info['seats']) . ' seats</title>'
                . '<path class="' . $polyClass . '" d="' . $paths[$side] . '" fill="' . $polyFill . '" stroke="rgba(255,255,255,0.9)" stroke-width="2"/>'
                . '<g class="zone-label"><rect x="' . ($lx - 58) . '" y="' . ($ly - 27) . '" width="116" height="54" rx="9" fill="' . $pill . '" stroke="rgba(255,255,255,0.65)" stroke-width="1"/>'
                . '<text x="' . $lx . '" y="' . ($ly - 12) . '" text-anchor="middle" font-size="13" font-weight="800" fill="#ffffff">' . Helpers::esc(strtoupper($sides[$side]['label'])) . '</text>'
                . '<text x="' . $lx . '" y="' . ($ly + 4) . '" text-anchor="middle" font-size="10" fill="#ffffff">' . Helpers::esc($gateRange($side)) . '</text>'
                . '<text class="zone-avail" data-side="' . $side . '" x="' . $lx . '" y="' . ($ly + 18) . '" text-anchor="middle" font-size="10" font-weight="700" fill="#ffffff">' . Helpers::esc($availText) . '</text></g>'
                . '</a>';
        };
        $total = 0;
        foreach ($bySide as $info) {
            $total += (int) $info['available'];
        }
        $photo = '<div class="stadium-map">'
            . '<div class="map-head"><span>SKD Sports Complex</span><span class="map-live-badge"><span class="live-dot" aria-hidden="true"></span>Live availability</span></div>'
            . '<div class="stadium-photo" data-game-id="' . (int) $game['id'] . '">'
            . '<img src="public/assets/img/skd-aerial.jpg" alt="Aerial view of SKD Sports Complex" onerror="var p=this.closest(\'.stadium-photo\');if(p){p.style.display=\'none\';var f=document.getElementById(\'stadium-fallback\');if(f){f.hidden=false;}}">'
            . '<svg viewBox="0 0 480 520" role="img" aria-label="Aerial map of SKD Sports Complex, tap a side to see its gates">'
            . $zone('north') . $zone('east') . $zone('south') . $zone('west')
            . '</svg></div>'
            . '<div id="stadium-fallback" hidden>' . self::stadiumMapDiagramHtml($game, $summary) . '</div>'
            . '<p class="map-note"><span class="map-total" data-total>' . number_format($total) . ' tickets left</span>. Tap a side to see its gates. The scoreboard is at the west end.</p>'
            . '<p class="map-legend"><span><span class="legend-dot legend-vip"></span>VIP stand</span><span><span class="legend-dot legend-std"></span>Standard stands</span></p>'
            . '<p class="map-credit">Aerial imagery: Esri, Maxar, Earthstar Geographics.</p>'
            . self::mapLiveScript((int) $game['id'])
            . '</div>';
        return $photo;
    }

    /** Live seat counts for one game as JSON, polled by the aerial map
     * every 30 seconds. Public sales figures only, the same numbers the
     * page already shows. The game must be published in the workspace
     * the fan picked, anything else is a 404. */
    private static function availabilityJson(): void
    {
        header('Content-Type: application/json');
        $gameId = Helpers::getInt('game_id', 0);
        $game = $gameId > 0 ? self::gameRow($gameId) : null;
        if ($game === null || (int) $game['workspace_id'] !== self::chosenWorkspaceId() || $game['status'] !== 'published') {
            http_response_code(404);
            echo json_encode(['error' => 'Game not found.']);
            exit;
        }
        $summary = Seats::gateSummary($gameId);
        $sides = [];
        $total = 0;
        foreach ($summary as $row) {
            $side = (string) ($row['gate']['side'] ?? '');
            if (!isset($sides[$side])) {
                $sides[$side] = ['available' => 0, 'seats' => 0, 'gates' => []];
            }
            $sides[$side]['gates'][] = (int) $row['gate']['gate_number'];
            $sides[$side]['seats'] += (int) $row['total'];
            $sides[$side]['available'] += (int) $row['available'];
            $total += (int) $row['available'];
        }
        foreach ($sides as &$s) {
            sort($s['gates']);
        }
        echo json_encode(['game_id' => $gameId, 'sides' => $sides, 'total_available' => $total]);
        exit;
    }

    /** Poll the availability endpoint and refresh the live counts on
     * the aerial map in place, no reload. A failed poll leaves the
     * server rendered numbers alone. */
    private static function mapLiveScript(int $gameId): string
    {
        return '<script>(function(){var box=document.querySelector(".stadium-photo");if(!box){return;}'
            . 'function fmt(n){return n.toLocaleString("en-US");}'
            . 'function refresh(){fetch("index.php?page=availability&game_id=' . $gameId . '").then(function(r){return r.json();}).then(function(d){'
            . 'if(!d||!d.sides){return;}'
            . 'Object.keys(d.sides).forEach(function(side){var el=document.querySelector(\'.zone-avail[data-side="\'+side+\'"]\');if(!el){return;}var a=parseInt(d.sides[side].available,10)||0;el.textContent=a>0?fmt(a)+" left":"Sold out";});'
            . 'var t=document.querySelector(".map-total");if(t){t.textContent=fmt(d.total_available)+" tickets left";}'
            . '}).catch(function(){});}'
            . 'setInterval(refresh,30000);})();</script>';
    }

    /** Fallback diagram when the aerial photo cannot load: the drawn
     * stadium, green pitch with white markings, one band per side.
     * The shared note lives with the photo map, not here. */
    private static function stadiumMapDiagramHtml(array $game, array $summary): string
    {
        $bySide = [];
        foreach ($summary as $row) {
            $side = (string) ($row['gate']['side'] ?? '');
            if (!isset($bySide[$side])) {
                $bySide[$side] = ['gates' => [], 'seats' => 0, 'available' => 0];
            }
            $bySide[$side]['gates'][] = (int) $row['gate']['gate_number'];
            $bySide[$side]['seats'] += (int) $row['total'];
            $bySide[$side]['available'] += (int) $row['available'];
        }
        $sides = self::stadiumSides();
        $gateRange = function (string $side) use ($bySide): string {
            $gates = $bySide[$side]['gates'] ?? [];
            sort($gates);
            return $gates === [] ? 'No gates' : 'Gates ' . $gates[0] . ' to ' . $gates[count($gates) - 1];
        };
        $seatsText = function (string $side) use ($bySide): string {
            return number_format((int) ($bySide[$side]['seats'] ?? 0)) . ' seats';
        };
        // One zone per side. North and south read across in three short
        // lines; west and east are narrow, so their three lines run down
        // the side, each line offset so none covers another.
        $zone = function (string $side, string $rect, string $texts) use ($game, $bySide, $sides, $gateRange, $seatsText): string {
            $label = $sides[$side]['label'] . ' - ' . $sides[$side]['stands'] . ($sides[$side]['note'] !== '' ? ', ' . $sides[$side]['note'] : '');
            $fill = $side === 'north' ? '#fde8ec' : '#e8eefc';
            $stroke = $side === 'north' ? '#bf0a30' : '#0b2a6b';
            return '<a href="index.php?page=side&amp;game_id=' . (int) $game['id'] . '&amp;side=' . $side . '"><title>' . Helpers::esc($label) . ', ' . Helpers::esc($gateRange($side)) . ', ' . Helpers::esc($seatsText($side)) . '</title>'
                . '<rect class="side-zone" ' . $rect . ' fill="' . $fill . '" stroke="' . $stroke . '" stroke-width="2" rx="10"/>'
                . $texts
                . '</a>';
        };
        $north = $zone('north', 'x="64" y="8" width="272" height="58"',
            '<text x="200" y="28" text-anchor="middle" font-size="15" font-weight="800" fill="#bf0a30">NORTH</text>'
            . '<text x="200" y="45" text-anchor="middle" font-size="11.5" fill="#1a1a1a">VIP Stand and Grandstand</text>'
            . '<text x="200" y="60" text-anchor="middle" font-size="10.5" fill="#5e6066">' . Helpers::esc($gateRange('north')) . ' - ' . Helpers::esc($seatsText('north')) . '</text>');
        $south = $zone('south', 'x="64" y="284" width="272" height="58"',
            '<text x="200" y="304" text-anchor="middle" font-size="15" font-weight="800" fill="#0b2a6b">SOUTH</text>'
            . '<text x="200" y="321" text-anchor="middle" font-size="11.5" fill="#1a1a1a">Around the Field</text>'
            . '<text x="200" y="336" text-anchor="middle" font-size="10.5" fill="#5e6066">' . Helpers::esc($gateRange('south')) . ' - ' . Helpers::esc($seatsText('south')) . '</text>');
        $west = $zone('west', 'x="8" y="76" width="48" height="198"',
            '<text x="32" y="175" text-anchor="middle" font-size="10.5" fill="#5e6066" transform="rotate(-90 32 175)" dy="-16">' . Helpers::esc($gateRange('west')) . '</text>'
            . '<text x="32" y="175" text-anchor="middle" font-size="15" font-weight="800" fill="#0b2a6b" transform="rotate(-90 32 175)">WEST</text>'
            . '<text x="32" y="175" text-anchor="middle" font-size="10.5" fill="#5e6066" transform="rotate(-90 32 175)" dy="16">' . Helpers::esc($seatsText('west')) . '</text>');
        $east = $zone('east', 'x="344" y="76" width="48" height="198"',
            '<text x="368" y="175" text-anchor="middle" font-size="10.5" fill="#5e6066" transform="rotate(90 368 175)" dy="-16">' . Helpers::esc($gateRange('east')) . '</text>'
            . '<text x="368" y="175" text-anchor="middle" font-size="15" font-weight="800" fill="#0b2a6b" transform="rotate(90 368 175)">EAST</text>'
            . '<text x="368" y="175" text-anchor="middle" font-size="10.5" fill="#5e6066" transform="rotate(90 368 175)" dy="16">' . Helpers::esc($seatsText('east')) . '</text>');
        $svg = '<div class="stadium"><svg viewBox="0 0 400 350" role="img" aria-label="Stadium map, tap a side to see its gates">'
            . '<rect x="64" y="76" width="272" height="198" fill="#2e9e4f" stroke="#0b2a6b" stroke-width="2" rx="10"/>'
            . '<g fill="none" stroke="#ffffff" stroke-width="1.5" opacity="0.9">'
            . '<rect x="80" y="86" width="240" height="178" rx="4"/>'
            . '<line x1="200" y1="86" x2="200" y2="264"/>'
            . '<rect x="80" y="135" width="26" height="80"/>'
            . '<rect x="294" y="135" width="26" height="80"/>'
            . '<circle cx="200" cy="175" r="30"/>'
            . '</g>'
            . '<rect x="64" y="148" width="14" height="54" fill="#081f4d" rx="3"/>'
            . '<text x="71" y="175" text-anchor="middle" font-size="8" font-weight="700" fill="#ffffff" transform="rotate(-90 71 175)">SCOREBOARD</text>'
            . '<circle cx="200" cy="175" r="24" fill="#ffffff" stroke="#0b2a6b" stroke-width="1.5"/>'
            . '<text x="200" y="180" text-anchor="middle" font-size="13" font-weight="800" fill="#0b2a6b">SKD</text>'
            . '<text x="200" y="216" text-anchor="middle" font-size="10.5" fill="#ffffff">Sports Complex</text>'
            . $north . $south . $west . $east
            . '</svg></div>';
        return $svg;
    }

    // ---------- buy flow: game, stadium, gate, count, seats ----------

    public static function gamePage(): string
    {
        $game = self::gameRow(Helpers::getInt('game_id', 0));
        if ($game === null) {
            Helpers::flash('error', 'Game not found.');
            Helpers::redirect('index.php?page=events');
        }
        $summary = Seats::gateSummary((int) $game['id']);
        $photo = !empty($game['photo_path'])
            ? '<img class="game-photo" src="' . Helpers::esc($game['photo_path']) . '" alt="' . Helpers::esc($game['home_team']) . ' vs ' . Helpers::esc($game['away_team']) . '">'
            : '';
        $rate = self::workspaceRate();
        $when = date('l, j F Y', strtotime($game['starts_at']));
        $time = date('g:i A', strtotime($game['starts_at']));
        $from = 0.0;
        foreach (self::gameSections((int) $game['id']) as $s) {
            $from = $from === 0.0 ? (float) $s['price'] : min($from, (float) $s['price']);
        }
        $head = '<h1>' . Helpers::esc($game['home_team']) . ' vs ' . Helpers::esc($game['away_team']) . '</h1>'
            . $photo
            . self::eventInfoStrip($game)
            . '<p class="meta-row"><span>' . Layout::icon('money') . 'From ' . self::moneyBoth($from, $rate) . '</span></p>'
            . '<p><button type="button" class="btn btn-ghost btn-sm share-btn" data-share-url="' . Helpers::esc(self::eventUrl((int) $game['id'])) . '" data-tip="Copy the link to this game">Share</button></p>'
            . self::buySteps(1)
            . self::limitNote();
        // All gates, the flat fallback: same gate cards, no side filter.
        if (Helpers::get('view', '') === 'all') {
            $body = $head . '<h2>All gates</h2>' . self::gateCardsHtml($game, $summary)
                . '<p><a href="index.php?page=game&amp;game_id=' . (int) $game['id'] . '" data-tip="Back to the stadium map">Back to the stadium map</a></p>';
            return self::wrap('All gates', $body, 'index.php?page=events', 'events');
        }
        $body = $head . '<h2>Pick a side</h2>' . self::stadiumMapHtml($game, $summary)
            . '<p><a href="index.php?page=game&amp;game_id=' . (int) $game['id'] . '&amp;view=all" data-tip="See every gate in one list">All gates</a></p>';
        return self::wrap('Pick a side', $body, 'index.php?page=events', 'events');
    }

    /** Gates on one side of the stadium only. */
    public static function sidePage(): string
    {
        $game = self::gameRow(Helpers::getInt('game_id', 0));
        $side = Helpers::get('side', '');
        $sides = self::stadiumSides();
        if ($game === null || !isset($sides[$side])) {
            Helpers::flash('error', 'Pick a game and a side of the stadium first.');
            Helpers::redirect('index.php?page=events');
        }
        $summary = Seats::gateSummary((int) $game['id']);
        $rows = array_values(array_filter($summary, fn($row) => (string) ($row['gate']['side'] ?? '') === $side));
        $label = $sides[$side]['label'] . ' side, ' . $sides[$side]['stands'];
        $body = '<h1>' . Helpers::esc($game['home_team']) . ' vs ' . Helpers::esc($game['away_team']) . '</h1>'
            . self::buySteps(1)
            . self::eventInfoStrip($game)
            . '<h2>Pick a gate, ' . Helpers::esc($label) . '</h2>' . self::gateCardsHtml($game, $rows)
            . '<p><a href="index.php?page=game&amp;game_id=' . (int) $game['id'] . '" data-tip="Back to the stadium map">Back to the stadium map</a></p>';
        return self::wrap('Pick a gate', $body, 'index.php?page=game&amp;game_id=' . (int) $game['id'], 'events');
    }

    public static function countPage(): string
    {
        $game = self::gameRow(Helpers::getInt('game_id', 0));
        $gateId = Helpers::getInt('gate_id', 0);
        $gate = $gateId > 0 ? Database::fetch(
            "SELECT g.*, s.name AS section_name FROM gates g JOIN sections s ON s.id = g.section_id WHERE g.id = ? LIMIT 1",
            [$gateId]
        ) : null;
        if ($game === null || $gate === null) {
            Helpers::flash('error', 'Pick a game and a gate first.');
            Helpers::redirect('index.php?page=events');
        }
        $state = self::buyState();
        $count = isset($state['count']) ? (int) $state['count'] : 1;
        $type = $state['type'] ?? 'around_field';
        $perSeat = Tickets::priceFor((int) $game['id'], (int) $gate['section_id'], $type);
        $rate = self::workspaceRate();
        $types = '';
        foreach (Tickets::TYPES as $key => $label) {
            if ($key === 'season_pass') {
                continue;
            }
            $checked = $type === $key ? ' checked' : '';
            $types .= '<label data-tip="' . Helpers::esc($label) . '"><input type="radio" name="ticket_type" value="' . Helpers::esc($key) . '"' . $checked . '> ' . Helpers::esc($label) . '</label>';
        }
        $body = '<h1>How many seats?</h1>'
            . self::buySteps(1)
            . self::eventInfoStrip($game)
            . '<p class="meta-row">'
            . '<span>' . Layout::icon('gate') . 'Gate ' . (int) $gate['gate_number'] . '</span>'
            . '<span>' . Helpers::esc($gate['section_name'] ?? '') . '</span>'
            . '<span>' . Layout::icon('money') . 'From ' . self::moneyDual($perSeat, $rate) . ' per seat</span>'
            . '</p>'
            . self::limitNote()
            . '<form class="form" method="post" action="index.php?page=count">'
            . Helpers::csrfField()
            . '<input type="hidden" name="action" value="pick_count">'
            . '<input type="hidden" name="game_id" value="' . (int) $game['id'] . '">'
            . '<input type="hidden" name="gate_id" value="' . (int) $gate['id'] . '">'
            . '<label for="count">Number of seats</label>'
            . '<p><button type="button" class="btn btn-ghost btn-sm" data-tip="One less seat" onclick="var f=document.getElementById(\'count\');f.value=Math.max(1,parseInt(f.value||\'1\',10)-1);">-</button> '
            . '<input type="number" id="count" name="count" min="1" max="' . self::MAX_TICKETS_PER_ORDER . '" value="' . $count . '" style="width:80px;text-align:center;" data-tip="How many seats"> '
            . '<button type="button" class="btn btn-ghost btn-sm" data-tip="One more seat" onclick="var f=document.getElementById(\'count\');f.value=Math.min(' . self::MAX_TICKETS_PER_ORDER . ',parseInt(f.value||\'1\',10)+1);">+</button></p>'
            . '<h2>Ticket type</h2><div class="radio-list">' . $types . '</div>'
            . '<p class="muted">Family seats are kept together in one row when possible.</p>'
            . '<button class="btn btn-block" type="submit" data-tip="Continue to pick your seats">Pick seats</button>'
            . '</form>';
        // Back goes to the side the gate sits on, or to the stadium map.
        $side = (string) ($gate['side'] ?? '');
        $back = in_array($side, ['north', 'east', 'south', 'west'], true)
            ? 'index.php?page=side&amp;game_id=' . (int) $game['id'] . '&amp;side=' . $side
            : 'index.php?page=game&amp;game_id=' . (int) $game['id'];
        return self::wrap('How many seats', $body, $back, 'events');
    }

    public static function seatsPage(): string
    {
        $game = self::gameRow(Helpers::getInt('game_id', 0));
        $gateId = Helpers::getInt('gate_id', 0);
        $gate = $gateId > 0 ? Database::fetch(
            "SELECT g.*, s.name AS section_name FROM gates g JOIN sections s ON s.id = g.section_id WHERE g.id = ? LIMIT 1",
            [$gateId]
        ) : null;
        if ($game === null || $gate === null) {
            Helpers::flash('error', 'Pick a game and a gate first.');
            Helpers::redirect('index.php?page=events');
        }
        $state = self::buyState();
        $count = isset($state['count']) ? max(1, min(self::MAX_TICKETS_PER_ORDER, (int) $state['count'])) : 1;
        $type = $state['type'] ?? 'around_field';
        if (!isset(Tickets::TYPES[$type])) {
            $type = 'around_field';
        }
        $perSeat = Tickets::priceFor((int) $game['id'], (int) $gate['section_id'], $type);
        $rate = self::workspaceRate();
        $sessionKey = session_id();
        $seats = Seats::gateSeats((int) $game['id'], (int) $gate['id'], $sessionKey);
        $byRow = [];
        foreach ($seats as $s) {
            $byRow[$s['row_label']][] = $s;
        }
        ksort($byRow);
        $map = '';
        foreach ($byRow as $rowLabel => $rowSeats) {
            $map .= '<div class="seat-row"><span class="row-label">' . Helpers::esc($rowLabel) . '</span>';
            foreach ($rowSeats as $s) {
                $st = $s['state'];
                $label = 'Row ' . $s['row_label'] . ', Seat ' . (int) $s['seat_number'];
                if ($st === 'sold' || $st === 'held') {
                    $map .= '<button type="button" class="seat sold" disabled data-tip="' . Helpers::esc($label) . ' is taken">' . (int) $s['seat_number'] . '</button>';
                } else {
                    $sel = $st === 'held_by_me' ? ' sel' : '';
                    $map .= '<button type="button" class="seat' . $sel . '" data-seat-id="' . (int) $s['id'] . '" data-row="' . Helpers::esc($s['row_label']) . '" data-seat="' . (int) $s['seat_number'] . '" aria-pressed="' . ($st === 'held_by_me' ? 'true' : 'false') . '" data-tip="' . Helpers::esc($label) . ', ' . self::moneyBoth($perSeat, $rate) . '">' . (int) $s['seat_number'] . '</button>';
                }
            }
            $map .= '</div>';
        }
        $body = '<h1>Pick your seats</h1>'
            . self::buySteps(1)
            . self::eventInfoStrip($game)
            . self::currencyToggle($rate)
            . '<p class="meta-row">'
            . '<span>' . Layout::icon('gate') . 'Gate ' . (int) $gate['gate_number'] . '</span>'
            . '<span>' . Helpers::esc($gate['section_name']) . '</span>'
            . '<span>' . Layout::icon('money') . self::moneyDual($perSeat, $rate) . ' per seat</span>'
            . '<span>' . Layout::icon('seat') . 'Pick ' . $count . ' seat' . ($count > 1 ? 's' : '') . '</span>'
            . '</p>'
            . self::limitNote()
            . '<div class="legend"><span><span class="swatch avail"></span> Available</span><span><span class="swatch sel"></span> Selected</span><span><span class="swatch sold"></span> Sold</span></div>'
            . '<form class="form" id="seatForm" method="post" action="index.php?page=seats" data-max-seats="' . $count . '" data-per-seat="' . $perSeat . '" data-rate="' . $rate . '">'
            . Helpers::csrfField()
            . '<input type="hidden" name="action" value="pick_seats">'
            . '<input type="hidden" name="game_id" value="' . (int) $game['id'] . '">'
            . '<input type="hidden" name="gate_id" value="' . (int) $gate['id'] . '">'
            . '<div id="pickedSeats"></div>'
            . '<div id="pickedChips" class="seat-chips" aria-label="Selected seats"></div>'
            . '<div class="seat-rows">' . $map . '</div>'
            . '<p>Picked: <b id="pickedCount">0</b> seats. Total: <b id="pickedTotal" class="money-dual" data-ld="L$0" data-usd="$0.00">L$0</b></p>'
            . '<button class="btn btn-block" type="submit" data-tip="Hold these seats and go to checkout">Hold seats and checkout</button>'
            . '</form>';
        if ($type === 'family') {
            $body .= '<form class="form" method="post" action="index.php?page=seats" style="margin-top:10px;">'
                . Helpers::csrfField()
                . '<input type="hidden" name="action" value="auto_family">'
                . '<input type="hidden" name="game_id" value="' . (int) $game['id'] . '">'
                . '<input type="hidden" name="gate_id" value="' . (int) $gate['id'] . '">'
                . '<button class="btn btn-ghost btn-block" type="submit" data-tip="Pick adjacent seats together in one row">Pick adjacent seats together</button>'
                . '</form>';
        }
        return self::wrap('Pick your seats', $body, 'index.php?page=count&amp;game_id=' . (int) $game['id'] . '&amp;gate_id=' . (int) $gate['id'], 'events');
    }

    // ---------- checkout, pending, issued ----------

    public static function checkoutPage(): string
    {
        $state = self::buyState();
        $game = isset($state['game_id']) ? self::gameRow((int) $state['game_id']) : null;
        $seatIds = $state['seat_ids'] ?? [];
        if ($game === null || empty($seatIds) || empty($state['expires_at']) || strtotime((string) $state['expires_at']) <= time()) {
            if (!empty($state['game_id'])) {
                Seats::releaseHolds(session_id(), (int) $state['game_id']);
            }
            Helpers::flash('error', 'Your seat hold has expired. Please pick your seats again.');
            Helpers::redirect('index.php?page=events');
        }
        $gate = Database::fetch(
            "SELECT g.*, s.name AS section_name FROM gates g JOIN sections s ON s.id = g.section_id WHERE g.id = ? LIMIT 1",
            [(int) ($state['gate_id'] ?? 0)]
        );
        $type = $state['type'] ?? 'around_field';
        $seats = [];
        $total = 0.0;
        foreach ($seatIds as $sid) {
            $seat = Database::fetch("SELECT * FROM seats WHERE id = ? LIMIT 1", [(int) $sid]);
            if ($seat === null) {
                continue;
            }
            $price = Tickets::priceFor((int) $game['id'], (int) $seat['section_id'], $type);
            $total += $price;
            $seats[] = ['seat' => $seat, 'price' => $price];
        }
        $rate = self::workspaceRate();
        $seatList = '';
        foreach ($seats as $row) {
            $seatList .= '<div class="kv"><span>Row ' . Helpers::esc($row['seat']['row_label']) . ', Seat ' . (int) $row['seat']['seat_number'] . '</span><b>' . self::moneyDual($row['price'], $rate) . '</b></div>';
        }
        $saved = $_SESSION['gts_checkout'] ?? [];
        $name = Helpers::esc((string) ($saved['name'] ?? ''));
        $email = Helpers::esc((string) ($saved['email'] ?? self::buyerEmail()));
        $phone = Helpers::esc((string) ($saved['phone'] ?? self::buyerPhone()));
        $typeRadios = '';
        foreach (Tickets::TYPES as $key => $label) {
            $checked = $type === $key ? ' checked' : '';
            $typeRadios .= '<label data-tip="' . Helpers::esc($label) . '"><input type="radio" name="ticket_type" value="' . Helpers::esc($key) . '"' . $checked . '> ' . Helpers::esc($label) . '</label>';
        }
        $payRadios = '';
        // Only the payment methods the Platform Owner switched on in
        // Settings are offered. The first offered method is pre-selected.
        $offered = self::offeredPaymentLabels();
        if ($offered === []) {
            $offered = self::PAYMENT_LABELS;
        }
        $firstOffered = array_key_first($offered);
        foreach ($offered as $key => $label) {
            $checked = $key === $firstOffered ? ' checked' : '';
            $extra = $key === 'ussd' ? '<br><span class="muted">Dial *156*00# on your phone and pay, then tap "I have paid".</span>' : '';
            $payRadios .= '<label data-tip="Pay with ' . Helpers::esc($label) . '"><input type="radio" name="payment_method" value="' . Helpers::esc($key) . '"' . $checked . '> ' . Helpers::esc($label) . $extra . '</label>';
        }
        $mode = gts_config('payments')['mode'] ?? 'test';
        $body = '<h1>Checkout</h1>'
            . self::buySteps(2)
            . self::eventInfoStrip($game)
            . self::currencyToggle($rate)
            . '<div class="hold-banner">Your seats are held for <span data-countdown-to="' . Helpers::esc((string) $state['expires_at']) . '" data-expired-action="reload">10:00</span>. Complete checkout before the time runs out.</div>'
            . '<div class="card"><h2>Your order</h2>'
            . '<p><strong>' . Helpers::esc($game['home_team']) . ' vs ' . Helpers::esc($game['away_team']) . '</strong><br>'
            . Helpers::esc(date('l, j F Y g:i A', strtotime($game['starts_at']))) . '<br>'
            . 'Gate ' . (int) ($gate['gate_number'] ?? 0) . ', ' . Helpers::esc($gate['section_name'] ?? '') . '</p>'
            . $seatList
            . '<div class="kv"><span>Total</span><b>' . self::moneyDual($total, $rate) . '</b></div></div>'
            . '<form class="form" method="post" action="index.php?page=checkout">'
            . Helpers::csrfField()
            . '<input type="hidden" name="action" value="checkout">'
            . '<label for="buyer_name">Your name</label>'
            . '<input type="text" id="buyer_name" name="name" value="' . $name . '" required data-tip="Name on the ticket">'
            . '<label for="buyer_email">Email</label>'
            . '<input type="email" id="buyer_email" name="email" value="' . $email . '" required data-tip="Your ticket is emailed here">'
            . '<label for="buyer_phone">Phone</label>'
            . '<input type="tel" id="buyer_phone" name="phone" value="' . $phone . '" required data-tip="Phone for Mobile Money and reminders">'
            . '<h2>Ticket type</h2><div class="radio-list">' . $typeRadios . '</div>'
            . '<h2>Payment</h2><div class="radio-list">' . $payRadios . '</div>'
            . ($mode === 'test' ? '<p class="muted">Test mode: no real money moves. The payment succeeds at once and your ticket shows on screen.</p>' : '')
            . '<button class="btn btn-block" type="submit" data-tip="Pay and get your ticket">Pay ' . self::moneyDual($total, $rate) . '</button>'
            . '</form>';
        return self::wrap('Checkout', $body, 'index.php?page=seats&amp;game_id=' . (int) $game['id'] . '&amp;gate_id=' . (int) ($state['gate_id'] ?? 0), 'events');
    }

    public static function pendingPage(): string
    {
        $order = Database::fetch("SELECT * FROM orders WHERE id = ? LIMIT 1", [Helpers::getInt('order_id', 0)]);
        if ($order === null) {
            Helpers::flash('error', 'Order not found.');
            Helpers::redirect('index.php?page=events');
        }
        // The order belongs to the workspace it was bought in. A fan
        // who switched workspace since paying is sent back to pick it.
        $orderGame = Database::fetch("SELECT workspace_id FROM games WHERE id = ? LIMIT 1", [(int) $order['game_id']]);
        if ($orderGame === null || (int) ($orderGame['workspace_id'] ?? 0) !== self::chosenWorkspaceId()) {
            Helpers::flash('error', 'That order is in another workspace. Pick the right workspace first.');
            Helpers::redirect('index.php?page=picker');
        }
        if ($order['status'] === 'paid') {
            Helpers::redirect('index.php?page=issued&order_id=' . (int) $order['id']);
        }
        $rate = self::workspaceRate();
        $game = self::gameRow((int) $order['game_id']);
        $body = '<h1>Waiting for payment</h1>'
            . self::buySteps(3)
            . ($game !== null ? self::eventInfoStrip($game) : '')
            . '<div class="card"><p>Order: <strong>' . Helpers::esc($order['order_code']) . '</strong></p>'
            . '<p>Amount: <strong>' . self::moneyDual((float) $order['total_amount'], $rate) . '</strong></p>'
            . '<p>Dial <strong>*156*00#</strong> on your phone and pay for this order, then tap the button below.</p></div>'
            . '<form class="form" method="post" action="index.php?page=pending">'
            . Helpers::csrfField()
            . '<input type="hidden" name="action" value="ussd_paid">'
            . '<input type="hidden" name="order_id" value="' . (int) $order['id'] . '">'
            . '<button class="btn btn-block" type="submit" data-tip="Check whether your payment arrived">I have paid</button>'
            . '</form>'
            . '<p><a class="btn btn-ghost" href="index.php?page=hub" data-tip="Back to home">Back to home</a></p>';
        return self::wrap('Waiting for payment', $body, 'index.php?page=hub', 'events');
    }

    public static function issuedPage(): string
    {
        $order = Database::fetch("SELECT * FROM orders WHERE id = ? LIMIT 1", [Helpers::getInt('order_id', 0)]);
        if ($order === null || $order['status'] !== 'paid') {
            Helpers::flash('error', 'Ticket not found or not paid yet.');
            Helpers::redirect('index.php?page=mytickets');
        }
        // The order belongs to the workspace it was bought in. A fan
        // who switched workspace since paying is sent back to pick it.
        $orderGame = Database::fetch("SELECT workspace_id FROM games WHERE id = ? LIMIT 1", [(int) $order['game_id']]);
        if ($orderGame === null || (int) ($orderGame['workspace_id'] ?? 0) !== self::chosenWorkspaceId()) {
            Helpers::flash('error', 'That order is in another workspace. Pick the right workspace first.');
            Helpers::redirect('index.php?page=picker');
        }
        $game = self::gameRow((int) $order['game_id']);
        if ($game === null) {
            $game = Database::fetch(
                "SELECT g.*, l.name AS league_name FROM games g JOIN leagues l ON l.id = g.league_id WHERE g.id = ? LIMIT 1",
                [(int) $order['game_id']]
            );
        }
        $venue = self::venueFor($game);
        $tickets = Tickets::ticketsForOrder((int) $order['id']);
        $cards = '';
        foreach ($tickets as $t) {
            $cards .= TicketCard::render($t, $game, $venue, false, self::workspaceForGame($game));
            $cards .= self::rotatingBlock($t);
            $cards .= '<p><a class="btn btn-sm" href="ticket.php?code=' . Helpers::esc($t['ticket_code']) . '&amp;format=pdf" data-tip="Download this ticket as a PDF">Download PDF</a> '
                . '<a class="btn btn-ghost btn-sm" href="ticket.php?code=' . Helpers::esc($t['ticket_code']) . '" data-tip="Open this ticket on its own page">View ticket</a></p>';
        }
        $mode = gts_config('mail')['mode'] ?? 'test';
        $mailNote = $mode === 'test'
            ? 'Test mode: the ticket email was saved to the test outbox, no real email was sent.'
            : 'Your ticket was also emailed to ' . Helpers::esc($order['buyer_email']) . '.';
        $body = '<h1>Your ticket is ready</h1>'
            . self::buySteps(4)
            . '<p>Order <strong>' . Helpers::esc($order['order_code']) . '</strong>. ' . $mailNote . '</p>'
            . $cards
            . self::rotatingScript()
            . '<p><a class="btn" href="index.php?page=mytickets" data-tip="See all your tickets">My Tickets</a> '
            . '<a class="btn btn-ghost" href="index.php?page=hub" data-tip="Back to home">Home</a></p>'
            . self::offlineNote();
        return self::wrap('Your ticket', $body, 'index.php?page=hub', 'mytickets');
    }

    // ---------- My Tickets ----------

    public static function myTicketsPage(): string
    {
        $phone = self::walletPhone();
        $email = self::walletEmail();
        $body = '<h1>My Tickets</h1>';
        // Find my tickets sits at the very top of My Tickets, visible even
        // when the wallet is empty, with the choice of phone number or
        // email right there. The number or the email is the key to the
        // wallet: no account, no password.
        if ($phone !== '' || $email !== '') {
            $label = $phone !== '' ? $phone : $email;
            $body .= '<div class="card"><p><strong>Wallet: ' . Helpers::esc($label) . '</strong></p>'
                . '<form class="form" method="post" action="index.php?page=mytickets">'
                . Helpers::csrfField()
                . '<input type="hidden" name="action" value="wallet_logout">'
                . '<p><button class="btn btn-ghost btn-sm" type="submit" data-tip="Close this wallet on this device">Use a different number or email</button></p>'
                . '</form></div>';
        } else {
            $sentTo = (string) ($_SESSION['gts_wallet_code_sent_to'] ?? '');
            $sentChannel = (string) ($_SESSION['gts_wallet_code_channel'] ?? 'phone');
            $body .= '<div class="card"><h2>Find my tickets</h2>'
                . '<p class="muted">Use the phone number or the email you bought with. We send a one time code by WhatsApp or by email, and the code loads your tickets. No account, no password.</p>'
                . '<form class="form" method="post" action="index.php?page=mytickets">'
                . Helpers::csrfField()
                . '<input type="hidden" name="action" value="wallet_send_code">'
                . '<p><label><input type="radio" name="channel" value="phone" ' . ($sentChannel === 'email' ? '' : 'checked') . ' data-tip="Send the code by WhatsApp"> Phone number</label> '
                . '<label><input type="radio" name="channel" value="email" ' . ($sentChannel === 'email' ? 'checked' : '') . ' data-tip="Send the code by email"> Email</label></p>'
                . '<div id="wallet_phone_row"><label for="wallet_phone">Phone number</label>'
                . '<input type="tel" id="wallet_phone" name="phone" value="' . Helpers::esc($sentChannel !== 'email' && $sentTo !== '' ? $sentTo : self::buyerPhone()) . '" data-tip="Phone number used when you bought the ticket"></div>'
                . '<div id="wallet_email_row"><label for="wallet_email">Email</label>'
                . '<input type="email" id="wallet_email" name="email" value="' . Helpers::esc($sentChannel === 'email' && $sentTo !== '' ? $sentTo : self::buyerEmail()) . '" data-tip="Email used when you bought the ticket"></div>'
                . '<p><button class="btn" type="submit" data-tip="Send me a code">Send me a code</button></p>'
                . '</form>'
                . '<script>(function(){var p=document.querySelector(\'input[name="channel"][value="phone"]\'),e=document.querySelector(\'input[name="channel"][value="email"]\'),pr=document.getElementById(\'wallet_phone_row\'),er=document.getElementById(\'wallet_email_row\');function t(){var em=e.checked;pr.style.display=em?\'none\':\'\';er.style.display=em?\'\':\'none\';}if(p&&e){p.addEventListener(\'change\',t);e.addEventListener(\'change\',t);t();}})();</script>';
            if ($sentTo !== '') {
                $byMail = $sentChannel === 'email';
                $body .= '<form class="form" method="post" action="index.php?page=mytickets">'
                    . Helpers::csrfField()
                    . '<input type="hidden" name="action" value="wallet_verify_code">'
                    . '<input type="hidden" name="channel" value="' . Helpers::esc($sentChannel) . '">'
                    . '<input type="hidden" name="' . ($byMail ? 'email' : 'phone') . '" value="' . Helpers::esc($sentTo) . '">'
                    . '<label for="wallet_code">Code from the ' . ($byMail ? 'email' : 'WhatsApp') . '</label>'
                    . '<input type="text" id="wallet_code" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="6" required data-tip="Six digit code from the ' . ($byMail ? 'email' : 'WhatsApp') . '">'
                    . '<p><button class="btn" type="submit" data-tip="Load my tickets into the wallet">Load my tickets</button></p>'
                    . '</form>'
                    . '<p class="muted">Code sent to ' . Helpers::esc($sentTo) . '. It expires in 60 seconds.</p>';
            }
            $body .= '</div>';
        }
        if ($phone !== '' || $email !== '') {
            // The wallet shows only this workspace's tickets. A fan who
            // bought in another workspace sees those tickets only after
            // switching to that workspace.
            $wsId = self::chosenWorkspaceId();
            $orders = $phone !== '' ? Tickets::ordersForPhone($phone, $wsId) : Tickets::ordersForBuyer($email, '', $wsId);
            $shown = 0;
            foreach ($orders as $order) {
                if ($order['status'] !== 'paid') {
                    continue;
                }
                $game = Database::fetch(
                    "SELECT g.*, l.name AS league_name FROM games g JOIN leagues l ON l.id = g.league_id WHERE g.id = ? LIMIT 1",
                    [(int) $order['game_id']]
                );
                if ($game === null) {
                    continue;
                }
                $venue = self::venueFor($game);
                foreach (Tickets::ticketsForOrder((int) $order['id']) as $t) {
                    // Refunded tickets stay in the wallet so the fan can
                    // see what happened to their refund: approved and
                    // waiting for payment, or paid and closed.
                    if ($t['status'] !== 'valid' && $t['status'] !== 'used' && $t['status'] !== 'refunded' && $t['status'] !== 'refunded_paid') {
                        continue;
                    }
                    $shown++;
                    $body .= TicketCard::render($t, $game, $venue, false, self::workspaceForGame($game));
                    $body .= self::rotatingBlock($t);
                    $body .= self::ticketActions($t, $order);
                }
            }
            if ($shown === 0) {
                $games = self::publishedGames();
                if (!empty($games)) {
                    $first = $games[0];
                    $venue = self::venueFor($first);
                    $body .= '<h2>What your ticket looks like</h2>'
                        . '<p class="muted">You have no tickets yet. This is a sample ticket.</p>'
                        . TicketCard::sample($first, $venue, self::workspaceForGame($first));
                } else {
                    $body .= '<p class="muted">You have no tickets yet.</p>';
                }
            }
            $body .= self::rotatingScript();
        } else {
            $games = self::publishedGames();
            if (!empty($games)) {
                $first = $games[0];
                $venue = self::venueFor($first);
                $body .= '<h2>What your ticket looks like</h2>'
                    . '<p class="muted">Enter your phone number above to find your tickets. This is a sample ticket.</p>'
                    . TicketCard::sample($first, $venue, self::workspaceForGame($first));
            }
        }
        if ($phone !== '') {
            $body .= self::passCards($phone);
        }
        $body .= self::seasonPassForm() . self::waitlistForm() . self::offlineNote();
        return self::wrap('My Tickets', $body, 'index.php?page=hub', 'mytickets');
    }

    /**
     * Season pass cards for the wallet phone. A pass is a different ticket
     * kind from a single game ticket: its QR stays valid for the whole
     * league, admits once per game, and expires at the end of the league.
     * The card shows the league name, its end date, and how many games
     * the pass has been used for.
     */
    private static function passCards(string $phone): string
    {
        $passes = Tickets::passesForPhone($phone, self::chosenWorkspaceId());
        if (empty($passes)) {
            return '';
        }
        $out = '<h2>Season passes</h2>';
        foreach ($passes as $pass) {
            $league = Tickets::passLeague($pass);
            $ends = Tickets::passEndsAt($pass);
            $used = Tickets::passGamesUsed((int) $pass['id']);
            $expired = Tickets::passExpired($pass);
            $qr = Qr::dataUri(Tickets::passQrPayload($pass));
            $out .= '<article class="ticket">'
                . '<div class="ticket-header"><span class="ticket-org"><strong>Season pass</strong></span>'
                . ($expired ? '<span class="pill pill-grey">Expired</span>' : '<span class="pill pill-green">Valid</span>')
                . '<span class="ticket-brand">GIIN Tickets</span></div>'
                . '<h3 style="padding:12px 14px 0;margin:0;">' . Helpers::esc($league['name'] ?? 'Season pass') . ' ' . Helpers::esc($league['season'] ?? '') . '</h3>'
                . '<div class="ticket-grid">'
                . '<div class="tk-row"><span class="tk-label">Ends</span><span class="tk-value">' . Helpers::esc($ends !== null ? date('l, j F Y', strtotime($ends)) : 'End of the league') . '</span></div>'
                . '<div class="tk-row"><span class="tk-label">Games used</span><span class="tk-value">' . $used . '</span></div>'
                . '<div class="tk-row"><span class="tk-label">Pass code</span><span class="tk-value">' . Helpers::esc($pass['pass_code']) . '</span></div>'
                . '<div class="tk-row"><span class="tk-label">Holder</span><span class="tk-value">' . Helpers::esc($pass['buyer_name']) . '</span></div>'
                . '</div>'
                . '<p class="ticket-qr"><img src="' . $qr . '" width="180" height="180" alt="Season pass QR code"></p>'
                . '<p class="ticket-note">One admission per game. The pass stays valid until the end of the league.</p>'
                . '</article>';
        }
        return $out;
    }

    private static function ticketActions(array $ticket, array $order): string
    {
        $id = (int) $ticket['id'];
        $refund = Database::fetch("SELECT * FROM refunds WHERE ticket_id = ? ORDER BY id DESC LIMIT 1", [$id]);
        $refundStatus = (string) ($refund['status'] ?? '');
        if ($ticket['status'] === 'used') {
            return '<p class="muted">Ticket status: used.</p>';
        }
        if ($ticket['status'] === 'refunded') {
            return '<p class="muted">Your refund was approved. The money is on its way to you. Your seat stays held until the money reaches you.</p>';
        }
        if ($ticket['status'] === 'refunded_paid') {
            return '<p class="muted">Your refund was paid. The money has been sent to you. This ticket is closed and the seat is free again.</p>';
        }
        $out = '<p><a class="btn btn-sm" href="ticket.php?code=' . Helpers::esc($ticket['ticket_code']) . '&amp;format=pdf" data-tip="Download this ticket as a PDF">Download PDF</a></p>';
        if ($refundStatus === 'requested') {
            // A request is already waiting: no second request, no
            // transfer and no resale while the admin looks at it.
            $out .= '<p class="muted">Refund requested. The workspace admin is looking at it and will contact you on your phone number or email.</p>';
            return $out;
        }
        if ($refundStatus === 'rejected') {
            $out .= '<p class="muted">Your refund request was not approved. Your ticket is still valid and you can still use it.</p>';
        }
        $out .= '<details class="fold"><summary>' . Layout::icon('users') . ' Transfer this ticket</summary>'
            . '<form class="form" method="post" action="index.php?page=mytickets">'
            . Helpers::csrfField()
            . '<input type="hidden" name="action" value="transfer">'
            . '<input type="hidden" name="ticket_id" value="' . $id . '">'
            . '<label>New holder name</label><input type="text" name="to_name" required data-tip="Name of the new holder">'
            . '<label>New holder email</label><input type="email" name="to_email" required data-tip="Email of the new holder">'
            . '<p><button class="btn btn-sm" type="submit" data-tip="Move this ticket to the new holder">Transfer</button></p>'
            . '</form></details>';
        $out .= '<details class="fold"><summary>' . Layout::icon('check') . ' Ask for a refund</summary>'
            . '<form class="form" method="post" action="index.php?page=mytickets">'
            . Helpers::csrfField()
            . '<input type="hidden" name="action" value="refund">'
            . '<input type="hidden" name="ticket_id" value="' . $id . '">'
            . '<label>Reason</label><input type="text" name="reason" required data-tip="Why do you want a refund">'
            . '<p><button class="btn btn-sm" type="submit" data-tip="Send a refund request">Request refund</button></p>'
            . '</form></details>';
        $out .= '<form class="form" method="post" action="index.php?page=mytickets">'
            . Helpers::csrfField()
            . '<input type="hidden" name="action" value="resale">'
            . '<input type="hidden" name="ticket_id" value="' . $id . '">'
            . '<input type="hidden" name="order_id" value="' . (int) $order['id'] . '">'
            . '<p><button class="btn btn-ghost btn-sm" type="submit" data-tip="List this ticket for resale at face value">List for resale at face value (' . Helpers::money((float) $ticket['price']) . ')</button></p>'
            . '</form>';
        return $out;
    }

    private static function seasonPassForm(): string
    {
        $ws = self::workspace();
        if ($ws === null) {
            return '';
        }
        $leagues = Database::fetchAll(
            "SELECT * FROM leagues WHERE workspace_id = ? AND status = 'published' ORDER BY name",
            [(int) $ws['id']]
        );
        if (empty($leagues)) {
            return '';
        }
        $options = '';
        foreach ($leagues as $league) {
            $options .= '<option value="' . (int) $league['id'] . '">' . Helpers::esc($league['name']) . ' ' . Helpers::esc($league['season']) . '</option>';
        }
        $priceRow = Database::fetch(
            "SELECT setting_value FROM settings WHERE workspace_id = ? AND setting_key = 'season_pass_price' LIMIT 1",
            [(int) $ws['id']]
        );
        $price = $priceRow !== null ? (float) $priceRow['setting_value'] : 3500.0;
        return '<div class="card"><h2>Season pass</h2>'
            . '<p class="muted">One pass for the whole league: ' . Helpers::money($price) . '.</p>'
            . '<form class="form" method="post" action="index.php?page=mytickets">'
            . Helpers::csrfField()
            . '<input type="hidden" name="action" value="season_pass">'
            . '<label>League</label><select name="league_id" data-tip="League for the season pass">' . $options . '</select>'
            . '<label>Your name</label><input type="text" name="name" value="' . Helpers::esc((string) ($_SESSION['gts_buyer_name'] ?? '')) . '" required data-tip="Name on the season pass">'
            . '<label>Email</label><input type="email" name="email" value="' . Helpers::esc(self::buyerEmail()) . '" required data-tip="Email for the season pass">'
            . '<label>Phone</label><input type="tel" name="phone" value="' . Helpers::esc(self::buyerPhone()) . '" required data-tip="Phone for the season pass">'
            . '<p><button class="btn" type="submit" data-tip="Buy a season pass">Buy season pass (' . Helpers::money($price) . ')</button></p>'
            . '</form></div>';
    }

    private static function waitlistForm(): string
    {
        $games = self::publishedGames();
        if (empty($games)) {
            return '';
        }
        $options = '';
        foreach ($games as $game) {
            $options .= '<option value="' . (int) $game['id'] . '">' . Helpers::esc($game['home_team']) . ' vs ' . Helpers::esc($game['away_team']) . ' (' . Helpers::esc(date('j M Y', strtotime($game['starts_at']))) . ')</option>';
        }
        return '<div class="card"><h2>Join the waitlist</h2>'
            . '<p class="muted">When a game is full, join the waitlist and we will tell you if seats open up.</p>'
            . '<form class="form" method="post" action="index.php?page=mytickets">'
            . Helpers::csrfField()
            . '<input type="hidden" name="action" value="waitlist">'
            . '<label>Game</label><select name="game_id" data-tip="Game to wait for">' . $options . '</select>'
            . '<label>Your name</label><input type="text" name="name" required data-tip="Your name">'
            . '<label>Email</label><input type="email" name="email" value="' . Helpers::esc(self::buyerEmail()) . '" required data-tip="Your email">'
            . '<label>Phone</label><input type="tel" name="phone" value="' . Helpers::esc(self::buyerPhone()) . '" required data-tip="Your phone">'
            . '<label>Seats wanted</label><input type="number" name="seats_wanted" min="1" max="10" value="1" data-tip="How many seats">'
            . '<p><button class="btn btn-ghost" type="submit" data-tip="Join the waitlist for this game">Join waitlist</button></p>'
            . '</form></div>';
    }

    // ---------- POST handling ----------

    private static function handlePost(): void
    {
        Helpers::requireCsrf();
        $action = Helpers::post('action', '');
        switch ($action) {
            case 'wallet_send_code':
                self::postWalletSendCode();
                break;
            case 'wallet_verify_code':
                self::postWalletVerifyCode();
                break;
            case 'wallet_logout':
                self::postWalletLogout();
                break;
            case 'pick_count':
                self::postPickCount();
                break;
            case 'pick_seats':
                self::postPickSeats();
                break;
            case 'auto_family':
                self::postAutoFamily();
                break;
            case 'checkout':
                self::postCheckout();
                break;
            case 'ussd_paid':
                self::postUssdPaid();
                break;
            case 'transfer':
                self::postTransfer();
                break;
            case 'refund':
                self::postRefund();
                break;
            case 'resale':
                self::postResale();
                break;
            case 'waitlist':
                self::postWaitlist();
                break;
            case 'season_pass':
                self::postSeasonPass();
                break;
            default:
                Helpers::flash('error', 'Unknown action. Please try again.');
                Helpers::redirect('index.php?page=hub');
        }
    }

    /**
     * Guest wallet, step 1: send a one time code by WhatsApp to the phone
     * number, or by email to the email address. The number or the email
     * is the key to the wallet. The code lives for 60 seconds only.
     */
    private static function postWalletSendCode(): void
    {
        $channel = Helpers::post('channel', 'phone') === 'email' ? 'email' : 'phone';
        if ($channel === 'email') {
            $email = EmailCodes::normalize(Helpers::post('email', ''));
            if (!EmailCodes::valid($email)) {
                Helpers::flash('error', 'Enter a valid email address.');
                Helpers::redirect('index.php?page=mytickets');
            }
            $result = EmailCodes::requestCode($email);
            if ($result['ok']) {
                $_SESSION['gts_wallet_code_sent_to'] = $email;
                $_SESSION['gts_wallet_code_channel'] = 'email';
                $_SESSION['gts_buyer_email'] = $email;
                $mode = gts_config('mail')['mode'] ?? 'test';
                $note = $mode === 'test' ? ' (Test mode: the email is logged, nothing is really sent.)' : '';
                Helpers::flash('ok', $result['message'] . $note);
            } else {
                Helpers::flash('error', $result['message']);
            }
            Helpers::redirect('index.php?page=mytickets');
        }
        $phone = PhoneCodes::normalize(Helpers::post('phone', ''));
        if (!PhoneCodes::valid($phone)) {
            Helpers::flash('error', 'Enter a valid phone number.');
            Helpers::redirect('index.php?page=mytickets');
        }
        $result = PhoneCodes::requestCode($phone);
        if ($result['ok']) {
            $_SESSION['gts_wallet_code_sent_to'] = $phone;
            $_SESSION['gts_wallet_code_channel'] = 'phone';
            $_SESSION['gts_buyer_phone'] = $phone;
            $mode = (string) (PlatformSettings::effectiveConfig('whatsapp')['mode'] ?? 'test');
            $note = $mode === 'test' ? ' (Test mode: the WhatsApp message is logged, nothing is really sent.)' : '';
            Helpers::flash('ok', $result['message'] . $note);
        } else {
            Helpers::flash('error', $result['message']);
        }
        Helpers::redirect('index.php?page=mytickets');
    }

    /** Guest wallet, step 2: the code from WhatsApp or the email opens the wallet. */
    private static function postWalletVerifyCode(): void
    {
        $channel = Helpers::post('channel', (string) ($_SESSION['gts_wallet_code_channel'] ?? 'phone')) === 'email' ? 'email' : 'phone';
        $code = Helpers::post('code', '');
        if ($channel === 'email') {
            $email = EmailCodes::normalize(Helpers::post('email', (string) ($_SESSION['gts_wallet_code_sent_to'] ?? '')));
            if ($email === '' || !EmailCodes::verifyCode($email, $code)) {
                Helpers::flash('error', 'That code did not match. Check the email and try again, or ask for a new code.');
                Helpers::redirect('index.php?page=mytickets');
            }
            self::unlockWalletEmail($email);
            unset($_SESSION['gts_wallet_code_sent_to'], $_SESSION['gts_wallet_code_channel']);
            Helpers::flash('ok', 'Your tickets are loaded.');
            Helpers::redirect('index.php?page=mytickets');
        }
        $phone = PhoneCodes::normalize(Helpers::post('phone', (string) ($_SESSION['gts_wallet_code_sent_to'] ?? '')));
        if ($phone === '' || !PhoneCodes::verifyCode($phone, $code)) {
            Helpers::flash('error', 'That code did not match. Check WhatsApp and try again, or ask for a new code.');
            Helpers::redirect('index.php?page=mytickets');
        }
        self::unlockWallet($phone);
        unset($_SESSION['gts_wallet_code_sent_to'], $_SESSION['gts_wallet_code_channel']);
        Helpers::flash('ok', 'Your tickets are loaded.');
        Helpers::redirect('index.php?page=mytickets');
    }

    /** Close the wallet on this device. */
    private static function postWalletLogout(): void
    {
        self::lockWallet();
        Helpers::redirect('index.php?page=mytickets');
    }

    private static function postPickCount(): void
    {
        $game = self::gameRow(Helpers::postInt('game_id', 0));
        $gateId = Helpers::postInt('gate_id', 0);
        $count = max(1, min(self::MAX_TICKETS_PER_ORDER, Helpers::postInt('count', 1)));
        $type = Helpers::post('ticket_type', 'around_field');
        if ($game === null || $gateId <= 0 || !isset(Tickets::TYPES[$type]) || $type === 'season_pass') {
            Helpers::flash('error', 'Pick a game, a gate, a seat count and a ticket type.');
            Helpers::redirect('index.php?page=events');
        }
        $state = self::buyState();
        $state['game_id'] = (int) $game['id'];
        $state['gate_id'] = $gateId;
        $state['count'] = $count;
        $state['type'] = $type;
        $state['seat_ids'] = [];
        $state['expires_at'] = null;
        self::saveBuyState($state);
        Helpers::redirect('index.php?page=seats&game_id=' . (int) $game['id'] . '&gate_id=' . $gateId);
    }

    /** Plain text list of the nearest free seats to one that was just taken. */
    private static function nearestFreeText(int $gameId, int $gateId, int $seatId): string
    {
        $near = Seats::nearestFree($gameId, $gateId, $seatId, 3);
        if ($near === []) {
            return '';
        }
        $labels = [];
        foreach ($near as $s) {
            $labels[] = 'Row ' . $s['row_label'] . ' Seat ' . (int) $s['seat_number'];
        }
        return ' Nearest free seats in this gate: ' . implode(', ', $labels) . '.';
    }

    private static function postPickSeats(): void
    {
        $game = self::gameRow(Helpers::postInt('game_id', 0));
        $gateId = Helpers::postInt('gate_id', 0);
        $state = self::buyState();
        $count = isset($state['count']) ? (int) $state['count'] : 1;
        $raw = $_POST['seat_ids'] ?? [];
        $seatIds = [];
        if (is_array($raw)) {
            foreach ($raw as $sid) {
                $seatIds[] = (int) $sid;
            }
        }
        $seatIds = array_values(array_unique($seatIds));
        $back = 'index.php?page=seats&game_id=' . (int) ($game['id'] ?? 0) . '&gate_id=' . $gateId;
        if ($game === null || $gateId <= 0) {
            Helpers::flash('error', 'Pick a game and a gate first.');
            Helpers::redirect('index.php?page=events');
        }
        if (empty($seatIds)) {
            Helpers::flash('error', 'Pick at least one seat on the map first.');
            Helpers::redirect($back);
        }
        if (count($seatIds) > $count) {
            Helpers::flash('error', 'You asked for ' . $count . ' seat' . ($count > 1 ? 's' : '') . '. Pick no more than that.');
            Helpers::redirect($back);
        }
        foreach ($seatIds as $sid) {
            $seat = Database::fetch("SELECT * FROM seats WHERE id = ? LIMIT 1", [$sid]);
            if ($seat === null || (int) $seat['gate_id'] !== $gateId) {
                Helpers::flash('error', 'One of the seats you picked is not in this gate. Pick again.');
                Helpers::redirect($back);
            }
        }
        $result = Seats::holdSeats(session_id(), (int) $game['id'], $seatIds);
        if (!empty($result['errors']) || count($result['held']) !== count($seatIds)) {
            $msg = !empty($result['errors']) ? $result['errors'][0] : 'Some seats are no longer available. Pick again.';
            if (!empty($result['failed'])) {
                $msg .= self::nearestFreeText((int) $game['id'], $gateId, (int) $result['failed'][0]);
            }
            Helpers::flash('error', $msg);
            Helpers::redirect($back);
        }
        $state['game_id'] = (int) $game['id'];
        $state['gate_id'] = $gateId;
        $state['seat_ids'] = $result['held'];
        $state['expires_at'] = $result['expires_at'];
        self::saveBuyState($state);
        Helpers::redirect('index.php?page=checkout');
    }

    private static function postAutoFamily(): void
    {
        $game = self::gameRow(Helpers::postInt('game_id', 0));
        $gateId = Helpers::postInt('gate_id', 0);
        $state = self::buyState();
        $count = isset($state['count']) ? (int) $state['count'] : 1;
        $back = 'index.php?page=seats&game_id=' . (int) ($game['id'] ?? 0) . '&gate_id=' . $gateId;
        if ($game === null || $gateId <= 0) {
            Helpers::flash('error', 'Pick a game and a gate first.');
            Helpers::redirect('index.php?page=events');
        }
        $ids = Seats::adjacentSeats((int) $game['id'], $gateId, $count, session_id());
        if (empty($ids)) {
            Helpers::flash('error', 'No ' . $count . ' adjacent seats are free in this gate. Try another gate.');
            Helpers::redirect($back);
        }
        $result = Seats::holdSeats(session_id(), (int) $game['id'], $ids);
        if (count($result['held']) !== count($ids)) {
            $msg = 'Those seats were just taken. Try again.';
            if (!empty($result['failed'])) {
                $msg .= self::nearestFreeText((int) $game['id'], $gateId, (int) $result['failed'][0]);
            }
            Helpers::flash('error', $msg);
            Helpers::redirect($back);
        }
        $state['game_id'] = (int) $game['id'];
        $state['gate_id'] = $gateId;
        $state['seat_ids'] = $result['held'];
        $state['expires_at'] = $result['expires_at'];
        self::saveBuyState($state);
        Helpers::redirect('index.php?page=checkout');
    }

    private static function postCheckout(): void
    {
        $state = self::buyState();
        $game = isset($state['game_id']) ? self::gameRow((int) $state['game_id']) : null;
        $seatIds = $state['seat_ids'] ?? [];
        if ($game === null || empty($seatIds)) {
            Helpers::flash('error', 'Your seats are gone. Please pick your seats again.');
            Helpers::redirect('index.php?page=events');
        }
        $name = Helpers::post('name', '');
        $email = Helpers::post('email', '');
        $phone = Helpers::post('phone', '');
        $type = Helpers::post('ticket_type', $state['type'] ?? 'around_field');
        $method = Helpers::post('payment_method', 'mtn_momo');
        $_SESSION['gts_checkout'] = ['name' => $name, 'email' => $email, 'phone' => $phone];
        $errors = [];
        if ($name === '') {
            $errors[] = 'Enter your name.';
        }
        if (!Helpers::validEmail($email)) {
            $errors[] = 'Enter a valid email address.';
        }
        if ($phone === '') {
            $errors[] = 'Enter your phone number.';
        }
        if (!isset(Tickets::TYPES[$type])) {
            $errors[] = 'Pick a ticket type.';
        }
        if (!isset(self::PAYMENT_LABELS[$method])) {
            $errors[] = 'Pick a payment method.';
        }
        if (!empty($errors)) {
            Helpers::flash('error', implode(' ', $errors));
            Helpers::redirect('index.php?page=checkout');
        }
        $items = [];
        foreach ($seatIds as $sid) {
            $items[] = ['seat_id' => (int) $sid, 'ticket_type' => $type, 'holder_name' => $name];
        }
        $buyer = ['name' => $name, 'email' => $email, 'phone' => $phone];
        $orderErrors = [];
        $order = Tickets::createOrder((int) $game['id'], $buyer, $items, $method, session_id(), $orderErrors);
        if ($order === null) {
            $msg = !empty($orderErrors) ? implode(' ', $orderErrors) : 'Could not create the order. Please pick your seats again.';
            foreach ($seatIds as $sid) {
                if (Seats::seatState((int) $game['id'], (int) $sid, session_id()) !== 'held_by_me') {
                    $msg .= self::nearestFreeText((int) $game['id'], (int) ($state['gate_id'] ?? 0), (int) $sid);
                    break;
                }
            }
            Helpers::flash('error', $msg);
            Helpers::redirect('index.php?page=seats&game_id=' . (int) $game['id'] . '&gate_id=' . (int) ($state['gate_id'] ?? 0));
        }
        $_SESSION['gts_buyer_email'] = $email;
        $_SESSION['gts_buyer_phone'] = $phone;
        $_SESSION['gts_buyer_name'] = $name;
        // Same device unlock: the ticket appears in My Tickets at once,
        // no code needed on this device.
        self::unlockWallet($phone);
        self::saveBuyState([]);
        $result = Payments::chargeOrder($order, $method);
        if ($result['status'] === 'success') {
            Tickets::confirmPayment((int) $order['id'], $result['provider_ref']);
            Helpers::flash('ok', 'Payment accepted. Your ticket is ready.');
            Helpers::redirect('index.php?page=issued&order_id=' . (int) $order['id']);
        }
        if ($result['status'] === 'pending') {
            Helpers::flash('info', $result['message']);
            Helpers::redirect('index.php?page=pending&order_id=' . (int) $order['id']);
        }
        Tickets::failPayment((int) $order['id']);
        Helpers::flash('error', $result['message'] !== '' ? $result['message'] : 'Payment failed. Your seats were released. Please try again.');
        Helpers::redirect('index.php?page=seats&game_id=' . (int) $game['id'] . '&gate_id=' . (int) ($state['gate_id'] ?? 0));
    }

    private static function postUssdPaid(): void
    {
        $orderId = Helpers::postInt('order_id', 0);
        $order = Database::fetch("SELECT * FROM orders WHERE id = ? LIMIT 1", [$orderId]);
        if ($order === null) {
            Helpers::flash('error', 'Order not found.');
            Helpers::redirect('index.php?page=events');
        }
        $orderGame = Database::fetch("SELECT workspace_id FROM games WHERE id = ? LIMIT 1", [(int) $order['game_id']]);
        if ($orderGame === null || (int) ($orderGame['workspace_id'] ?? 0) !== self::chosenWorkspaceId()) {
            Helpers::flash('error', 'That order is in another workspace. Pick the right workspace first.');
            Helpers::redirect('index.php?page=picker');
        }
        if ($order['status'] === 'paid') {
            Helpers::redirect('index.php?page=issued&order_id=' . $orderId);
        }
        $mode = gts_config('payments')['mode'] ?? 'test';
        if ($mode === 'test') {
            $pay = Database::fetch(
                "SELECT * FROM payments WHERE order_id = ? ORDER BY id DESC LIMIT 1",
                [$orderId]
            );
            $ref = $pay !== null && $pay['provider_ref'] !== '' ? $pay['provider_ref'] : 'TEST-' . Helpers::code(10);
            if (Tickets::confirmPayment($orderId, $ref)) {
                Helpers::redirect('index.php?page=issued&order_id=' . $orderId);
            }
        }
        Helpers::flash('info', 'Payment not confirmed yet. If you paid, wait a moment and tap "I have paid" again.');
        Helpers::redirect('index.php?page=pending&order_id=' . $orderId);
    }

    private static function ownedTicket(int $ticketId): ?array
    {
        // Ownership is the wallet phone first, the session email second.
        $phone = self::walletPhone();
        $email = self::buyerEmail();
        if ($phone === '' && $email === '') {
            return null;
        }
        $ticket = Database::fetch("SELECT * FROM tickets WHERE id = ? LIMIT 1", [$ticketId]);
        if ($ticket === null) {
            return null;
        }
        // The ticket belongs to the workspace of its game. A ticket
        // from another workspace cannot be transferred, refunded or
        // resold from this workspace's wallet.
        $ticketGame = Database::fetch("SELECT workspace_id FROM games WHERE id = ? LIMIT 1", [(int) $ticket['game_id']]);
        if ($ticketGame === null || (int) ($ticketGame['workspace_id'] ?? 0) !== self::chosenWorkspaceId()) {
            return null;
        }
        $order = Database::fetch("SELECT * FROM orders WHERE id = ? LIMIT 1", [(int) $ticket['order_id']]);
        if ($order === null) {
            return null;
        }
        $byPhone = $phone !== '' && PhoneCodes::normalize((string) $order['buyer_phone']) === $phone;
        $byEmail = $email !== '' && $order['buyer_email'] === $email;
        if (!$byPhone && !$byEmail) {
            return null;
        }
        return ['ticket' => $ticket, 'order' => $order];
    }

    private static function postTransfer(): void
    {
        $owned = self::ownedTicket(Helpers::postInt('ticket_id', 0));
        if ($owned === null) {
            Helpers::flash('error', 'That ticket was not found in your wallet.');
            Helpers::redirect('index.php?page=mytickets');
        }
        $toName = Helpers::post('to_name', '');
        $toEmail = Helpers::post('to_email', '');
        if ($toName === '' || !Helpers::validEmail($toEmail)) {
            Helpers::flash('error', 'Enter the new holder name and a valid email.');
            Helpers::redirect('index.php?page=mytickets');
        }
        $ok = Tickets::transfer((int) $owned['ticket']['id'], $toName, $toEmail, $owned['order']['buyer_name']);
        Helpers::flash($ok ? 'ok' : 'error', $ok ? 'Ticket transferred to ' . $toName . '.' : 'This ticket cannot be transferred now.');
        Helpers::redirect('index.php?page=mytickets');
    }

    private static function postRefund(): void
    {
        $owned = self::ownedTicket(Helpers::postInt('ticket_id', 0));
        if ($owned === null) {
            Helpers::flash('error', 'That ticket was not found in your wallet.');
            Helpers::redirect('index.php?page=mytickets');
        }
        $result = Tickets::requestRefund((int) $owned['ticket']['id'], Helpers::post('reason', ''));
        Helpers::flash($result['ok'] ? 'ok' : 'error', $result['message']);
        Helpers::redirect('index.php?page=mytickets');
    }

    private static function postResale(): void
    {
        $owned = self::ownedTicket(Helpers::postInt('ticket_id', 0));
        if ($owned === null) {
            Helpers::flash('error', 'That ticket was not found in your wallet.');
            Helpers::redirect('index.php?page=mytickets');
        }
        $result = Tickets::listForResale((int) $owned['ticket']['id'], (int) $owned['order']['id']);
        Helpers::flash($result['ok'] ? 'ok' : 'error', $result['message']);
        Helpers::redirect('index.php?page=mytickets');
    }

    private static function postWaitlist(): void
    {
        $game = self::gameRow(Helpers::postInt('game_id', 0));
        $name = Helpers::post('name', '');
        $email = Helpers::post('email', '');
        $phone = Helpers::post('phone', '');
        $seats = max(1, min(10, Helpers::postInt('seats_wanted', 1)));
        if ($game === null || $name === '' || !Helpers::validEmail($email) || $phone === '') {
            Helpers::flash('error', 'Pick a game and enter your name, a valid email and a phone number.');
            Helpers::redirect('index.php?page=mytickets');
        }
        Tickets::joinWaitlist((int) $game['id'], ['name' => $name, 'email' => $email, 'phone' => $phone], $seats);
        Helpers::flash('ok', 'You are on the waitlist for ' . $game['home_team'] . ' vs ' . $game['away_team'] . '.');
        Helpers::redirect('index.php?page=mytickets');
    }

    private static function postSeasonPass(): void
    {
        $ws = self::workspace();
        $leagueId = Helpers::postInt('league_id', 0);
        $name = Helpers::post('name', '');
        $email = Helpers::post('email', '');
        $phone = Helpers::post('phone', '');
        $league = $ws === null ? null : Database::fetch(
            "SELECT * FROM leagues WHERE id = ? AND workspace_id = ? AND status = 'published' LIMIT 1",
            [$leagueId, (int) $ws['id']]
        );
        if ($league === null || $name === '' || !Helpers::validEmail($email) || $phone === '') {
            Helpers::flash('error', 'Pick a league and enter your name, a valid email and a phone number.');
            Helpers::redirect('index.php?page=mytickets');
        }
        if (PlatformSettings::isMaintenance()) {
            Helpers::flash('error', PlatformSettings::maintenanceMessage());
            Helpers::redirect('index.php?page=mytickets');
        }
        $priceRow = Database::fetch(
            "SELECT setting_value FROM settings WHERE workspace_id = ? AND setting_key = 'season_pass_price' LIMIT 1",
            [(int) $ws['id']]
        );
        $price = $priceRow !== null ? (float) $priceRow['setting_value'] : 3500.0;
        $pass = Tickets::issueSeasonPass((int) $ws['id'], (int) $league['id'], ['name' => $name, 'email' => $email, 'phone' => $phone], $price);
        $_SESSION['gts_buyer_email'] = $email;
        $_SESSION['gts_buyer_phone'] = $phone;
        self::unlockWallet($phone);
        Helpers::flash('ok', 'Season pass issued for ' . $league['name'] . '. Pass code: ' . $pass['pass_code'] . '.');
        Helpers::redirect('index.php?page=mytickets');
    }
}
