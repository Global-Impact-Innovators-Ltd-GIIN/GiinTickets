<?php
// GIIN Ticketing System - shared page layout.
// Light mode is the default first paint: the HTML itself carries
// data-theme="light", and a tiny script in the head only applies a stored
// preference before anything renders. No em dashes or en dashes in this file.

namespace GTS\Lib;

class Layout
{
    /**
     * Page head. $forceTheme pins the theme for this page (the splash is
     * always dark) and skips the stored preference script. Otherwise the
     * page opens on the Platform Owner default theme (light is primary)
     * unless the visitor stored a dark choice.
     */
    public static function head(string $title, string $extraCss = '', ?string $forceTheme = null): string
    {
        $theme = $forceTheme ?? PlatformSettings::themeDefault();
        $themeScript = $forceTheme === null
            ? "<script>(function(){try{var t=localStorage.getItem('gts-theme');if(t==='dark'||t==='light'){document.documentElement.setAttribute('data-theme',t);}}catch(e){}})();</script>"
            : '';
        return '<!DOCTYPE html><html lang="en" data-theme="' . $theme . '"><head><meta charset="UTF-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">'
            . '<meta name="theme-color" content="#0b2a6b">'
            . '<title>' . Helpers::esc($title) . ' - ' . Helpers::esc(PlatformSettings::platformName()) . '</title>'
            . '<link rel="stylesheet" href="assets/css/app.css">'
            . $themeScript . $extraCss . '</head><body>';
    }

    /** Navbar: platform logo, workspace logo, theme toggle, back button. */
    public static function navbar(?array $workspace, string $backUrl = '', string $backLabel = 'Back'): string
    {
        // Both navbar logos go back to the start: the splash plays again,
        // then the hub opens. This applies on every screen, light and dark.
        // The platform name and logo come from Platform Settings, and
        // fall back to the built in name and logo when nothing is set.
        $logoPath = PlatformSettings::platformLogoPath() ?? 'assets/img/giin-tickets-logo.svg';
        $logo = '<a class="brand" href="index.php" data-tip="Back to the start, the splash plays again, then the hub opens"><img src="' . Helpers::esc($logoPath) . '" alt="' . Helpers::esc(PlatformSettings::platformName()) . ' logo" class="brand-logo"><span class="brand-name">' . Helpers::esc(PlatformSettings::platformName()) . '</span></a>';
        $ws = '';
        if ($workspace !== null) {
            $wsLogo = !empty($workspace['logo_path'])
                ? '<img src="' . Helpers::esc($workspace['logo_path']) . '" alt="' . Helpers::esc($workspace['name']) . ' logo" class="ws-logo">'
                : '<span class="ws-name">' . Helpers::esc($workspace['name']) . '</span>';
            $ws = '<a class="ws-badge" href="index.php" data-tip="Back to the start, the splash plays again, then the hub opens">' . $wsLogo . '</a>';
        }
        $back = $backUrl !== ''
            ? '<a class="back-btn" href="' . Helpers::esc($backUrl) . '" data-tip="' . Helpers::esc($backLabel) . '">&larr; ' . Helpers::esc($backLabel) . '</a>'
            : '';
        $toggle = '<button type="button" id="themeToggle" class="theme-toggle" aria-label="Switch between light and dark mode" aria-pressed="false" data-tip="Switch light and dark mode">'
            . '<svg class="icon-sun" viewBox="0 0 24 24" width="22" height="22" aria-hidden="true"><circle cx="12" cy="12" r="4.5" fill="currentColor"/><g stroke="currentColor" stroke-width="2" stroke-linecap="round"><line x1="12" y1="2" x2="12" y2="5"/><line x1="12" y1="19" x2="12" y2="22"/><line x1="2" y1="12" x2="5" y2="12"/><line x1="19" y1="12" x2="22" y2="12"/><line x1="4.9" y1="4.9" x2="7" y2="7"/><line x1="17" y1="17" x2="19.1" y2="19.1"/><line x1="4.9" y1="19.1" x2="7" y2="17"/><line x1="17" y1="7" x2="19.1" y2="4.9"/></g></svg>'
            . '<svg class="icon-moon" viewBox="0 0 24 24" width="22" height="22" aria-hidden="true"><path d="M20 13.5A8.5 8.5 0 0 1 10.5 4 8.5 8.5 0 1 0 20 13.5z" fill="currentColor"/></svg>'
            . '</button>';
        return '<header class="navbar"><div class="nav-inner">' . $back . $logo . $ws . $toggle . '</div></header>';
    }

    public static function footer(): string
    {
        return '<footer class="footer"><p>' . Helpers::esc(PlatformSettings::platformName()) . ' - GIIN Ticketing System (GTS). A Global Impact Innovators Ltd platform.</p></footer>'
            . '<script src="assets/js/app.js"></script></body></html>';
    }

    public static function page(string $title, ?array $workspace, string $body, string $backUrl = '', string $backLabel = 'Back', ?string $forceTheme = null): string
    {
        return self::head($title, '', $forceTheme) . self::navbar($workspace, $backUrl, $backLabel)
            . '<main class="page">' . $body . '</main>' . self::footer();
    }

    /** Small icon helper (inline SVG, currentColor). */
    /** Background colour for a county flag badge. */
    public static function flagColor(string $code): string
    {
        $code = strtoupper(trim($code));
        $colors = [
            'MON' => '#0b2a6b', 'NIM' => '#1e7a34', 'GBA' => '#c8102e',
            'MAR' => '#b8860b', 'RIV' => '#0f766e', 'SIN' => '#6a5ba4',
            'LOF' => '#c2410c', 'GGD' => '#7c4a21', 'SLE' => '#007a5e',
        ];
        if (!isset($colors[$code])) {
            $palette = ['#0b2a6b', '#1e7a34', '#c8102e', '#0f766e', '#6a5ba4', '#b8860b'];
            $colors[$code] = $palette[abs(crc32($code)) % count($palette)];
        }
        return $colors[$code];
    }

    /**
     * County flag badge: an uploaded flag image when staff uploaded one
     * for this county, otherwise the 3 letter county code on a county
     * colour. The same badge on fixture cards and on tickets. Uploaded
     * flags are looked up once per request and cached.
     */
    public static function flagImagePath(string $code): ?string
    {
        static $cache = null;
        if ($cache === null) {
            $cache = [];
            try {
                foreach (Database::fetchAll("SELECT code, image_path FROM flags WHERE image_path IS NOT NULL AND image_path <> ''") as $row) {
                    $cache[strtoupper((string) $row['code'])] = (string) $row['image_path'];
                }
            } catch (\Throwable $e) {
                $cache = [];
            }
        }
        return $cache[strtoupper(trim($code))] ?? null;
    }

    public static function flagBadge(string $code): string
    {
        $code = strtoupper(trim($code));
        $image = self::flagImagePath($code);
        if ($image !== null) {
            return '<img class="flag-img" src="' . Helpers::esc($image) . '" alt="' . Helpers::esc($code) . ' flag">';
        }
        return '<span class="flag-badge" style="background:' . self::flagColor($code) . '">' . Helpers::esc($code) . '</span>';
    }

    public static function icon(string $name): string
    {
        $paths = [
            'venue' => '<path d="M3 21h18M5 21V8l7-5 7 5v13M9 21v-6h6v6" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>',
            'money' => '<circle cx="12" cy="12" r="9" fill="none" stroke="currentColor" stroke-width="1.8"/><path d="M12 7v10M15 9.5c0-1.4-1.3-2.5-3-2.5s-3 1-3 2.5 1 1.8 3 2.3 3 1 3 2.2-1.3 2.5-3 2.5-3-1-3-2.5" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"/>',
            'calendar' => '<rect x="3" y="5" width="18" height="16" rx="2" fill="none" stroke="currentColor" stroke-width="1.8"/><path d="M3 10h18M8 3v4M16 3v4" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/>',
            'clock' => '<circle cx="12" cy="12" r="9" fill="none" stroke="currentColor" stroke-width="1.8"/><path d="M12 7v5l3.5 2" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/>',
            'ticket' => '<path d="M3 9V7a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2v2a2.5 2.5 0 0 0 0 5v2a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-2a2.5 2.5 0 0 0 0-5z" fill="none" stroke="currentColor" stroke-width="1.8"/><path d="M13 5v2M13 11v2M13 17v2" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/>',
            'gate' => '<path d="M4 21V5a2 2 0 0 1 2-2h12a2 2 0 0 1 2 2v16M2 21h20M9 21v-8h6v8" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>',
            'seat' => '<path d="M6 4v8a2 2 0 0 0 2 2h8a2 2 0 0 0 2-2V8a2 2 0 0 0-2-2h-2l-2 3H9L7 6H6zM5 15v4M19 15v4" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>',
            'users' => '<circle cx="9" cy="8" r="3.5" fill="none" stroke="currentColor" stroke-width="1.8"/><path d="M2.5 20c.8-3.2 3.4-5 6.5-5s5.7 1.8 6.5 5M16 4.5a3.5 3.5 0 0 1 0 7M17.5 15.5c2 .6 3.5 2 4 4.5" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/>',
            'chart' => '<path d="M4 20V10M10 20V4M16 20v-7M22 20H2" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/>',
            'shield' => '<path d="M12 2l8 3v6c0 5-3.5 9.3-8 11-4.5-1.7-8-6-8-11V5z" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/><path d="M8.5 12l2.5 2.5 4.5-5" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>',
            'check' => '<path d="M4 12.5l5 5L20 6.5" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/>',
            'refund' => '<path d="M9 14L4 9l5-5" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/><path d="M4 9h10a6 6 0 0 1 0 12h-3" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/>',
            'home' => '<path d="M3 11l9-8 9 8M5 10v10h5v-6h4v6h5V10" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>',
            'list' => '<path d="M8 6h13M8 12h13M8 18h13M3.5 6h.01M3.5 12h.01M3.5 18h.01" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>',
            'settings' => '<circle cx="12" cy="12" r="3.2" fill="none" stroke="currentColor" stroke-width="1.8"/><path d="M19 12a7 7 0 0 0-.1-1.2l2-1.5-2-3.4-2.3 1a7 7 0 0 0-2-1.2L14.2 3h-4l-.4 2.7a7 7 0 0 0-2 1.2l-2.3-1-2 3.4 2 1.5A7 7 0 0 0 5 12c0 .4 0 .8.1 1.2l-2 1.5 2 3.4 2.3-1a7 7 0 0 0 2 1.2l.4 2.7h4l.4-2.7a7 7 0 0 0 2-1.2l2.3 1 2-3.4-2-1.5c.1-.4.1-.8.1-1.2z" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linejoin="round"/>',
        ];
        $inner = $paths[$name] ?? $paths['ticket'];
        return '<svg class="ic" viewBox="0 0 24 24" width="18" height="18" aria-hidden="true">' . $inner . '</svg>';
    }

    /** Flash message block. */
    public static function flashes(): string
    {
        $out = '';
        foreach (['error', 'ok', 'info'] as $key) {
            $msg = Helpers::flash($key);
            if ($msg !== null) {
                $out .= '<div class="flash flash-' . $key . '">' . Helpers::esc($msg) . '</div>';
            }
        }
        return $out;
    }
}
