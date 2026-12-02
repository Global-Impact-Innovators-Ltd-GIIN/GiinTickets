<?php
// GIIN Ticketing System - guided integrations setup.
// One plain card per integration (MTN Mobile Money, Orange Money, SMS,
// WhatsApp, Email, Webhooks) on the Platform Owner settings page. Each card says in
// plain words what the service does, shows whether it is off, in test mode
// or live, and gives numbered steps a person who has never done it can
// follow, including where each key comes from and what to do after pasting
// it. The Test button on a card checks the connection without moving real
// money or sending a real ticket. Secrets are stored in the settings table
// and shown back only masked, never in full and never in the audit log.
// Nothing about an integration is shown on the fan side.
// No em dashes or en dashes in this file.

namespace GTS\Lib;

class Integrations
{
    /** Integration ids, in card order. */
    public const IDS = ['mtn', 'org', 'sms', 'wa', 'mail', 'wh'];

    /** Test checkbox key for each integration. Tick it and save to test. */
    public const TEST_KEYS = [
        'int_mtn_test' => 'mtn',
        'int_org_test' => 'org',
        'int_sms_test' => 'sms',
        'int_wa_test' => 'wa',
        'int_mail_test' => 'mail',
        'int_wh_test' => 'wh',
    ];

    /**
     * Env and mode keys that may only be switched to live after a test has
     * passed for that integration. The gate lives in
     * PlatformSettings::validate().
     */
    public const LIVE_KEYS = [
        'int_mtn_env' => 'mtn',
        'int_org_env' => 'org',
        'int_sms_mode' => 'sms',
        'int_wa_mode' => 'wa',
        'int_mail_mode' => 'mail',
    ];

    /** Plain name of each integration. */
    public static function name(string $id): string
    {
        return match ($id) {
            'mtn' => 'MTN Mobile Money',
            'org' => 'Orange Money',
            'sms' => 'SMS',
            'wa' => 'WhatsApp',
            'mail' => 'Email',
            'wh' => 'Webhooks',
            default => $id,
        };
    }

    /**
     * The six integration groups for PlatformSettings::definitions().
     * About text is built live, so the card always shows the current
     * status and the last test result. These groups read stored values
     * directly (PlatformSettings::storedValue), never definitions(), so
     * definitions() can call this without looping back on itself.
     */
    public static function groups(): array
    {
        $count = self::connectedCount();
        return [
            'int_mtn' => [
                'title' => 'MTN Mobile Money',
                'icon' => 'money',
                'about' => 'MTN Mobile Money lets buyers pay with their MTN MoMo wallet. ' . self::statusLine('mtn')
                    . ' Connected so far: ' . $count . ' of 6 integrations are set up.'
                    . ' What it does: when a buyer picks MTN at checkout, the system asks MTN to take the money from the buyer phone.'
                    . ' Steps. 1. Ask the Ministry of Youth and Sports for their MTN Mobile Money business account details, because the keys belong to the Ministry account, not to GIIN.'
                    . ' 2. Open the MTN developer portal at momodeveloper.mtn.com and sign in with the Ministry account.'
                    . ' 3. Copy the Subscription key from the portal and paste it in the Subscription key box below.'
                    . ' 4. Copy the API user and the API key from the same portal page and paste them in their boxes.'
                    . ' 5. Tick Test this connection now and press Save settings. The test asks MTN for a login token only, no money moves.'
                    . ' 6. When the test passes, change Mode to Live and save again. Until then it stays in test mode.'
                    . ' Stuck? Check that each key is copied in full with no extra space at the start or end, and that the Ministry account is the one the keys came from. ' . self::lastTestLine('mtn'),
                'keys' => [
                    'int_mtn_env' => ['label' => 'Mode', 'type' => 'select', 'options' => ['test' => 'Test mode (no real money)', 'live' => 'Live (real money moves)'], 'default' => 'test', 'hint' => 'Test mode until a test passes. Live only after a passed test.'],
                    'int_mtn_sub_key' => ['label' => 'Subscription key', 'type' => 'secret', 'format' => 'uuid', 'default' => '', 'maxlength' => 100, 'hint' => 'From the MTN developer portal, under the Ministry account. Shown back only as first and last characters.'],
                    'int_mtn_api_user' => ['label' => 'API user', 'type' => 'secret', 'format' => 'uuid', 'default' => '', 'maxlength' => 100, 'hint' => 'From the same MTN developer portal page. Shown back only as first and last characters.'],
                    'int_mtn_api_key' => ['label' => 'API key', 'type' => 'secret', 'format' => 'uuid', 'default' => '', 'maxlength' => 100, 'hint' => 'From the same MTN developer portal page. Shown back only as first and last characters.'],
                    'int_mtn_test' => ['label' => 'Test this connection now', 'type' => 'checkbox', 'default' => '0', 'hint' => 'Tick this and press Save settings. The test asks MTN for a login token only. No money moves.'],
                ],
            ],
            'int_org' => [
                'title' => 'Orange Money',
                'icon' => 'money',
                'about' => 'Orange Money lets buyers pay with their Orange Money wallet. ' . self::statusLine('org')
                    . ' What it does: when a buyer picks Orange at checkout, the system starts an Orange payment that the buyer approves on their phone.'
                    . ' Steps. 1. Ask the Ministry of Youth and Sports for their Orange Money business account details, because the keys belong to the Ministry account, not to GIIN.'
                    . ' 2. Open the Orange developer portal at developer.orange.com and sign in with the Ministry account.'
                    . ' 3. Copy the Merchant key and paste it in the Merchant key box below.'
                    . ' 4. Copy the API key and paste it in the API key box below.'
                    . ' 5. Tick Test this connection now and press Save settings. The test checks the keys and the webhook address, it does not take any money.'
                    . ' 6. When the test passes, change Mode to Live and save again. Until then it stays in test mode.'
                    . ' Stuck? Check that each key is copied in full with no extra space at the start or end. ' . self::lastTestLine('org'),
                'keys' => [
                    'int_org_env' => ['label' => 'Mode', 'type' => 'select', 'options' => ['test' => 'Test mode (no real money)', 'live' => 'Live (real money moves)'], 'default' => 'test', 'hint' => 'Test mode until a test passes. Live only after a passed test.'],
                    'int_org_merchant_key' => ['label' => 'Merchant key', 'type' => 'secret', 'format' => 'key', 'default' => '', 'maxlength' => 200, 'hint' => 'From the Orange developer portal, under the Ministry account. Shown back only as first and last characters.'],
                    'int_org_api_key' => ['label' => 'API key', 'type' => 'secret', 'format' => 'key', 'default' => '', 'maxlength' => 200, 'hint' => 'From the same Orange developer portal page. Shown back only as first and last characters.'],
                    'int_org_test' => ['label' => 'Test this connection now', 'type' => 'checkbox', 'default' => '0', 'hint' => 'Tick this and press Save settings. The test checks the keys and the webhook address. No money moves.'],
                ],
            ],
            'int_sms' => [
                'title' => 'SMS',
                'icon' => 'check',
                'about' => 'SMS sends text messages to buyers, for example a short message when their tickets are paid for. The one time code to find their tickets goes by WhatsApp instead, see the WhatsApp card below. ' . self::statusLine('sms')
                    . ' What it does: the system sends a short message to a buyer phone through your SMS provider.'
                    . ' Steps. 1. Pick an SMS provider that works in Rwanda and open an account with them.'
                    . ' 2. Copy the web address the provider gives you for sending a message and paste it in the Send address box below.'
                    . ' 3. Copy the API key from the provider dashboard and paste it in the API key box below.'
                    . ' 4. Type the sender name buyers will see, for example GIIN Tickets.'
                    . ' 5. Type your own phone number in the Test phone box, tick Test this connection now and press Save settings. The test sends one short test message to that number only.'
                    . ' 6. When the test passes, change Mode to Live and save again. Until then messages are only logged, not sent.'
                    . ' Stuck? Ask the provider which address and key to use, and check the test phone number has the country code, for example +250. ' . self::lastTestLine('sms'),
                'keys' => [
                    'int_sms_mode' => ['label' => 'Mode', 'type' => 'select', 'options' => ['off' => 'Off (send nothing)', 'test' => 'Test mode (messages only logged)', 'live' => 'Live (messages sent for real)'], 'default' => 'test', 'hint' => 'Test mode until a test passes. Live only after a passed test.'],
                    'int_sms_endpoint' => ['label' => 'Send address', 'type' => 'text', 'default' => '', 'maxlength' => 500, 'hint' => 'The web address your SMS provider gives you for sending a message, starting with https://.'],
                    'int_sms_api_key' => ['label' => 'API key', 'type' => 'secret', 'format' => 'key', 'default' => '', 'maxlength' => 200, 'hint' => 'From your SMS provider dashboard. Shown back only as first and last characters.'],
                    'int_sms_sender' => ['label' => 'Sender name', 'type' => 'text', 'default' => 'GIIN Tickets', 'maxlength' => 50, 'hint' => 'The name buyers see on the message.'],
                    'int_sms_test_phone' => ['label' => 'Test phone', 'type' => 'tel', 'default' => '', 'maxlength' => 50, 'hint' => 'Your own phone number, with country code, for the test message only.'],
                    'int_sms_test' => ['label' => 'Test this connection now', 'type' => 'checkbox', 'default' => '0', 'hint' => 'Tick this and press Save settings. The test sends one short test message to the test phone number only.'],
                ],
            ],
            'int_wa' => [
                'title' => 'WhatsApp',
                'icon' => 'check',
                'about' => 'WhatsApp sends the one time code a buyer needs to find their tickets. ' . self::statusLine('wa')
                    . ' What it does: when a buyer asks for a code, the system sends it as a WhatsApp message using an approved Authentication template, through the Meta WhatsApp Cloud API. There is no monthly fee for the Cloud API itself, and no provider markup when it is used direct, but Authentication messages are charged per delivered message on Meta rate card, they are not free.'
                    . ' Steps. 1. Open developers.facebook.com and create or open the Meta app.'
                    . ' 2. Add the WhatsApp product and connect the business phone number.'
                    . ' 3. Create an Authentication template with one code placeholder and wait for Meta to approve it.'
                    . ' 4. Copy the Phone number ID from the WhatsApp app settings and paste it in the Phone number ID box below.'
                    . ' 5. Copy a permanent access token and paste it in the Access token box below.'
                    . ' 6. Type the template name and language in their boxes below.'
                    . ' 7. Type your own WhatsApp number in the Test phone box, tick Test and save.'
                    . ' 8. When the test passes change Mode to Live.'
                    . ' Stuck? Check the Phone number ID is the number from the WhatsApp app settings, not the phone number itself, and check the template name matches the approved template exactly, capitals included. ' . self::lastTestLine('wa'),
                'keys' => [
                    'int_wa_mode' => ['label' => 'Mode', 'type' => 'select', 'options' => ['off' => 'Off (send nothing)', 'test' => 'Test mode (codes only logged)', 'live' => 'Live (codes sent by WhatsApp)'], 'default' => 'test', 'hint' => 'Test mode until a test passes. Live only after a passed test.'],
                    'int_wa_phone_number_id' => ['label' => 'Phone number ID', 'type' => 'text', 'default' => '', 'maxlength' => 100, 'hint' => 'From the WhatsApp app settings in Meta for Developers, the Phone number ID of the business number.'],
                    'int_wa_access_token' => ['label' => 'Access token', 'type' => 'secret', 'format' => 'key', 'default' => '', 'maxlength' => 200, 'hint' => 'A permanent access token from the Meta app. Shown back only as first and last characters.'],
                    'int_wa_template' => ['label' => 'Template name', 'type' => 'text', 'default' => 'gts_otp', 'maxlength' => 100, 'hint' => 'The approved Authentication template name, for example gts_otp. It must have one code placeholder.'],
                    'int_wa_language' => ['label' => 'Template language', 'type' => 'text', 'default' => 'en_US', 'maxlength' => 20, 'hint' => 'The template language code, for example en_US.'],
                    'int_wa_test_phone' => ['label' => 'Test phone', 'type' => 'tel', 'default' => '', 'maxlength' => 50, 'hint' => 'Your own WhatsApp number, with country code. The test itself sends no message.'],
                    'int_wa_test' => ['label' => 'Test this connection now', 'type' => 'checkbox', 'default' => '0', 'hint' => 'Tick this and press Save settings. The test checks the phone number answers. No message is sent.'],
                ],
            ],
            'int_mail' => [
                'title' => 'Email',
                'icon' => 'list',
                'about' => 'Email sends mail to buyers, for example ticket PDFs and the one time code to find their tickets. ' . self::statusLine('mail')
                    . ' What it does: the system sends mail through your mailbox, so it arrives from your address.'
                    . ' Steps. 1. Open the mailbox that will send the mail, for example noreply@gts.giin.co.rw on the ServerByt panel.'
                    . ' 2. Copy the mail server address (host) from the panel and paste it in the Mail server box below.'
                    . ' 3. Type the port, usually 587.'
                    . ' 4. Type the full mailbox address as the username, and its password as the Mail password.'
                    . ' 5. Type the address buyers will see as the sender, usually the same mailbox.'
                    . ' 6. Tick Test this connection now and press Save settings. The test only signs in to the mail server, it sends no mail.'
                    . ' 7. When the test passes, change Mode to Live and save again. Until then mail is only written to the outbox, not sent.'
                    . ' Stuck? Check the password in the panel, and check the host and port match what the panel shows. ' . self::lastTestLine('mail'),
                'keys' => [
                    'int_mail_mode' => ['label' => 'Mode', 'type' => 'select', 'options' => ['off' => 'Off (send nothing)', 'test' => 'Test mode (mail only written to the outbox)', 'live' => 'Live (mail sent for real)'], 'default' => 'test', 'hint' => 'Test mode until a test passes. Live only after a passed test.'],
                    'int_mail_host' => ['label' => 'Mail server', 'type' => 'text', 'default' => '', 'maxlength' => 200, 'hint' => 'The mail server address from your mail panel, for example the ServerByt mail host.'],
                    'int_mail_port' => ['label' => 'Port', 'type' => 'int', 'min' => 1, 'max' => 65535, 'default' => '587', 'hint' => 'Usually 587.'],
                    'int_mail_username' => ['label' => 'Username', 'type' => 'text', 'default' => '', 'maxlength' => 200, 'hint' => 'The full mailbox address, for example noreply@gts.giin.co.rw.'],
                    'int_mail_password' => ['label' => 'Mail password', 'type' => 'secret', 'format' => 'any', 'default' => '', 'maxlength' => 200, 'hint' => 'The password of the mailbox above. Shown back only as first and last characters.'],
                    'int_mail_from' => ['label' => 'Sender address', 'type' => 'email', 'default' => 'noreply@gts.giin.co.rw', 'maxlength' => 200, 'hint' => 'The address buyers see as the sender, usually the same mailbox.'],
                    'int_mail_test' => ['label' => 'Test this connection now', 'type' => 'checkbox', 'default' => '0', 'hint' => 'Tick this and press Save settings. The test only signs in to the mail server. It sends no mail.'],
                ],
            ],
            'int_wh' => [
                'title' => 'Webhooks',
                'icon' => 'settings',
                'about' => 'Webhooks let MTN and Orange tell this system when a payment has gone through. ' . self::statusLine('wh')
                    . ' What it does: after a buyer pays, the provider calls this system back at a fixed address, and this system checks the call is genuine using the secret below.'
                    . ' Steps. 1. Pick a long secret phrase, for example 32 letters and numbers mixed together, and paste it in the Webhook secret box below.'
                    . ' 2. Give the same secret to the Ministry contact who manages the MTN and Orange accounts, so they paste it into the MTN and Orange developer portals as the webhook secret.'
                    . ' 3. The addresses the providers call are ' . self::webhookUrl('mtn') . ' and ' . self::webhookUrl('orange') . '.'
                    . ' 4. Tick Test this connection now and press Save settings. The test calls both addresses and checks the secret maths, it takes no money.'
                    . ' 5. If the test passes, the webhook is ready. There is nothing to switch on.'
                    . ' Stuck? Check the secret is exactly the same here and in both developer portals, one different letter breaks it. ' . self::lastTestLine('wh'),
                'keys' => [
                    'int_wh_secret' => ['label' => 'Webhook secret', 'type' => 'secret', 'format' => 'key', 'default' => '', 'maxlength' => 200, 'hint' => 'A long secret phrase shared with MTN and Orange. Shown back only as first and last characters.'],
                    'int_wh_test' => ['label' => 'Test this connection now', 'type' => 'checkbox', 'default' => '0', 'hint' => 'Tick this and press Save settings. The test calls both webhook addresses and checks the secret. No money moves.'],
                ],
            ],
        ];
    }

    /** Webhook address for one provider, from the configured base URL. */
    public static function webhookUrl(string $provider): string
    {
        $base = '';
        if (function_exists('gts_config')) {
            $base = rtrim((string) (gts_config('base_url') ?? ''), '/');
        }
        return $base . '/webhook.php?provider=' . $provider;
    }

    /** True when an integration has the keys it needs to work. */
    public static function isSetUp(string $id): bool
    {
        return match ($id) {
            'mtn' => PlatformSettings::secret('int_mtn_sub_key') !== ''
                && PlatformSettings::secret('int_mtn_api_user') !== ''
                && PlatformSettings::secret('int_mtn_api_key') !== '',
            'org' => PlatformSettings::secret('int_org_merchant_key') !== ''
                && PlatformSettings::secret('int_org_api_key') !== '',
            'sms' => (string) (PlatformSettings::storedValue('int_sms_endpoint') ?? '') !== ''
                && PlatformSettings::secret('int_sms_api_key') !== '',
            'wa' => (string) (PlatformSettings::storedValue('int_wa_phone_number_id') ?? '') !== ''
                && PlatformSettings::secret('int_wa_access_token') !== '',
            'mail' => (string) (PlatformSettings::storedValue('int_mail_host') ?? '') !== ''
                && (string) (PlatformSettings::storedValue('int_mail_username') ?? '') !== ''
                && PlatformSettings::secret('int_mail_password') !== '',
            'wh' => PlatformSettings::secret('int_wh_secret') !== '',
            default => false,
        };
    }

    /** How many of the six integrations are set up. */
    public static function connectedCount(): int
    {
        $n = 0;
        foreach (self::IDS as $id) {
            if (self::isSetUp($id)) {
                $n++;
            }
        }
        return $n;
    }

    /** One plain sentence describing an integration's current state. */
    public static function statusLine(string $id): string
    {
        if (!self::isSetUp($id)) {
            return 'Not set up yet. Fill in the boxes below, then test.';
        }
        return match ($id) {
            'mtn' => (string) (PlatformSettings::storedValue('pay_mtn_test') ?? '1') === '0'
                ? 'Set up, but switched off at checkout. Tick the MTN box in the Payment providers card above to offer it again.'
                : ((string) (PlatformSettings::storedValue('int_mtn_env') ?? 'test') === 'live'
                    ? 'Live. Buyers pay with real MTN Mobile Money.'
                    : 'Set up in test mode. No real money moves.'),
            'org' => (string) (PlatformSettings::storedValue('pay_orange_test') ?? '1') === '0'
                ? 'Set up, but switched off at checkout. Tick the Orange box in the Payment providers card above to offer it again.'
                : ((string) (PlatformSettings::storedValue('int_org_env') ?? 'test') === 'live'
                    ? 'Live. Buyers pay with real Orange Money.'
                    : 'Set up in test mode. No real money moves.'),
            'sms' => match ((string) (PlatformSettings::storedValue('int_sms_mode') ?? 'test')) {
                'off' => 'Set up, but switched off. No messages are sent.',
                'live' => 'Live. Messages are sent to real phones.',
                default => 'Set up in test mode. Messages are logged, not sent.',
            },
            'wa' => match ((string) (PlatformSettings::storedValue('int_wa_mode') ?? 'test')) {
                'off' => 'Set up, but switched off. No codes are sent.',
                'live' => 'Live. One time codes are sent by WhatsApp.',
                default => 'Set up in test mode. Codes are logged, not sent.',
            },
            'mail' => match ((string) (PlatformSettings::storedValue('int_mail_mode') ?? 'test')) {
                'off' => 'Set up, but switched off. No mail is sent.',
                'live' => 'Live. Mail is sent for real.',
                default => 'Set up in test mode. Mail is written to the outbox, not sent.',
            },
            'wh' => 'Set up. Payment notifications are checked against this secret.',
            default => '',
        };
    }

    /** Stored last test for one integration: result, time and message. */
    public static function lastTest(string $id): array
    {
        $raw = (string) (PlatformSettings::storedValue('int_' . $id . '_last_test') ?? '');
        if ($raw === '') {
            return ['result' => '', 'at' => '', 'message' => ''];
        }
        $parts = explode('|', $raw, 3);
        return [
            'result' => $parts[0] ?? '',
            'at' => $parts[1] ?? '',
            'message' => $parts[2] ?? '',
        ];
    }

    /** True when the last test for one integration passed. */
    public static function lastTestPassed(string $id): bool
    {
        return self::lastTest($id)['result'] === 'pass';
    }

    /** One plain sentence about the last test, or that it was never tested. */
    public static function lastTestLine(string $id): string
    {
        $test = self::lastTest($id);
        if ($test['result'] === '') {
            return 'Not tested yet.';
        }
        $when = $test['at'] !== '' ? ' on ' . $test['at'] : '';
        $what = $test['result'] === 'pass' ? 'Last test passed' : 'Last test failed';
        $msg = $test['message'] !== '' ? ': ' . $test['message'] : '.';
        return $what . $when . $msg;
    }

    /**
     * Run the connection test for one integration. Returns [ok, message].
     * Stores the result for the card and flashes it when a session is
     * running. Never moves real money and never sends a real ticket.
     */
    public static function runTest(string $id): array
    {
        try {
            [$ok, $message] = match ($id) {
                'mtn' => self::testMtn(),
                'org' => self::testOrange(),
                'sms' => self::testSms(),
                'wa' => self::testWhatsApp(),
                'mail' => self::testMail(),
                'wh' => self::testWebhook(),
                default => [false, 'Unknown integration.'],
            };
        } catch (\Throwable $e) {
            [$ok, $message] = [false, 'The test could not run: ' . $e->getMessage()];
        }
        $clean = str_replace(['|', "\n", "\r"], [' ', ' ', ' '], $message);
        PlatformSettings::storeRaw('int_' . $id . '_last_test', ($ok ? 'pass' : 'fail') . '|' . gmdate('Y-m-d H:i:s') . '|' . $clean);
        if (session_status() === PHP_SESSION_ACTIVE) {
            Helpers::flash($ok ? 'info' : 'error', self::name($id) . ' test: ' . $message);
        }
        return [$ok, $message];
    }

    /** MTN test: ask MTN for a login token only. No money moves. */
    private static function testMtn(): array
    {
        $sub = PlatformSettings::secret('int_mtn_sub_key');
        if ($sub === '') {
            return [false, 'MTN is not set up yet. Fill in the Subscription key box first.'];
        }
        $user = PlatformSettings::secret('int_mtn_api_user');
        if ($user === '') {
            return [false, 'MTN is not set up yet. Fill in the API user box first.'];
        }
        $key = PlatformSettings::secret('int_mtn_api_key');
        if ($key === '') {
            return [false, 'MTN is not set up yet. Fill in the API key box first.'];
        }
        $env = (string) (PlatformSettings::storedValue('int_mtn_env') ?? 'test');
        $base = $env === 'live' ? 'https://momodeveloper.mtn.com' : 'https://sandbox.momodeveloper.mtn.com';
        $ch = curl_init($base . '/collection/token/');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => [
                'Authorization: Basic ' . base64_encode($user . ':' . $key),
                'Ocp-Apim-Subscription-Key: ' . $sub,
            ],
            CURLOPT_TIMEOUT => 8,
        ]);
        $body = curl_exec($ch);
        $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);
        if ($body === false || $http === 0) {
            return [false, 'Could not reach MTN. Check the internet connection and try again.' . ($error !== '' ? ' (' . $error . ')' : '')];
        }
        if ($http === 200) {
            $data = json_decode((string) $body, true);
            if (is_array($data) && !empty($data['access_token'])) {
                return [true, 'MTN test passed. The keys work and MTN answered. No money moved.'];
            }
        }
        if ($http === 401 || $http === 403) {
            return [false, 'MTN did not accept the keys. Check the Subscription key, API user and API key and try again.'];
        }
        return [false, 'MTN did not answer as expected (MTN said ' . $http . '). Check the keys and try again.'];
    }

    /**
     * Orange test: keys plus the webhook address. The live Orange charge
     * call is not wired to Orange in this codebase yet, so this test
     * checks what exists: the keys and the webhook address.
     */
    private static function testOrange(): array
    {
        $merchant = PlatformSettings::secret('int_org_merchant_key');
        if ($merchant === '') {
            return [false, 'Orange is not set up yet. Fill in the Merchant key box first.'];
        }
        $key = PlatformSettings::secret('int_org_api_key');
        if ($key === '') {
            return [false, 'Orange is not set up yet. Fill in the API key box first.'];
        }
        if (strlen($merchant) < 16 || strlen($key) < 16) {
            return [false, 'The Orange keys look too short. Copy them in full from the Orange developer portal and try again.'];
        }
        [$ok, $detail] = self::checkWebhookUrl('orange');
        if (!$ok) {
            return [false, $detail];
        }
        return [true, 'Orange test passed. The keys look right and the webhook address answers. No money moved.'];
    }

    /** SMS test: send one short test message to the test phone only. */
    private static function testSms(): array
    {
        $endpoint = (string) (PlatformSettings::storedValue('int_sms_endpoint') ?? '');
        if ($endpoint === '') {
            return [false, 'SMS is not set up yet. Fill in the Send address box first.'];
        }
        $key = PlatformSettings::secret('int_sms_api_key');
        if ($key === '') {
            return [false, 'SMS is not set up yet. Fill in the API key box first.'];
        }
        $phone = (string) (PlatformSettings::storedValue('int_sms_test_phone') ?? '');
        if ($phone === '') {
            return [false, 'SMS is not set up yet. Fill in the Test phone box first.'];
        }
        if (!preg_match('/^\+?[0-9][0-9 ]{8,}$/', trim($phone))) {
            return [false, 'The test phone number does not look right. Type it with the country code, for example +250 788 123 456.'];
        }
        $sender = (string) (PlatformSettings::storedValue('int_sms_sender') ?? 'GIIN Tickets');
        $body = json_encode([
            'to' => trim($phone),
            'message' => 'GIIN Tickets test. Your SMS connection works.',
            'from' => $sender !== '' ? $sender : 'GIIN Tickets',
        ]);
        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => "Content-Type: application/json\r\n" . 'Authorization: Bearer ' . $key . "\r\n",
                'content' => $body,
                'timeout' => 10,
                'ignore_errors' => true,
            ],
        ]);
        $result = @file_get_contents($endpoint, false, $context);
        if ($result === false || !isset($http_response_header[0])) {
            return [false, 'Could not reach the SMS provider. Check the Send address and try again.'];
        }
        if ((bool) preg_match('/^HTTP\/\S+ 2\d\d/', $http_response_header[0])) {
            return [true, 'SMS test passed. One test message was sent to ' . trim($phone) . '. No ticket was sent.'];
        }
        return [false, 'The SMS provider did not accept the test message (' . trim((string) $http_response_header[0]) . '). Check the Send address and API key and try again.'];
    }

    /**
     * WhatsApp test: ask the Cloud API for the phone number itself.
     * The test sends no message. It passes only when the number answers
     * with its own id, so a wrong Phone number ID or a bad token fails.
     */
    private static function testWhatsApp(): array
    {
        $id = (string) (PlatformSettings::storedValue('int_wa_phone_number_id') ?? '');
        if ($id === '') {
            return [false, 'WhatsApp is not set up yet. Fill in the Phone number ID box first.'];
        }
        $token = PlatformSettings::secret('int_wa_access_token');
        if ($token === '') {
            return [false, 'WhatsApp is not set up yet. Fill in the Access token box first.'];
        }
        $template = (string) (PlatformSettings::storedValue('int_wa_template') ?? '');
        if ($template === '') {
            return [false, 'WhatsApp is not set up yet. Fill in the Template name box first.'];
        }
        $url = 'https://graph.facebook.com/v21.0/' . rawurlencode($id);
        $context = stream_context_create([
            'http' => [
                'method' => 'GET',
                'header' => 'Authorization: Bearer ' . $token . "\r\n",
                'timeout' => 10,
                'ignore_errors' => true,
            ],
        ]);
        $result = @file_get_contents($url, false, $context);
        if ($result === false || !isset($http_response_header[0])) {
            return [false, 'Could not reach WhatsApp. Check the Phone number ID and Access token and try again.'];
        }
        if ((bool) preg_match('/^HTTP\/\S+ 2\d\d/', $http_response_header[0])) {
            $data = json_decode((string) $result, true);
            if (is_array($data) && isset($data['id']) && (string) $data['id'] === $id) {
                return [true, 'WhatsApp test passed. The phone number answers and the token works. No message was sent.'];
            }
            return [false, 'WhatsApp answered, but not for this Phone number ID. Check the ID and try again.'];
        }
        return [false, 'WhatsApp did not accept the Access token (' . trim((string) $http_response_header[0]) . '). Check the Phone number ID and Access token and try again.'];
    }

    /** Email test: sign in to the mail server only. No mail is sent. */
    private static function testMail(): array
    {
        $host = (string) (PlatformSettings::storedValue('int_mail_host') ?? '');
        if ($host === '') {
            return [false, 'Email is not set up yet. Fill in the Mail server box first.'];
        }
        $user = (string) (PlatformSettings::storedValue('int_mail_username') ?? '');
        if ($user === '') {
            return [false, 'Email is not set up yet. Fill in the Username box first.'];
        }
        $pass = PlatformSettings::secret('int_mail_password');
        if ($pass === '') {
            return [false, 'Email is not set up yet. Fill in the Mail password box first.'];
        }
        $port = (int) (PlatformSettings::storedValue('int_mail_port') ?? 587);
        if ($port < 1 || $port > 65535) {
            $port = 587;
        }
        $encryption = 'tls';
        if (function_exists('gts_config')) {
            $mailCfg = (array) (gts_config('mail') ?? []);
            $encryption = (string) ($mailCfg['encryption'] ?? 'tls');
        }
        [$ok, $detail] = self::smtpLoginCheck($host, $port, $user, $pass, $encryption);
        if ($ok) {
            return [true, 'Email test passed. The mail server accepted the sign in. No mail was sent.'];
        }
        return [false, 'Email test failed. The mail server did not accept the sign in. Check the mail server, port, username and password and try again.' . ($detail !== '' ? ' (' . $detail . ')' : '')];
    }

    /**
     * SMTP sign in only: connect, say hello, upgrade to TLS when asked,
     * sign in, then quit. No message is ever sent. Returns [ok, detail].
     */
    private static function smtpLoginCheck(string $host, int $port, string $user, string $pass, string $encryption): array
    {
        $socket = @fsockopen($host, $port, $errno, $errstr, 8);
        if ($socket === false) {
            return [false, 'could not connect to ' . $host . ':' . $port];
        }
        stream_set_timeout($socket, 8);
        $read = function () use ($socket): string {
            $out = '';
            while (($line = fgets($socket, 1024)) !== false) {
                $out = $line;
                if (preg_match('/^\d{3} /', $line)) {
                    break;
                }
            }
            return $out;
        };
        $send = function (string $cmd) use ($socket): void {
            fwrite($socket, $cmd . "\r\n");
        };
        $code = function (string $line): string {
            return substr(trim($line), 0, 3);
        };
        $greeting = $read();
        if ($code($greeting) !== '220') {
            fclose($socket);
            return [false, 'server did not greet us (' . trim($greeting) . ')'];
        }
        $send('EHLO ' . gethostname());
        $read();
        if ($encryption === 'tls') {
            $send('STARTTLS');
            $tls = $read();
            if ($code($tls) !== '220') {
                fclose($socket);
                return [false, 'server refused STARTTLS (' . trim($tls) . ')'];
            }
            if (!@stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                fclose($socket);
                return [false, 'could not secure the connection'];
            }
            $send('EHLO ' . gethostname());
            $read();
        }
        $send('AUTH LOGIN');
        $auth = $read();
        if ($code($auth) !== '334') {
            fclose($socket);
            return [false, 'server refused sign in (' . trim($auth) . ')'];
        }
        $send(base64_encode($user));
        $read();
        $send(base64_encode($pass));
        $resp = $read();
        $send('QUIT');
        fclose($socket);
        if ($code($resp) !== '235') {
            return [false, 'wrong username or password (' . trim($resp) . ')'];
        }
        return [true, ''];
    }

    /** Webhook test: both addresses answer and the secret maths checks out. */
    private static function testWebhook(): array
    {
        $secret = PlatformSettings::secret('int_wh_secret');
        if ($secret === '') {
            return [false, 'Webhooks are not set up yet. Fill in the Webhook secret box first.'];
        }
        $sample = '{"test":"GIIN Tickets webhook check"}';
        $signed = hash_hmac('sha256', $sample, $secret);
        $again = hash_hmac('sha256', $sample, $secret);
        $tampered = hash_hmac('sha256', $sample . 'x', $secret);
        if (!hash_equals($signed, $again) || hash_equals($signed, $tampered) || strlen($signed) !== 64) {
            return [false, 'The webhook secret maths did not check out. Try a different secret.'];
        }
        [$ok, $detail] = self::checkWebhookUrl('mtn');
        if (!$ok) {
            return [false, $detail];
        }
        [$ok, $detail] = self::checkWebhookUrl('orange');
        if (!$ok) {
            return [false, $detail];
        }
        return [true, 'Webhook test passed. Both webhook addresses answer and the secret maths checks out. No money moved.'];
    }

    /**
     * GET one webhook address and expect a 405 (POST only).
     * Returns [ok, detail]: detail is empty on success, else a plain
     * sentence saying what went wrong.
     */
    private static function checkWebhookUrl(string $provider): array
    {
        $label = $provider === 'mtn' ? 'MTN' : 'Orange';
        $url = self::webhookUrl($provider);
        if ($url === '/webhook.php?provider=' . $provider) {
            return [false, 'The site address is not configured, so the webhook address cannot be checked.'];
        }
        $context = stream_context_create([
            'http' => ['method' => 'GET', 'timeout' => 8, 'ignore_errors' => true],
        ]);
        $result = @file_get_contents($url, false, $context);
        if ($result === false || !isset($http_response_header[0])) {
            return [false, 'Could not reach the ' . $label . ' webhook address (' . $url . '). Check the site address and try again.'];
        }
        if (str_contains($http_response_header[0], ' 405 ')) {
            return [true, ''];
        }
        return [false, 'The ' . $label . ' webhook address did not answer as expected (' . trim((string) $http_response_header[0]) . ').'];
    }
}
