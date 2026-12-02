<?php
// GIIN Ticketing System - mail.
// Test mode writes every message to the outbox table and to storage/outbox/
// so nothing is ever claimed sent when it was not. SMTP mode uses a small
// built in client (EHLO, STARTTLS, AUTH LOGIN). No em dashes or en dashes.

namespace GTS\Lib;

class Mailer
{
    /**
     * Queue or send one message. Returns true when accepted. $attachments
     * is a list of ['filename' => ..., 'content' => ..., 'type' => ...]
     * (content is raw bytes). In test mode each attachment is saved to
     * storage/outbox/ and noted in the .eml file; in SMTP mode the mail
     * is sent as multipart/mixed with base64 parts.
     */
    public static function send(string $to, string $subject, string $htmlBody, string $textBody = '', array $attachments = []): bool
    {
        // Portal values saved in the Email integration card override
        // config.php; until the owner saves anything, config rules.
        $cfg = PlatformSettings::effectiveConfig('mail');
        $mode = $cfg['mode'] ?? 'test';
        if ($textBody === '') {
            $textBody = strip_tags($htmlBody);
        }
        Database::run(
            "INSERT INTO outbox (channel, recipient, subject, body, status, created_at) VALUES ('email', ?, ?, ?, 'queued', ?)",
            [$to, $subject, $htmlBody, Database::now()]
        );
        $id = (int) Database::lastInsertId();
        if ($mode === 'smtp') {
            $ok = self::sendSmtp($cfg, $to, $subject, $htmlBody, $textBody, $attachments);
            Database::run("UPDATE outbox SET status = ? WHERE id = ?", [$ok ? 'sent' : 'failed', $id]);
            return $ok;
        }
        // Test mode: keep a readable copy on disk as well.
        $dir = GTS_ROOT . '/storage/outbox';
        if (!is_dir($dir)) {
            mkdir($dir, 0770, true);
        }
        $file = $dir . '/email_' . $id . '_' . gmdate('YmdHis') . '.eml';
        $content = "To: {$to}\nSubject: {$subject}\n\n{$textBody}\n";
        foreach ($attachments as $att) {
            $filename = preg_replace('/[^A-Za-z0-9._-]/', '_', (string) ($att['filename'] ?? 'attachment'));
            $attPath = $dir . '/email_' . $id . '_' . $filename;
            file_put_contents($attPath, (string) ($att['content'] ?? ''));
            $content .= "\nAttachment: {$filename} (" . strlen((string) ($att['content'] ?? '')) . " bytes, " . ($att['type'] ?? 'application/octet-stream') . "), saved as " . basename($attPath) . "\n";
        }
        file_put_contents($file, $content);
        Database::run("UPDATE outbox SET status = 'sent-test' WHERE id = ?", [$id]);
        return true;
    }

    /** Wallet one time code email. */
    public static function sendWalletCode(string $email, string $code): bool
    {
        $subject = 'Your GIIN Tickets code';
        $text = 'Your GIIN Tickets code is ' . $code . '. It expires in 60 seconds. Never share it.';
        return self::send($email, $subject, '<p>' . Helpers::esc($text) . '</p>', $text);
    }

    /** Send the ticket email with QR images. Same clean layout as the card. */
    public static function sendTicket(array $order, array $tickets): bool
    {
        $game = Database::fetch(
            "SELECT g.*, l.name AS league_name FROM games g JOIN leagues l ON l.id = g.league_id WHERE g.id = ?",
            [(int) $order['game_id']]
        );
        $venue = Database::fetch("SELECT * FROM venues WHERE id = ?", [(int) $game['venue_id']]);
        $workspace = Database::fetch("SELECT * FROM workspaces WHERE id = ?", [(int) $game['workspace_id']]);
        $subject = 'Your GIIN Tickets: ' . $game['home_team'] . ' vs ' . $game['away_team'];
        $flag = function ($code): string {
            $image = Layout::flagImagePath((string) $code);
            if ($image !== null) {
                $base = rtrim((string) (gts_config('base_url') ?? ''), '/');
                return '<img src="' . Helpers::esc($base . '/' . $image) . '" width="34" height="26" style="border-radius:6px;vertical-align:middle;" alt="' . Helpers::esc(strtoupper((string) $code)) . ' flag">';
            }
            return '<span style="display:inline-block;min-width:34px;padding:3px 6px;border-radius:6px;background:' . Layout::flagColor((string) $code) . ';color:#fff;font-size:12px;font-weight:800;text-align:center;">' . Helpers::esc(strtoupper((string) $code)) . '</span>';
        };
        $rows = '';
        foreach ($tickets as $t) {
            $qr = Qr::dataUri(Tickets::qrPayload($t));
            $rows .= '<tr><td style="padding:6px 8px;color:#5e6066;">Event</td><td style="padding:6px 8px;"><strong>' . Helpers::esc($game['league_name'] . ' - ' . $game['stage']) . '</strong></td></tr>'
                . '<tr><td style="padding:6px 8px;color:#5e6066;">Date</td><td style="padding:6px 8px;"><strong>' . Helpers::esc(date('l, j F Y', strtotime($game['starts_at']))) . '</strong></td></tr>'
                . '<tr><td style="padding:6px 8px;color:#5e6066;">Time</td><td style="padding:6px 8px;"><strong>' . Helpers::esc(date('g:i A', strtotime($game['starts_at']))) . '</strong></td></tr>'
                . '<tr><td style="padding:6px 8px;color:#5e6066;">Venue</td><td style="padding:6px 8px;"><strong>' . Helpers::esc($venue['name']) . '</strong></td></tr>'
                . '<tr><td style="padding:6px 8px;color:#5e6066;">Gate</td><td style="padding:6px 8px;"><strong>Gate ' . (int) $t['gate_number'] . '</strong></td></tr>'
                . '<tr><td style="padding:6px 8px;color:#5e6066;">Section</td><td style="padding:6px 8px;"><strong>' . Helpers::esc($t['section_name']) . '</strong></td></tr>'
                . '<tr><td style="padding:6px 8px;color:#5e6066;">Row</td><td style="padding:6px 8px;"><strong>' . Helpers::esc($t['row_label']) . '</strong></td></tr>'
                . '<tr><td style="padding:6px 8px;color:#5e6066;">Seat</td><td style="padding:6px 8px;"><strong>' . (int) $t['seat_number'] . '</strong></td></tr>'
                . '<tr><td style="padding:6px 8px;color:#5e6066;">Price</td><td style="padding:6px 8px;"><strong>' . Helpers::money((float) $t['price']) . '</strong></td></tr>'
                . '<tr><td style="padding:6px 8px;color:#5e6066;">Ticket ID</td><td style="padding:6px 8px;"><strong>' . Helpers::esc($t['ticket_code']) . '</strong></td></tr>'
                . '<tr><td style="padding:6px 8px;color:#5e6066;">Seal code</td><td style="padding:6px 8px;"><strong>' . Helpers::esc(Tickets::sealCode($t)) . '</strong></td></tr>'
                . '<tr><td style="padding:6px 8px;color:#5e6066;">Buyer</td><td style="padding:6px 8px;"><strong>' . Helpers::esc($t['holder_name']) . '</strong></td></tr>'
                . '<tr><td colspan="2" style="padding:8px;text-align:center;"><img src="' . $qr . '" width="180" height="180" alt="Ticket QR code"></td></tr>';
        }
        $html = '<div style="font-family:Arial,sans-serif;max-width:560px;margin:0 auto;">'
            . '<h2 style="color:#0b2a6b;margin-bottom:4px;">' . Helpers::esc($workspace['name'] ?? 'GIIN Tickets') . '</h2>'
            . '<p style="font-size:18px;font-weight:800;margin:6px 0;">' . $flag($game['home_flag'] ?? '') . ' ' . Helpers::esc($game['home_team']) . ' VS ' . Helpers::esc($game['away_team']) . ' ' . $flag($game['away_flag'] ?? '') . '</p>'
            . '<table style="border-collapse:collapse;width:100%;">' . $rows . '</table>'
            . '<p>Order: <strong>' . Helpers::esc($order['order_code']) . '</strong>. Amount paid: <strong>' . Helpers::money((float) $order['total_amount']) . '</strong>.</p>'
            . '<p>Show the QR code at your gate. One scan only.</p>'
            . '<p>Your ticket PDF is attached to this email, so you can show it at the gate with no data.</p>'
            . '</div>';
        $attachments = [];
        foreach ($tickets as $t) {
            $attachments[] = [
                'filename' => 'GIIN-Ticket-' . $t['ticket_code'] . '.pdf',
                'content' => TicketPdf::render($t, $game, $venue, $workspace),
                'type' => 'application/pdf',
            ];
        }
        return self::send($order['buyer_email'], $subject, $html, '', $attachments);
    }

    /** Minimal SMTP send. Returns true only when the server accepts the mail. */
    private static function sendSmtp(array $cfg, string $to, string $subject, string $html, string $text, array $attachments = []): bool
    {
        $host = $cfg['host'] ?? '';
        $port = (int) ($cfg['port'] ?? 587);
        if ($host === '') {
            return false;
        }
        $from = $cfg['from'] ?? 'tickets@giin.co.rw';
        $fromName = $cfg['from_name'] ?? 'GIIN Tickets';
        $socket = @fsockopen($host, $port, $errno, $errstr, 15);
        if ($socket === false) {
            return false;
        }
        $read = function () use ($socket): string {
            $out = '';
            while (($line = fgets($socket, 1024)) !== false) {
                $out .= $line;
                if (preg_match('/^\d{3} /', $line)) {
                    break;
                }
            }
            return $out;
        };
        $send = function (string $cmd) use ($socket): void {
            fwrite($socket, $cmd . "\r\n");
        };
        $read();
        $send('EHLO ' . gethostname());
        $read();
        if (($cfg['encryption'] ?? 'tls') === 'tls') {
            $send('STARTTLS');
            $read();
            if (!stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                fclose($socket);
                return false;
            }
            $send('EHLO ' . gethostname());
            $read();
        }
        if (!empty($cfg['username'])) {
            $send('AUTH LOGIN');
            $read();
            $send(base64_encode($cfg['username']));
            $read();
            $send(base64_encode($cfg['password'] ?? ''));
            $resp = $read();
            if (strpos($resp, '235') !== 0) {
                fclose($socket);
                return false;
            }
        }
        $boundary = 'gts' . bin2hex(random_bytes(8));
        $headers = "From: {$fromName} <{$from}>\r\n"
            . "To: {$to}\r\n"
            . "Subject: {$subject}\r\n"
            . "MIME-Version: 1.0\r\n";
        if ($attachments === []) {
            $headers .= "Content-Type: multipart/alternative; boundary=\"{$boundary}\"\r\n";
            $body = "--{$boundary}\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\n{$text}\r\n"
                . "--{$boundary}\r\nContent-Type: text/html; charset=UTF-8\r\n\r\n{$html}\r\n"
                . "--{$boundary}--\r\n";
        } else {
            $altBoundary = 'gtsa' . bin2hex(random_bytes(8));
            $headers .= "Content-Type: multipart/mixed; boundary=\"{$boundary}\"\r\n";
            $body = "--{$boundary}\r\nContent-Type: multipart/alternative; boundary=\"{$altBoundary}\"\r\n\r\n"
                . "--{$altBoundary}\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\n{$text}\r\n"
                . "--{$altBoundary}\r\nContent-Type: text/html; charset=UTF-8\r\n\r\n{$html}\r\n"
                . "--{$altBoundary}--\r\n";
            foreach ($attachments as $att) {
                $filename = preg_replace('/[^A-Za-z0-9._-]/', '_', (string) ($att['filename'] ?? 'attachment'));
                $type = (string) ($att['type'] ?? 'application/octet-stream');
                $body .= "--{$boundary}\r\nContent-Type: {$type}; name=\"{$filename}\"\r\n"
                    . "Content-Transfer-Encoding: base64\r\n"
                    . "Content-Disposition: attachment; filename=\"{$filename}\"\r\n\r\n"
                    . chunk_split(base64_encode((string) ($att['content'] ?? '')), 76, "\r\n");
            }
            $body .= "--{$boundary}--\r\n";
        }
        $send('MAIL FROM: <' . $from . '>');
        $read();
        $send('RCPT TO: <' . $to . '>');
        $read();
        $send('DATA');
        $read();
        fwrite($socket, $headers . "\r\n" . $body . "\r\n.\r\n");
        $resp = $read();
        $send('QUIT');
        fclose($socket);
        return strpos($resp, '250') === 0;
    }
}
