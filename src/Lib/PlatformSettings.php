<?php
// GIIN Ticketing System - platform-wide settings for the Platform Owner.
// Stored in the settings table with workspace_id 0 (the platform scope;
// real workspace ids start at 1), so no schema change is needed. Every
// setting has a default, so a fresh install behaves exactly as before
// until the Platform Owner changes something. Nothing here ever holds
// a workspace's sales, buyers or revenue. Integration keys (MTN, Orange,
// SMS, WhatsApp, Email, Webhooks) are set up in the guided cards at the bottom of
// the settings page: they are stored here, shown back only masked, never
// written to the audit log in full, and they only take effect once saved.
// Test mode stays on until a connection test passes and the owner switches
// a provider to live. No em dashes or en dashes.

namespace GTS\Lib;

class PlatformSettings
{
    /** Platform scope in the settings table. */
    public const WORKSPACE_ID = 0;

    /** Cached merged settings (defaults plus stored rows), or null. */
    private static ?array $cache = null;

    /** Cached definitions (core groups plus integration cards), or null. */
    private static ?array $definitionsCache = null;

    /**
     * Setting definitions, grouped for the settings page. Each key has a
     * label, a type, a default and a short hint. Types: text, email, tel,
     * int, select, checkbox, textarea, secret. A secret is a credential:
     * it is stored as given, shown back only masked, and validated
     * against the format named in its definition.
     */
    public static function definitions(): array
    {
        if (self::$definitionsCache !== null) {
            return self::$definitionsCache;
        }
        $core = [
            'identity' => [
                'title' => 'Platform identity',
                'icon' => 'users',
                'about' => 'The name, logo and support contact shown at the top of the platform. The support contact also appears on the Platform Owner sign in page.',
                'keys' => [
                    'platform_name' => ['label' => 'Platform name', 'type' => 'text', 'default' => 'GIIN Tickets', 'maxlength' => 100, 'hint' => 'Shown in the top bar and the page footer.'],
                    'platform_logo_path' => ['label' => 'Platform logo', 'type' => 'text', 'default' => '', 'maxlength' => 255, 'hint' => 'Path under assets/img, for example assets/img/giin-tickets-logo.svg. Leave empty to use the default logo.'],
                    'support_email' => ['label' => 'Support email', 'type' => 'email', 'default' => 'info@gts.giin.co.rw', 'maxlength' => 200, 'hint' => 'Where organisers and buyers are told to write for help.'],
                    'support_phone' => ['label' => 'Support phone', 'type' => 'tel', 'default' => '', 'maxlength' => 50, 'hint' => 'Phone shown beside the support email. Leave empty to show no phone.'],
                ],
            ],
            'theme' => [
                'title' => 'Theme',
                'icon' => 'settings',
                'about' => 'The theme a visitor sees first. Light is the primary mode. Anyone can still switch with the sun and moon toggle, and their own choice is remembered.',
                'keys' => [
                    'theme_default' => ['label' => 'Default theme', 'type' => 'select', 'options' => ['light' => 'Light (primary)', 'dark' => 'Dark (secondary)'], 'default' => 'light', 'hint' => 'Light is the primary mode, dark is the secondary mode.'],
                ],
            ],
            'workspaces' => [
                'title' => 'Workspace defaults',
                'icon' => 'venue',
                'about' => 'The starting point for every new workspace. These are copied into a workspace when it is created, and the workspace can change its own values after that.',
                'keys' => [
                    'default_plan' => ['label' => 'Default plan', 'type' => 'select', 'options' => ['standard' => 'Standard', 'ministry' => 'Ministry', 'premium' => 'Premium'], 'default' => 'standard', 'hint' => 'Plan given to a workspace created without a plan picked.'],
                    'default_currency' => ['label' => 'Default currency', 'type' => 'select', 'options' => ['LD' => 'Liberian dollars (LD)', 'USD' => 'US dollars (USD)'], 'default' => 'LD', 'hint' => 'Currency new workspaces price tickets in.'],
                    'default_hold_minutes' => ['label' => 'Default seat hold (minutes)', 'type' => 'int', 'min' => 1, 'max' => 60, 'default' => '10', 'hint' => 'How long a picked seat is held for a buyer before it is freed again.'],
                    'default_refund_hours' => ['label' => 'Default refund window (hours)', 'type' => 'int', 'min' => 0, 'max' => 168, 'default' => '24', 'hint' => 'Refunds are allowed until this many hours before kickoff. 0 means no refunds.'],
                    'max_workspaces' => ['label' => 'Workspace limit', 'type' => 'int', 'min' => 0, 'max' => 1000, 'default' => '0', 'hint' => 'Most workspaces allowed at once, not counting closed ones. 0 means no limit.'],
                ],
            ],
            'payments' => [
                'title' => 'Payment providers',
                'icon' => 'money',
                'about' => 'Which payment methods buyers are offered. Switching a provider off hides it at checkout and refuses it if it is sent anyway. The keys for each provider are set up in the integration cards below, one card per provider, with a test before anything goes live.',
                'keys' => [
                    'pay_mtn_test' => ['label' => 'MTN Mobile Money in test mode', 'type' => 'checkbox', 'default' => '1', 'hint' => 'Offer MTN Mobile Money at checkout (test mode).'],
                    'pay_orange_test' => ['label' => 'Orange Money in test mode', 'type' => 'checkbox', 'default' => '1', 'hint' => 'Offer Orange Money at checkout (test mode).'],
                    'pay_card_test' => ['label' => 'Bank Card in test mode', 'type' => 'checkbox', 'default' => '1', 'hint' => 'Offer Bank Card at checkout (test mode).'],
                ],
            ],
            'security' => [
                'title' => 'Security',
                'icon' => 'shield',
                'about' => 'Sign in safety for every staff account, and how long audit history is kept. A locked account is refused even with the right password until the lockout ends.',
                'keys' => [
                    'session_timeout_minutes' => ['label' => 'Session timeout (minutes)', 'type' => 'int', 'min' => 5, 'max' => 480, 'default' => '60', 'hint' => 'Staff are signed out after this long with no activity.'],
                    'max_failed_attempts' => ['label' => 'Failed sign ins before lockout', 'type' => 'int', 'min' => 3, 'max' => 20, 'default' => '5', 'hint' => 'How many wrong passwords in a row lock an account.'],
                    'lockout_minutes' => ['label' => 'Lockout length (minutes)', 'type' => 'int', 'min' => 5, 'max' => 120, 'default' => '15', 'hint' => 'How long a locked account stays locked.'],
                    'audit_retention_days' => ['label' => 'Audit log kept (days)', 'type' => 'int', 'min' => 30, 'max' => 3650, 'default' => '365', 'hint' => 'Audit entries older than this are removed by the prune button below.'],
                ],
            ],
            'notifications' => [
                'title' => 'Notifications',
                'icon' => 'check',
                'about' => 'System alerts to the Platform Owner, for example when a rent request arrives or maintenance mode changes. Alerts go through the mail system, which stays in test mode until real SMTP details are supplied in the Email card below.',
                'keys' => [
                    'notify_alerts' => ['label' => 'Send system alerts', 'type' => 'checkbox', 'default' => '0', 'hint' => 'Email the Platform Owner when something on the system needs attention.'],
                    'notify_email' => ['label' => 'Alert email', 'type' => 'email', 'default' => '', 'maxlength' => 200, 'hint' => 'Where system alerts are sent. Leave empty to send none.'],
                ],
            ],
            'maintenance' => [
                'title' => 'Maintenance mode',
                'icon' => 'clock',
                'about' => 'Pause ticket sales for the whole system. Buyers see the message on the home page and at events, and no new order or season pass can be created while it is on. Tickets already bought still scan at the gate.',
                'keys' => [
                    'maintenance_mode' => ['label' => 'Maintenance mode on', 'type' => 'checkbox', 'default' => '0', 'hint' => 'Switch on to pause all ticket sales.'],
                    'maintenance_message' => ['label' => 'Message to buyers', 'type' => 'textarea', 'default' => 'Ticket sales are paused for maintenance. Please try again later.', 'maxlength' => 300, 'hint' => 'The message buyers see while sales are paused.'],
                ],
            ],
            'privacy' => [
                'title' => 'Data and privacy',
                'icon' => 'list',
                'about' => 'The rules that keep organiser business data locked. Consent to view business data can expire, and the locked message is the one organisers see quoted back to them.',
                'keys' => [
                    'consent_valid_days' => ['label' => 'Consent valid for (days)', 'type' => 'int', 'min' => 0, 'max' => 3650, 'default' => '0', 'hint' => 'Days an approved consent unlocks business data. 0 means it never expires.'],
                    'locked_data_notice' => ['label' => 'Locked data message', 'type' => 'textarea', 'default' => 'Ticket counts, buyers, amounts and revenue for this workspace are locked. The Platform Owner cannot see them until the organiser approves a consent request, or a court order is recorded with a reference.', 'maxlength' => 500, 'hint' => 'Shown on a workspace page while its business data is locked.'],
                ],
            ],
        ];
        // The six guided integration cards come after the core groups.
        self::$definitionsCache = array_merge($core, Integrations::groups());
        return self::$definitionsCache;
    }

    /** Default value for one key, or null when the key is unknown. */
    public static function defaultFor(string $key): ?string
    {
        foreach (self::definitions() as $group) {
            if (isset($group['keys'][$key])) {
                return (string) $group['keys'][$key]['default'];
            }
        }
        return null;
    }

    /** Definition for one key, or null when the key is unknown. */
    public static function definitionFor(string $key): ?array
    {
        foreach (self::definitions() as $group) {
            if (isset($group['keys'][$key])) {
                return $group['keys'][$key];
            }
        }
        return null;
    }

    /** All platform settings: stored values over the defaults. Never throws. */
    public static function all(): array
    {
        if (self::$cache !== null) {
            return self::$cache;
        }
        $merged = [];
        foreach (self::definitions() as $group) {
            foreach ($group['keys'] as $key => $def) {
                $merged[$key] = (string) $def['default'];
            }
        }
        try {
            foreach (Database::fetchAll("SELECT setting_key, setting_value FROM settings WHERE workspace_id = ?", [self::WORKSPACE_ID]) as $row) {
                $key = (string) $row['setting_key'];
                if (array_key_exists($key, $merged)) {
                    $merged[$key] = (string) ($row['setting_value'] ?? '');
                }
            }
        } catch (\Throwable $e) {
            // A page must never break because settings cannot be read.
        }
        // Secrets are never handed out in full: the merged value is the
        // mask, and the real key is read back only through secret().
        foreach (self::definitions() as $group) {
            foreach ($group['keys'] as $key => $def) {
                if (($def['type'] ?? '') === 'secret' && isset($merged[$key])) {
                    $merged[$key] = self::maskSecret($merged[$key]);
                }
            }
        }
        self::$cache = $merged;
        return $merged;
    }

    /** One platform setting value, or its default. Never throws. */
    public static function get(string $key): ?string
    {
        $all = self::all();
        return $all[$key] ?? self::defaultFor($key);
    }

    /**
     * Mask a stored secret for display: first 4 characters, then dots,
     * then the last 4. Short values are all dots. An empty value stays
     * empty, so an unset key never looks set.
     */
    public static function maskSecret(string $value): string
    {
        if ($value === '') {
            return '';
        }
        if (strlen($value) <= 8) {
            return '........';
        }
        return substr($value, 0, 4) . '........' . substr($value, -4);
    }

    /**
     * Raw stored value for one key, or null when nothing is stored.
     * Reads the settings table directly and never throws, so it is safe
     * to call from definitions() and from the test runner.
     */
    public static function storedValue(string $key): ?string
    {
        try {
            $row = Database::fetch(
                "SELECT setting_value FROM settings WHERE workspace_id = ? AND setting_key = ? LIMIT 1",
                [self::WORKSPACE_ID, $key]
            );
        } catch (\Throwable $e) {
            return null;
        }
        if ($row === null) {
            return null;
        }
        return (string) ($row['setting_value'] ?? '');
    }

    /**
     * Raw stored value of a secret key, or an empty string when unset.
     * This is the only way the full key is read back; get() returns the
     * mask instead, so a key is never shown in full on a page.
     */
    public static function secret(string $key): string
    {
        return (string) (self::storedValue($key) ?? '');
    }

    /**
     * Store a value for a key that is not in definitions(), such as a
     * last test result. Never throws: a failed write must not break a
     * settings save. Also clears the definitions cache, because the
     * integration cards show the last test result.
     */
    public static function storeRaw(string $key, string $value): void
    {
        try {
            $driver = Database::driver();
            if ($driver === 'sqlite') {
                Database::run(
                    "INSERT OR REPLACE INTO settings (workspace_id, setting_key, setting_value) VALUES (?, ?, ?)",
                    [self::WORKSPACE_ID, $key, $value]
                );
            } else {
                Database::run(
                    "INSERT INTO settings (workspace_id, setting_key, setting_value) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)",
                    [self::WORKSPACE_ID, $key, $value]
                );
            }
        } catch (\Throwable $e) {
            // A last test result is a nicety; losing it must not break a save.
        }
        self::$definitionsCache = null;
    }

    /**
     * Stored portal value for one key, or null when nothing was saved or
     * the saved value is empty. A portal value only takes effect once the
     * owner has actually saved it; until then config.php rules.
     */
    private static function portalOverride(string $key): ?string
    {
        $value = self::storedValue($key);
        return $value === null || $value === '' ? null : $value;
    }

    /**
     * Config for one section (mail, sms, whatsapp, payments) with the portal values
     * layered on top of config.php. A portal value only wins when the
     * owner has saved a non-empty value for it; an empty portal field
     * never blanks a config value, and a fresh install behaves exactly
     * as before. Never throws: on any error the plain config is used.
     */
    public static function effectiveConfig(string $section): array
    {
        try {
            $base = [];
            if (function_exists('gts_config')) {
                $base = (array) (gts_config($section) ?? []);
            }
            if ($section === 'mail') {
                $mode = self::portalOverride('int_mail_mode');
                if ($mode !== null) {
                    // Off means nothing is sent for real, which is what
                    // test mode already does (mail is only logged).
                    $base['mode'] = $mode === 'live' ? 'smtp' : 'test';
                }
                foreach (['host' => 'int_mail_host', 'username' => 'int_mail_username', 'from' => 'int_mail_from'] as $cfgKey => $setKey) {
                    $v = self::portalOverride($setKey);
                    if ($v !== null) {
                        $base[$cfgKey] = $v;
                    }
                }
                $port = self::portalOverride('int_mail_port');
                if ($port !== null) {
                    $base['port'] = (int) $port;
                }
                $pass = self::secret('int_mail_password');
                if ($pass !== '') {
                    $base['password'] = $pass;
                }
            } elseif ($section === 'sms') {
                $mode = self::portalOverride('int_sms_mode');
                if ($mode !== null) {
                    $base['mode'] = $mode === 'live' ? 'live' : 'test';
                }
                $endpoint = self::portalOverride('int_sms_endpoint');
                if ($endpoint !== null) {
                    $base['endpoint'] = $endpoint;
                }
                $apiKey = self::secret('int_sms_api_key');
                if ($apiKey !== '') {
                    $base['api_key'] = $apiKey;
                }
                $sender = self::portalOverride('int_sms_sender');
                if ($sender !== null) {
                    $base['sender'] = $sender;
                }
            } elseif ($section === 'whatsapp') {
                $mode = self::portalOverride('int_wa_mode');
                if ($mode !== null) {
                    $base['mode'] = $mode === 'live' ? 'live' : 'test';
                }
                $numberId = self::portalOverride('int_wa_phone_number_id');
                if ($numberId !== null) {
                    $base['phone_number_id'] = $numberId;
                }
                $token = self::secret('int_wa_access_token');
                if ($token !== '') {
                    $base['access_token'] = $token;
                }
                $template = self::portalOverride('int_wa_template');
                if ($template !== null) {
                    $base['template'] = $template;
                }
                $language = self::portalOverride('int_wa_language');
                if ($language !== null) {
                    $base['language'] = $language;
                }
            } elseif ($section === 'payments') {
                $mtn = (array) ($base['mtn'] ?? []);
                $env = self::portalOverride('int_mtn_env');
                if ($env !== null) {
                    $mtn['environment'] = $env === 'live' ? 'production' : 'sandbox';
                }
                $sub = self::secret('int_mtn_sub_key');
                if ($sub !== '') {
                    $mtn['subscription_key'] = $sub;
                }
                $user = self::secret('int_mtn_api_user');
                if ($user !== '') {
                    $mtn['api_user'] = $user;
                }
                $key = self::secret('int_mtn_api_key');
                if ($key !== '') {
                    $mtn['api_key'] = $key;
                }
                $base['mtn'] = $mtn;
                $orange = (array) ($base['orange'] ?? []);
                $env = self::portalOverride('int_org_env');
                if ($env !== null) {
                    $orange['environment'] = $env === 'live' ? 'production' : 'sandbox';
                }
                $merchant = self::secret('int_org_merchant_key');
                if ($merchant !== '') {
                    $orange['merchant_key'] = $merchant;
                }
                $key = self::secret('int_org_api_key');
                if ($key !== '') {
                    $orange['api_key'] = $key;
                }
                $base['orange'] = $orange;
            }
            return $base;
        } catch (\Throwable $e) {
            if (function_exists('gts_config')) {
                return (array) (gts_config($section) ?? []);
            }
            return [];
        }
    }

    /** Save one platform setting. Unknown keys are refused. */
    public static function set(string $key, string $value): void
    {
        if (self::definitionFor($key) === null) {
            throw new \InvalidArgumentException('Unknown platform setting: ' . $key);
        }
        $driver = Database::driver();
        if ($driver === 'sqlite') {
            Database::run(
                "INSERT OR REPLACE INTO settings (workspace_id, setting_key, setting_value) VALUES (?, ?, ?)",
                [self::WORKSPACE_ID, $key, $value]
            );
        } else {
            Database::run(
                "INSERT INTO settings (workspace_id, setting_key, setting_value) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)",
                [self::WORKSPACE_ID, $key, $value]
            );
        }
        self::$cache = null;
        if (str_starts_with($key, 'int_')) {
            self::$definitionsCache = null;
        }
        // A ticked test box runs the connection test after the save, then
        // resets itself so the next page load shows it unticked.
        if (isset(Integrations::TEST_KEYS[$key]) && $value === '1') {
            Integrations::runTest(Integrations::TEST_KEYS[$key]);
            self::set($key, '0');
        }
    }

    /**
     * Validate a raw submitted value for one key.
     * Returns [ok, clean value, error message]. Checkboxes are on when
     * the raw value is present at all, which is how a browser sends them.
     */
    public static function validate(string $key, $raw, bool $present): array
    {
        $def = self::definitionFor($key);
        if ($def === null) {
            return [false, '', 'Unknown setting.'];
        }
        $type = $def['type'];
        if ($type === 'checkbox') {
            return [true, $present ? '1' : '0', ''];
        }
        if (!$present) {
            // A key left out of the submitted form keeps its current
            // value. This lets a partial save (for example a form that
            // posts only the core keys) leave the integration keys
            // untouched instead of blanking them.
            return [true, (string) (self::get($key) ?? ''), ''];
        }
        $value = trim((string) $raw);
        if ($type === 'secret') {
            $mask = self::maskSecret(self::secret($key));
            if ($value === '' || $value === $mask) {
                // Empty or the mask means "keep the saved key". A saved
                // key is never cleared by an empty box.
                return [true, $mask, ''];
            }
            $format = $def['format'] ?? 'any';
            $label = $def['label'];
            if ($format === 'uuid' && !preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $value)) {
                return [false, '', 'The ' . $label . ' does not look right. Copy it exactly from the provider portal. It looks like 123e4567-e89b-12d3-a456-426614174000.'];
            }
            if ($format === 'key' && !preg_match('/^[A-Za-z0-9_\-]{16,}$/', $value)) {
                return [false, '', 'The ' . $label . ' does not look right. Copy it in full from the provider portal, at least 16 letters and numbers.'];
            }
            if ($format === 'phone' && !preg_match('/^\+?[0-9][0-9 ]{8,}$/', $value)) {
                return [false, '', 'The ' . $label . ' does not look right. Type it with the country code, for example +250 788 123 456.'];
            }
            return [true, $value, ''];
        }
        if ($type === 'select') {
            if (!array_key_exists($value, $def['options'])) {
                return [false, '', 'Pick one of the listed options.'];
            }
            // A provider only goes live after its connection test passes.
            if ($value === 'live' && isset(Integrations::LIVE_KEYS[$key]) && !Integrations::lastTestPassed(Integrations::LIVE_KEYS[$key])) {
                return [false, '', 'Test this connection first and make sure it passes, then switch it to Live.'];
            }
            return [true, $value, ''];
        }
        if ($type === 'int') {
            if (!preg_match('/^-?\d+$/', $value)) {
                return [false, '', 'Enter a whole number.'];
            }
            $n = (int) $value;
            if ($n < (int) $def['min'] || $n > (int) $def['max']) {
                return [false, '', 'Enter a number from ' . $def['min'] . ' to ' . $def['max'] . '.'];
            }
            return [true, (string) $n, ''];
        }
        if ($type === 'email') {
            if ($value !== '' && !Helpers::validEmail($value)) {
                return [false, '', 'Enter a valid email address, or leave it empty.'];
            }
            return [true, $value, ''];
        }
        if ($type === 'text' || $type === 'tel' || $type === 'textarea') {
            if ($key === 'platform_name' && $value === '') {
                return [false, '', 'The platform name cannot be empty.'];
            }
            if ($key === 'platform_logo_path' && $value !== '') {
                if (!preg_match('#^assets/img/[A-Za-z0-9._-]+\.(svg|png|jpg|jpeg)$#', $value)) {
                    return [false, '', 'The logo must be a file under assets/img, for example assets/img/giin-tickets-logo.svg.'];
                }
            }
            if ($key === 'int_sms_endpoint' && $value !== '' && !str_starts_with($value, 'http://') && !str_starts_with($value, 'https://')) {
                return [false, '', 'The Send address must start with https://. Copy the full address from your SMS provider.'];
            }
            if ($key === 'int_sms_test_phone' && $value !== '' && !preg_match('/^\+?[0-9][0-9 ]{8,}$/', $value)) {
                return [false, '', 'The Test phone does not look right. Type it with the country code, for example +250 788 123 456.'];
            }
            if ($key === 'int_wa_test_phone' && $value !== '' && !preg_match('/^\+?[0-9][0-9 ]{8,}$/', $value)) {
                return [false, '', 'The Test phone does not look right. Type it with the country code, for example +250 788 123 456.'];
            }
            $max = (int) ($def['maxlength'] ?? 500);
            if (strlen($value) > $max) {
                return [false, '', 'Keep it to ' . $max . ' characters or fewer.'];
            }
            return [true, $value, ''];
        }
        return [false, '', 'Unknown setting type.'];
    }

    /** Platform name shown in the top bar and footer. */
    public static function platformName(): string
    {
        $name = trim((string) (self::get('platform_name') ?? ''));
        return $name !== '' ? $name : 'GIIN Tickets';
    }

    /** Platform logo path, or null to use the default logo. */
    public static function platformLogoPath(): ?string
    {
        $path = trim((string) (self::get('platform_logo_path') ?? ''));
        if ($path === '') {
            return null;
        }
        if (!preg_match('#^assets/img/[A-Za-z0-9._-]+\.(svg|png|jpg|jpeg)$#', $path)) {
            return null;
        }
        return $path;
    }

    /** Support contact shown on the Platform Owner sign in page. */
    public static function supportContact(): string
    {
        $email = trim((string) (self::get('support_email') ?? ''));
        $phone = trim((string) (self::get('support_phone') ?? ''));
        if ($email === '' && $phone === '') {
            return '';
        }
        if ($email !== '' && $phone !== '') {
            return $email . ' - ' . $phone;
        }
        return $email . $phone;
    }

    /** Default theme for a visitor with no saved choice. */
    public static function themeDefault(): string
    {
        $theme = (string) (self::get('theme_default') ?? 'light');
        return $theme === 'dark' ? 'dark' : 'light';
    }

    /** True while ticket sales are paused for maintenance. */
    public static function isMaintenance(): bool
    {
        return (string) (self::get('maintenance_mode') ?? '0') === '1';
    }

    /** Message buyers see while sales are paused. */
    public static function maintenanceMessage(): string
    {
        $msg = trim((string) (self::get('maintenance_message') ?? ''));
        return $msg !== '' ? $msg : 'Ticket sales are paused for maintenance. Please try again later.';
    }

    /** True when the workspace limit is reached (closed workspaces do not count). */
    public static function workspacesAtLimit(): bool
    {
        $max = (int) (self::get('max_workspaces') ?? 0);
        if ($max <= 0) {
            return false;
        }
        try {
            $count = (int) Database::fetchColumn("SELECT COUNT(*) FROM workspaces WHERE status <> 'closed'");
        } catch (\Throwable $e) {
            return false;
        }
        return $count >= $max;
    }

    /**
     * Copy the workspace defaults into a newly created workspace, but
     * only for keys the workspace does not already have. The workspace
     * can change its own values after that.
     */
    public static function seedWorkspaceDefaults(int $workspaceId): void
    {
        $map = [
            'currency' => (string) (self::get('default_currency') ?? 'LD'),
            'hold_minutes' => (string) (self::get('default_hold_minutes') ?? '10'),
            'refund_hours_before_kickoff' => (string) (self::get('default_refund_hours') ?? '24'),
        ];
        foreach ($map as $key => $value) {
            try {
                $exists = Database::fetch(
                    "SELECT setting_key FROM settings WHERE workspace_id = ? AND setting_key = ? LIMIT 1",
                    [$workspaceId, $key]
                );
                if ($exists === null) {
                    Database::run(
                        "INSERT INTO settings (workspace_id, setting_key, setting_value) VALUES (?, ?, ?)",
                        [$workspaceId, $key, $value]
                    );
                }
            } catch (\Throwable $e) {
                // Seeding is a nicety; a failure must never block the create.
            }
        }
    }

    /**
     * Failed sign in attempts for one email inside the lockout window.
     * Counts the audit rows both sign in pages write on a failure.
     */
    public static function failedAttempts(string $email): int
    {
        $minutes = (int) (self::get('lockout_minutes') ?? 15);
        if ($minutes <= 0) {
            $minutes = 15;
        }
        $since = gmdate('Y-m-d H:i:s', time() - $minutes * 60);
        $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $email);
        try {
            $count = Database::fetchColumn(
                "SELECT COUNT(*) FROM audit_log WHERE action IN ('platform_login_failed', 'staff_login_failed') AND details LIKE ? ESCAPE '\\' AND created_at >= ?",
                ['%for ' . $escaped, $since]
            );
        } catch (\Throwable $e) {
            return 0;
        }
        return (int) $count;
    }

    /** True when an email is locked out after too many failed sign ins. */
    public static function isLockedOut(string $email): bool
    {
        $max = (int) (self::get('max_failed_attempts') ?? 5);
        if ($max <= 0) {
            return false;
        }
        return self::failedAttempts($email) >= $max;
    }

    /**
     * Send a system alert to the Platform Owner, if alerts are switched
     * on and an alert email is set. Best effort only: a failure to queue
     * the alert never breaks the action that raised it. In test mode the
     * mail is written to the outbox, never sent for real.
     */
    public static function notifyAlert(string $subject, string $message): void
    {
        if ((string) (self::get('notify_alerts') ?? '0') !== '1') {
            return;
        }
        $to = trim((string) (self::get('notify_email') ?? ''));
        if ($to === '' || !Helpers::validEmail($to)) {
            return;
        }
        try {
            Mailer::send($to, $subject, '<p>' . Helpers::esc($message) . '</p>', $message);
        } catch (\Throwable $e) {
            // Alerts must never break the action that raised them.
        }
    }
}
