<?php
// GIIN Ticketing System - SMS.
// Test mode writes every message to the outbox table and to storage/outbox/
// so nothing is ever claimed sent when it was not. Live mode posts to the
// configured provider endpoint; with no provider or API key configured it
// records the message as failed and returns false, never pretending it
// went out. No em dashes or en dashes in this file.

namespace GTS\Lib;

class Sms
{
    /** Send one text message. Returns true only when accepted. */
    public static function send(string $phone, string $message): bool
    {
        // Portal values saved in the SMS integration card override
        // config.php; until the owner saves anything, config rules.
        $cfg = PlatformSettings::effectiveConfig('sms');
        $mode = $cfg['mode'] ?? 'test';
        $phone = PhoneCodes::normalize($phone);
        Database::run(
            "INSERT INTO outbox (channel, recipient, subject, body, status, created_at) VALUES ('sms', ?, 'SMS', ?, 'queued', ?)",
            [$phone, $message, Database::now()]
        );
        $id = (int) Database::lastInsertId();
        if ($mode !== 'live') {
            $dir = GTS_ROOT . '/storage/outbox';
            if (!is_dir($dir)) {
                mkdir($dir, 0770, true);
            }
            $file = $dir . '/sms_' . $id . '_' . gmdate('YmdHis') . '.txt';
            file_put_contents($file, "To: {$phone}\n\n{$message}\n");
            Database::run("UPDATE outbox SET status = 'sent-test' WHERE id = ?", [$id]);
            return true;
        }
        $ok = self::sendLive($cfg, $phone, $message);
        Database::run("UPDATE outbox SET status = ? WHERE id = ?", [$ok ? 'sent' : 'failed', $id]);
        return $ok;
    }

    /** Short ticket message for one order. One message, all its tickets. */
    public static function sendTicketSms(array $order, array $tickets): bool
    {
        $game = Database::fetch(
            "SELECT g.*, l.name AS league_name FROM games g JOIN leagues l ON l.id = g.league_id WHERE g.id = ?",
            [(int) $order['game_id']]
        );
        if ($game === null || empty($tickets)) {
            return false;
        }
        $base = rtrim((string) (gts_config('base_url') ?? ''), '/');
        $lines = [];
        foreach ($tickets as $t) {
            $lines[] = 'Gate ' . (int) $t['gate_number'] . ' Row ' . $t['row_label'] . ' Seat ' . (int) $t['seat_number'] . ', ticket ' . $t['ticket_code'];
        }
        $message = 'GIIN Tickets: ' . $game['home_team'] . ' vs ' . $game['away_team'] . ', '
            . date('l, j F Y g:i A', strtotime($game['starts_at'])) . '. '
            . implode('; ', $lines) . '. '
            . ($base !== '' ? 'View: ' . $base . '/ticket.php?code=' . $tickets[0]['ticket_code'] . '. ' : '')
            . 'One scan only.';
        return self::send((string) $order['buyer_phone'], $message);
    }

    /** Wallet one time code message. */
    public static function sendWalletCode(string $phone, string $code): bool
    {
        return self::send($phone, 'Your GIIN Tickets code is ' . $code . '. It expires in 60 seconds. Never share it.');
    }

    /**
     * Live send through the configured provider. The provider endpoint and
     * API key come from config sms (see config.example.php). The call posts
     * a small JSON body with the recipient, message and sender name, and
     * accepts any 2xx reply as sent. Until a provider is chosen and its
     * details are filled in, this is never reached.
     */
    private static function sendLive(array $cfg, string $phone, string $message): bool
    {
        $endpoint = (string) ($cfg['endpoint'] ?? '');
        $apiKey = (string) ($cfg['api_key'] ?? '');
        if ($endpoint === '' || $apiKey === '') {
            return false;
        }
        $body = json_encode([
            'to' => $phone,
            'message' => $message,
            'from' => (string) ($cfg['sender'] ?? 'GIIN Tickets'),
        ]);
        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => "Content-Type: application/json\r\n"
                    . 'Authorization: Bearer ' . $apiKey . "\r\n",
                'content' => $body,
                'timeout' => 15,
                'ignore_errors' => true,
            ],
        ]);
        $result = @file_get_contents($endpoint, false, $context);
        if ($result === false || !isset($http_response_header[0])) {
            return false;
        }
        return (bool) preg_match('/^HTTP\/\S+ 2\d\d/', $http_response_header[0]);
    }
}
