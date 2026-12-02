<?php
// GIIN Ticketing System - one time codes for the guest wallet.
// A buyer enters their phone number, gets a 6 digit code by WhatsApp, and the
// code loads their tickets into the wallet. No password, no account. The
// code is stored only as an HMAC with the server secret, expires after
// 60 seconds, works once, and is rate limited per phone. No em dashes or
// en dashes in this file.

namespace GTS\Lib;

class PhoneCodes
{
    public const TTL_MINUTES = 1;
    public const MAX_PER_HOUR = 3;
    public const MAX_ATTEMPTS = 5;

    /** Strip spaces and dashes, keep a leading plus. */
    public static function normalize(string $phone): string
    {
        $phone = trim($phone);
        $plus = str_starts_with($phone, '+') ? '+' : '';
        $digits = preg_replace('/[^0-9]/', '', $phone) ?? '';
        return $plus . $digits;
    }

    /** True when the number looks like a real phone number. */
    public static function valid(string $phone): bool
    {
        $digits = preg_replace('/[^0-9]/', '', $phone) ?? '';
        return strlen($digits) >= 9 && strlen($digits) <= 15;
    }

    /**
     * Create a fresh code for a phone and send it by WhatsApp. Returns
     * ['ok' => bool, 'message' => string]. Older unused codes for the
     * same phone and purpose are cancelled first.
     */
    public static function requestCode(string $phone, string $purpose = 'wallet'): array
    {
        $phone = self::normalize($phone);
        if (!self::valid($phone)) {
            return ['ok' => false, 'message' => 'Enter a valid phone number.'];
        }
        $recent = (int) Database::fetchColumn(
            "SELECT COUNT(*) FROM phone_codes WHERE phone = ? AND purpose = ? AND created_at >= ?",
            [$phone, $purpose, gmdate('Y-m-d H:i:s', time() - 3600)]
        );
        if ($recent >= self::MAX_PER_HOUR) {
            return ['ok' => false, 'message' => 'Too many codes sent to this number. Try again later.'];
        }
        Database::run(
            "UPDATE phone_codes SET used_at = ? WHERE phone = ? AND purpose = ? AND used_at IS NULL",
            [Database::now(), $phone, $purpose]
        );
        $code = (string) random_int(100000, 999999);
        $hash = self::hash($code);
        Database::run(
            "INSERT INTO phone_codes (phone, purpose, code_hash, expires_at, attempts, used_at, created_at) VALUES (?, ?, ?, ?, 0, NULL, ?)",
            [$phone, $purpose, $hash, gmdate('Y-m-d H:i:s', time() + self::TTL_MINUTES * 60), Database::now()]
        );
        if (!WhatsApp::sendAuthCode($phone, $code)) {
            Database::run(
                "UPDATE phone_codes SET used_at = ? WHERE phone = ? AND purpose = ? AND code_hash = ? AND used_at IS NULL",
                [Database::now(), $phone, $purpose, $hash]
            );
            return ['ok' => false, 'message' => 'The code could not be sent. Try again in a moment.'];
        }
        return ['ok' => true, 'message' => 'Code sent by WhatsApp to ' . $phone . '. It expires in 60 seconds.'];
    }

    /**
     * Check a code. Returns true only for the latest live code for this
     * phone and purpose. A wrong guess counts against the code, and after
     * too many guesses the code is cancelled. A good code is used up at
     * once and can never be used again.
     */
    public static function verifyCode(string $phone, string $code, string $purpose = 'wallet'): bool
    {
        $phone = self::normalize($phone);
        $code = trim($code);
        if ($code === '') {
            return false;
        }
        $row = Database::fetch(
            "SELECT * FROM phone_codes WHERE phone = ? AND purpose = ? AND used_at IS NULL ORDER BY id DESC LIMIT 1",
            [$phone, $purpose]
        );
        if ($row === null) {
            return false;
        }
        if (strtotime((string) $row['expires_at']) <= time()) {
            Database::run("UPDATE phone_codes SET used_at = ? WHERE id = ?", [Database::now(), (int) $row['id']]);
            return false;
        }
        $attempts = (int) $row['attempts'] + 1;
        Database::run("UPDATE phone_codes SET attempts = ? WHERE id = ?", [$attempts, (int) $row['id']]);
        if ($attempts > self::MAX_ATTEMPTS) {
            Database::run("UPDATE phone_codes SET used_at = ? WHERE id = ?", [Database::now(), (int) $row['id']]);
            return false;
        }
        if (!hash_equals((string) $row['code_hash'], self::hash($code))) {
            return false;
        }
        Database::run("UPDATE phone_codes SET used_at = ? WHERE id = ?", [Database::now(), (int) $row['id']]);
        return true;
    }

    private static function hash(string $code): string
    {
        return hash_hmac('sha256', $code, (string) (gts_config('app_secret') ?? ''));
    }
}
