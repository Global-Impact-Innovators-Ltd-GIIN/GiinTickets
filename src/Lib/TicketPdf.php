<?php
// GIIN Ticketing System - ticket PDF download.
// Pure PHP, no library: a small PDF writer with core Helvetica fonts.
// The PDF is unique and tailored to the buyer: their name, seat, gate and
// signed single-use QR code, so they can show it at the gate with no data.
// It carries the official layout: the Ministry header with the seal, the
// fixture with the county flags, and the signed QR code. The rotating code
// is not printed here, it changes every minute and lives only in the live
// ticket view. No em dashes or en dashes in this file.

namespace GTS\Lib;

class TicketPdf
{
    private const PAGE_W = 600.0;
    private const PAGE_H = 320.0;

    /** Build the PDF bytes for one ticket. */
    public static function render(array $ticket, array $game, array $venue, ?array $workspace = null): string
    {
        $qrJpeg = self::qrJpeg(Tickets::qrPayload($ticket));
        $seal = null;
        if ($workspace !== null && !empty($workspace['logo_path'])) {
            $sealPath = GTS_ROOT . '/public/' . ltrim($workspace['logo_path'], '/');
            if (is_file($sealPath)) {
                $seal = $sealPath;
            }
        }
        $homeFlagJpeg = self::flagJpeg($game['home_flag'] ?? '');
        $awayFlagJpeg = self::flagJpeg($game['away_flag'] ?? '');
        $content = self::content($ticket, $game, $venue, $workspace, $seal !== null, $homeFlagJpeg !== null, $awayFlagJpeg !== null);
        return self::assemble($content, $qrJpeg, $seal, $homeFlagJpeg, $awayFlagJpeg);
    }

    /** Send the PDF as a download and stop. Filename carries the ticket code. */
    public static function send(array $ticket, array $game, array $venue, ?array $workspace = null): void
    {
        $pdf = self::render($ticket, $game, $venue, $workspace);
        $name = 'GIIN-Ticket-' . preg_replace('/[^A-Za-z0-9-]/', '', $ticket['ticket_code']) . '.pdf';
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="' . $name . '"');
        header('Content-Length: ' . strlen($pdf));
        header('Cache-Control: private, max-age=0, must-revalidate');
        echo $pdf;
        exit;
    }

    /** QR code as JPEG bytes (GD). JPEG embeds directly with DCTDecode. */
    private static function qrJpeg(string $payload): string
    {
        if (!function_exists('imagecreatefrompng')) {
            throw new \RuntimeException('GD is required for the ticket PDF download.');
        }
        $png = tempnam(sys_get_temp_dir(), 'gtsqr') . '.png';
        Qr::toFile($payload, $png, 8, 1);
        $jpg = tempnam(sys_get_temp_dir(), 'gtsqr') . '.jpg';
        try {
            $src = imagecreatefrompng($png);
            if ($src === false) {
                throw new \RuntimeException('Could not read the QR code image.');
            }
            $w = imagesx($src);
            $h = imagesy($src);
            $dst = imagecreatetruecolor($w, $h);
            $white = imagecolorallocate($dst, 255, 255, 255);
            imagefilledrectangle($dst, 0, 0, $w, $h, $white);
            imagecopy($dst, $src, 0, 0, 0, 0, $w, $h);
            imagejpeg($dst, $jpg, 92);
            imagedestroy($src);
            imagedestroy($dst);
            $bytes = file_get_contents($jpg);
            if ($bytes === false) {
                throw new \RuntimeException('Could not write the QR code image.');
            }
            return $bytes;
        } finally {
            @unlink($png);
            @unlink($jpg);
        }
    }

    /** An uploaded county flag as JPEG bytes for the PDF, or null when there is none. */
    private static function flagJpeg(string $code): ?string
    {
        if ($code === '' || !function_exists('imagecreatefromstring')) {
            return null;
        }
        $path = Layout::flagImagePath($code);
        if ($path === null) {
            return null;
        }
        $file = GTS_ROOT . '/public/' . ltrim($path, '/');
        if (!is_file($file)) {
            return null;
        }
        $bytes = file_get_contents($file);
        if ($bytes === false) {
            return null;
        }
        $src = @imagecreatefromstring($bytes);
        if ($src === false) {
            return null;
        }
        $w = imagesx($src);
        $h = imagesy($src);
        $dst = imagecreatetruecolor($w, $h);
        $white = imagecolorallocate($dst, 255, 255, 255);
        imagefilledrectangle($dst, 0, 0, $w, $h, $white);
        imagecopy($dst, $src, 0, 0, 0, 0, $w, $h);
        $tmp = tempnam(sys_get_temp_dir(), 'gtsflag') . '.jpg';
        imagejpeg($dst, $tmp, 90);
        imagedestroy($src);
        imagedestroy($dst);
        $jpg = file_get_contents($tmp);
        @unlink($tmp);
        return $jpg === false ? null : $jpg;
    }

    private static function hexRgb(string $hex): array
    {
        $hex = ltrim($hex, '#');
        return [
            hexdec(substr($hex, 0, 2)) / 255,
            hexdec(substr($hex, 2, 2)) / 255,
            hexdec(substr($hex, 4, 2)) / 255,
        ];
    }

    private static function esc(string $s): string
    {
        $s = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s) ?: '';
        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $s);
    }

    private static function text(array &$ops, float $x, float $y, float $size, string $font, array $rgb, string $s): void
    {
        $ops[] = sprintf(
            'BT /%s %.1f Tf %.3f %.3f %.3f rg %.1f %.1f Td (%s) Tj ET',
            $font, $size, $rgb[0], $rgb[1], $rgb[2], $x, $y, self::esc($s)
        );
    }

    private static function rect(array &$ops, float $x, float $y, float $w, float $h, array $rgb, bool $fill = true): void
    {
        $ops[] = sprintf(
            '%.3f %.3f %.3f rg %.1f %.1f %.1f %.1f re %s',
            $rgb[0], $rgb[1], $rgb[2], $x, $y, $w, $h, $fill ? 'f' : 'S'
        );
    }

    /** Filled circle with an optional stroke, 4 bezier curves. */
    private static function circle(array &$ops, float $cx, float $cy, float $r, array $fill, ?array $stroke = null): void
    {
        $k = 0.5523 * $r;
        $ops[] = sprintf('%.3f %.3f %.3f rg', $fill[0], $fill[1], $fill[2]);
        if ($stroke !== null) {
            $ops[] = sprintf('%.3f %.3f %.3f RG 1 w', $stroke[0], $stroke[1], $stroke[2]);
        }
        $ops[] = sprintf(
            '%.1f %.1f m %.1f %.1f %.1f %.1f %.1f %.1f c %.1f %.1f %.1f %.1f %.1f %.1f c %.1f %.1f %.1f %.1f %.1f %.1f c %.1f %.1f %.1f %.1f %.1f %.1f c %s',
            $cx + $r, $cy,
            $cx + $r, $cy + $k, $cx + $k, $cy + $r, $cx, $cy + $r,
            $cx - $k, $cy + $r, $cx - $r, $cy + $k, $cx - $r, $cy,
            $cx - $r, $cy - $k, $cx - $k, $cy - $r, $cx, $cy - $r,
            $cx + $k, $cy - $r, $cx + $r, $cy - $k, $cx + $r, $cy,
            $stroke !== null ? 'B' : 'f'
        );
    }

    private static function truncate(string $s, int $n): string
    {
        return mb_strlen($s) > $n ? mb_substr($s, 0, $n - 1) . '.' : $s;
    }

    private static function content(array $t, array $game, array $venue, ?array $workspace, bool $hasSeal, bool $hasHomeFlagImg = false, bool $hasAwayFlagImg = false): string
    {
        $navy = self::hexRgb('#0b2a6b');
        $red = self::hexRgb('#c8102e');
        $grey = self::hexRgb('#5e6066');
        $black = [0.1, 0.1, 0.1];
        $ops = [];
        // Outer border.
        $ops[] = sprintf('%.3f %.3f %.3f RG 1.2 w 8 8 584 304 re S', $navy[0], $navy[1], $navy[2]);
        // Header: seal, workspace name, GIIN Tickets.
        if ($hasSeal) {
            $ops[] = 'q 34 0 0 34 20 272 cm /ImSeal Do Q';
        }
        $orgName = $workspace['name'] ?? 'GIIN Tickets';
        self::text($ops, $hasSeal ? 62 : 20, 287, 13, 'F2', $navy, self::truncate($orgName, 44));
        self::text($ops, 440, 287, 10, 'F1', $navy, 'GIIN Tickets');
        // Gold OFFICIAL seal, top right, generated fresh for this ticket:
        // OFFICIAL with the ticket's own seal code under it.
        $gold = self::hexRgb('#d4af37');
        $goldDark = self::hexRgb('#9a7b0a');
        self::circle($ops, 562, 289, 19, $gold, $goldDark);
        self::text($ops, 549, 293, 7, 'F2', $navy, 'OFFICIAL');
        self::text($ops, 553, 284, 6.5, 'F2', $navy, Tickets::sealCode($t));
        $ops[] = sprintf('%.3f %.3f %.3f RG 0.5 w 16 264 m 584 264 l S', $grey[0], $grey[1], $grey[2]);
        // Fixture: flag, home team, VS, away team, flag. An uploaded flag
        // image draws as a picture; otherwise the colour box with the
        // county code, the same fallback as the fixture cards.
        $homeFlag = $game['home_flag'] ?? '';
        $awayFlag = $game['away_flag'] ?? '';
        $homeRgb = self::hexRgb(Layout::flagColor($homeFlag));
        $awayRgb = self::hexRgb(Layout::flagColor($awayFlag));
        if ($hasHomeFlagImg) {
            $ops[] = 'q 34 0 0 18 16 232 cm /ImHomeFlag Do Q';
        } else {
            self::rect($ops, 16, 232, 34, 18, $homeRgb);
            self::text($ops, 23, 238, 10, 'F2', [1, 1, 1], strtoupper($homeFlag));
        }
        self::text($ops, 56, 238, 14, 'F2', $black, self::truncate($game['home_team'], 20));
        self::rect($ops, 288, 232, 26, 18, $red);
        self::text($ops, 294, 238, 10, 'F2', [1, 1, 1], 'VS');
        self::text($ops, 322, 238, 14, 'F2', $black, self::truncate($game['away_team'], 20));
        if ($hasAwayFlagImg) {
            $ops[] = 'q 34 0 0 18 540 232 cm /ImAwayFlag Do Q';
        } else {
            self::rect($ops, 540, 232, 34, 18, $awayRgb);
            self::text($ops, 547, 238, 10, 'F2', [1, 1, 1], strtoupper($awayFlag));
        }
        // Details: event full width, then two columns, then ticket ID and buyer.
        self::text($ops, 16, 202, 8.5, 'F1', $grey, 'Event');
        self::text($ops, 78, 202, 11, 'F2', $black, self::truncate(($game['league_name'] ?? 'Match') . ' - ' . $game['stage'], 52));
        $left = [
            ['Date', date('l, j F Y', strtotime($game['starts_at']))],
            ['Time', date('g:i A', strtotime($game['starts_at']))],
            ['Venue', self::truncate($venue['name'], 30)],
            ['Gate', 'Gate ' . (int) $t['gate_number']],
        ];
        $right = [
            ['Section', self::truncate($t['section_name'], 22)],
            ['Row', $t['row_label']],
            ['Seat', (string) (int) $t['seat_number']],
            ['Price', Helpers::money((float) $t['price'])],
        ];
        $y = 180;
        foreach ($left as [$label, $value]) {
            self::text($ops, 16, $y, 8.5, 'F1', $grey, $label);
            self::text($ops, 78, $y, 11, 'F2', $black, $value);
            $y -= 22;
        }
        $y = 180;
        foreach ($right as [$label, $value]) {
            self::text($ops, 300, $y, 8.5, 'F1', $grey, $label);
            self::text($ops, 362, $y, 11, 'F2', $black, $value);
            $y -= 22;
        }
        // Ticket ID and buyer on the bottom row.
        self::text($ops, 16, 92, 8.5, 'F1', $grey, 'Buyer');
        self::text($ops, 78, 92, 11, 'F2', $black, self::truncate($t['holder_name'], 30));
        self::text($ops, 300, 92, 8.5, 'F1', $grey, 'Ticket ID');
        self::text($ops, 362, 92, 11, 'F2', $black, $t['ticket_code']);
        // QR code, right side.
        $ops[] = 'q 104 0 0 104 462 92 cm /ImQr Do Q';
        self::text($ops, 462, 80, 9, 'F1', $grey, 'One scan only.');
        // Footer.
        self::text($ops, 16, 44, 9, 'F1', $grey, 'Show this ticket at your gate.');
        self::text($ops, 16, 30, 8, 'F1', $grey, 'Signed GIIN ticket. A copied code still admits once only, first scan wins.');
        return implode("\n", $ops);
    }

    private static function assemble(string $content, string $qrJpeg, ?string $sealPath, ?string $homeFlagJpeg = null, ?string $awayFlagJpeg = null): string
    {
        // Object numbers are assigned first, then the page object references
        // them, so the numbers always match whether a seal is present or not.
        $next = 6;
        $sealObj = null;
        $sealBytes = null;
        $sealSize = null;
        if ($sealPath !== null) {
            $sealBytes = file_get_contents($sealPath);
            $sealSize = getimagesize($sealPath);
            if ($sealBytes !== false && $sealSize !== false) {
                $sealObj = $next++;
            } else {
                $sealBytes = null;
            }
        }
        $homeFlagObj = $homeFlagJpeg !== null ? $next++ : null;
        $awayFlagObj = $awayFlagJpeg !== null ? $next++ : null;
        $qrObj = $next++;
        $contentObj = $next++;
        $objects = [];
        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objects[2] = '<< /Type /Pages /Kids [3 0 R] /Count 1 >>';
        $fonts = '<< /F1 4 0 R /F2 5 0 R >>';
        $xobjects = '<< /ImQr ' . $qrObj . ' 0 R' . ($sealObj !== null ? ' /ImSeal ' . $sealObj . ' 0 R' : '')
            . ($homeFlagObj !== null ? ' /ImHomeFlag ' . $homeFlagObj . ' 0 R' : '')
            . ($awayFlagObj !== null ? ' /ImAwayFlag ' . $awayFlagObj . ' 0 R' : '') . ' >>';
        $objects[3] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ' . self::PAGE_W . ' ' . self::PAGE_H . ']'
            . ' /Resources << /Font ' . $fonts . ' /XObject ' . $xobjects . ' >> /Contents ' . $contentObj . ' 0 R >>';
        $objects[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $objects[5] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
        if ($sealObj !== null) {
            $objects[$sealObj] = '<< /Type /XObject /Subtype /Image /Width ' . (int) $sealSize[0]
                . ' /Height ' . (int) $sealSize[1] . ' /ColorSpace /DeviceRGB /BitsPerComponent 8'
                . ' /Filter /DCTDecode /Length ' . strlen($sealBytes) . ' >>'
                . "\nstream\n" . $sealBytes . "\nendstream";
        }
        foreach ([[$homeFlagObj, $homeFlagJpeg], [$awayFlagObj, $awayFlagJpeg]] as [$obj, $jpg]) {
            if ($obj !== null && $jpg !== null) {
                $size = getimagesizefromstring($jpg);
                $objects[$obj] = '<< /Type /XObject /Subtype /Image /Width ' . (int) $size[0]
                    . ' /Height ' . (int) $size[1] . ' /ColorSpace /DeviceRGB /BitsPerComponent 8'
                    . ' /Filter /DCTDecode /Length ' . strlen($jpg) . ' >>'
                    . "\nstream\n" . $jpg . "\nendstream";
            }
        }
        $qrSize = getimagesizefromstring($qrJpeg);
        $objects[$qrObj] = '<< /Type /XObject /Subtype /Image /Width ' . (int) $qrSize[0]
            . ' /Height ' . (int) $qrSize[1] . ' /ColorSpace /DeviceRGB /BitsPerComponent 8'
            . ' /Filter /DCTDecode /Length ' . strlen($qrJpeg) . ' >>'
            . "\nstream\n" . $qrJpeg . "\nendstream";
        $objects[$contentObj] = '<< /Length ' . strlen($content) . " >>\nstream\n" . $content . "\nendstream";
        $pdf = "%PDF-1.4\n";
        $offsets = [];
        $max = max(array_keys($objects));
        for ($i = 1; $i <= $max; $i++) {
            if (!isset($objects[$i])) {
                continue;
            }
            $offsets[$i] = strlen($pdf);
            $pdf .= $i . " 0 obj\n" . $objects[$i] . "\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= 'xref' . "\n0 " . ($max + 1) . "\n";
        $pdf .= "0000000000 65535 f \n";
        for ($i = 1; $i <= $max; $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$i] ?? 0);
        }
        $pdf .= 'trailer' . "\n<< /Size " . ($max + 1) . ' /Root 1 0 R >>' . "\nstartxref\n" . $xref . "\n%%EOF";
        return $pdf;
    }
}
