<?php
// GIIN Ticketing System - WhatsApp one time codes through the Meta
// WhatsApp Cloud API. Test mode writes every message to the outbox table
// and to storage/outbox/ so nothing is ever claimed sent when it was
// not. Live mode posts an approved Authentication template to the
// WhatsApp Cloud API; with no phone number id or access token configured
// it records the message as failed and returns false, never pretending it
// went out. Authentication template messages are charged per delivered
// message on Meta's rate card, they are not free. The Cloud API itself
// has no monthly fee. No em dashes or en dashes in this file.

namespace GTS\Lib;

class WhatsApp
{
    /** Graph API version used for every WhatsApp call. */
    public const API_VERSION = 'v21.0';

    /** Send one WhatsApp text message. Returns true only when accepted. */
    public static function send(string $phone, string $message): bool
    {
        // Portal values saved in the WhatsApp integration card override
        // config.php; until the owner saves anything, config rules.
        $cfg = PlatformSettings::effectiveConfig('whatsapp');
        $mode = $cfg['mode'] ?? 'test';
        $phone = PhoneCodes::normalize($phone);
        Database::run(
            "INSERT INTO outbox (channel, recipient, subject, body, status, created_at) VALUES ('whatsapp', ?, 'WhatsApp', ?, 'queued', ?)",
            [$phone, $message, Database::now()]
        );
        $id = (int) Database::lastInsertId();
        if ($mode !== 'live') {
            $dir = GTS_ROOT . '/storage/outbox';
            if (!is_dir($dir)) {
                mkdir($dir, 0770, true);
            }
            $file = $dir . '/whatsapp_' . $id . '_' . gmdate('YmdHis') . '.txt';
            file_put_contents($file, "To: {$phone}\n\n{$message}\n");
            Database::run("UPDATE outbox SET status = 'sent-test' WHERE id = ?", [$id]);
            return true;
        }
        $ok = self::sendLiveText($cfg, $phone, $message);
        Database::run("UPDATE outbox SET status = ? WHERE id = ?", [$ok ? 'sent' : 'failed', $id]);
        return $ok;
    }

    /** Wallet one time code message, sent as an Authentication template. */
    public static function sendAuthCode(string $phone, string $code): bool
    {
        $cfg = PlatformSettings::effectiveConfig('whatsapp');
        $mode = $cfg['mode'] ?? 'test';
        $phone = PhoneCodes::normalize($phone);
        $message = 'Your GIIN Tickets code is ' . $code . '. It expires in 60 seconds. Never share it.';
        Database::run(
            "INSERT INTO outbox (channel, recipient, subject, body, status, created_at) VALUES ('whatsapp', ?, 'WhatsApp code', ?, 'queued', ?)",
            [$phone, $message, Database::now()]
        );
        $id = (int) Database::lastInsertId();
        if ($mode !== 'live') {
            $dir = GTS_ROOT . '/storage/outbox';
            if (!is_dir($dir)) {
                mkdir($dir, 0770, true);
            }
            $file = $dir . '/whatsapp_' . $id . '_' . gmdate('YmdHis') . '.txt';
            file_put_contents($file, "To: {$phone}\n\n{$message}\n");
            Database::run("UPDATE outbox SET status = 'sent-test' WHERE id = ?", [$id]);
            return true;
        }
        $ok = self::sendLiveTemplate($cfg, $phone, $code);
        Database::run("UPDATE outbox SET status = ? WHERE id = ?", [$ok ? 'sent' : 'failed', $id]);
        return $ok;
    }

    /** Phone number as the Cloud API wants it: digits only, no plus. */
    private static function apiPhone(string $phone): string
    {
        return ltrim(PhoneCodes::normalize($phone), '+');
    }

    /**
     * Live send of an Authentication template. The template name and
     * language come from the WhatsApp card, the code is the single body
     * text parameter. Accepts only a 2xx reply carrying a message id.
     */
    private static function sendLiveTemplate(array $cfg, string $phone, string $code): bool
    {
        $numberId = (string) ($cfg['phone_number_id'] ?? '');
        $token = (string) ($cfg['access_token'] ?? '');
        $template = (string) ($cfg['template'] ?? '');
        $language = (string) ($cfg['language'] ?? 'en_US');
        if ($numberId === '' || $token === '' || $template === '') {
            return false;
        }
        $body = json_encode([
            'messaging_product' => 'whatsapp',
            'to' => self::apiPhone($phone),
            'type' => 'template',
            'template' => [
                'name' => $template,
                'language' => ['code' => $language],
                'components' => [
                    ['type' => 'body', 'parameters' => [['type' => 'text', 'text' => $code]]],
                ],
            ],
        ]);
        return self::postGraph($numberId, $token, $body);
    }

    /**
     * Live send of a plain text message. Only used inside the 24 hour
     * customer service window. Accepts only a 2xx reply with a message id.
     */
    private static function sendLiveText(array $cfg, string $phone, string $message): bool
    {
        $numberId = (string) ($cfg['phone_number_id'] ?? '');
        $token = (string) ($cfg['access_token'] ?? '');
        if ($numberId === '' || $token === '') {
            return false;
        }
        $body = json_encode([
            'messaging_product' => 'whatsapp',
            'to' => self::apiPhone($phone),
            'type' => 'text',
            'text' => ['body' => $message],
        ]);
        return self::postGraph($numberId, $token, $body);
    }

    /**
     * POST one JSON body to the messages endpoint for a phone number id.
     * Returns true only on a 2xx reply whose body carries a message id.
     */
    private static function postGraph(string $numberId, string $token, string $body): bool
    {
        $url = 'https://graph.facebook.com/' . self::API_VERSION . '/' . rawurlencode($numberId) . '/messages';
        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => "Content-Type: application/json\r\n"
                    . 'Authorization: Bearer ' . $token . "\r\n",
                'content' => $body,
                'timeout' => 15,
                'ignore_errors' => true,
            ],
        ]);
        $result = @file_get_contents($url, false, $context);
        if ($result === false || !isset($http_response_header[0])) {
            return false;
        }
        if (!(bool) preg_match('/^HTTP\/\S+ 2\d\d/', $http_response_header[0])) {
            return false;
        }
        $data = json_decode((string) $result, true);
        return is_array($data) && isset($data['messages'][0]['id']);
    }
}
