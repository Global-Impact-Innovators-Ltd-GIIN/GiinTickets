<?php
// GIIN Ticketing System - QR codes (vendored phpqrcode, LGPL 3).
// The code image is always written to a file first, so no headers leak.
// No em dashes or en dashes in this file.

namespace GTS\Lib;

class Qr
{
    private static function lib(): void
    {
        static $loaded = false;
        if ($loaded) {
            return;
        }
        // The vendored library is old: it raises deprecations on PHP 8.1
        // and above (optional parameters before required ones, dynamic
        // properties, float to int) and warns about its missing optional
        // vector backend (qrvect.php), which PNG output never uses. Mute
        // those two levels around the include only, so the error log stays
        // clean on every ticket render. Real failures still surface as
        // exceptions or a missing file.
        $level = error_reporting();
        error_reporting($level & ~E_DEPRECATED & ~E_WARNING);
        try {
            require_once GTS_ROOT . '/src/vendor/phpqrcode/qrlib.php';
        } finally {
            error_reporting($level);
        }
        $loaded = true;
    }

    /** Render a QR code PNG to a file. Returns true on success. */
    public static function toFile(string $text, string $path, int $size = 6, int $margin = 2): bool
    {
        self::lib();
        $dir = dirname($path);
        if (!is_dir($dir)) {
            mkdir($dir, 0770, true);
        }
        $level = error_reporting();
        error_reporting($level & ~E_DEPRECATED);
        try {
            \QRcode::png($text, $path, QR_ECLEVEL_M, $size, $margin);
        } finally {
            error_reporting($level);
        }
        return file_exists($path) && filesize($path) > 0;
    }

    /** Render a QR code PNG and return it as a data URI. */
    public static function dataUri(string $text, int $size = 6, int $margin = 2): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'gtsqr') . '.png';
        self::toFile($text, $tmp, $size, $margin);
        $data = file_get_contents($tmp);
        @unlink($tmp);
        return 'data:image/png;base64,' . base64_encode($data);
    }
}
