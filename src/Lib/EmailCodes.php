<?php
// GIIN Ticketing System - one time codes for the guest wallet by email.
// A buyer enters the email they bought with, gets a 6 digit code by
// email, and the code loads their tickets into the wallet. No password,
// no account. The code is stored only as an HMAC with the server secret,
// expires after 60 seconds, works once, and is rate limited per email.
// Mirrors PhoneCodes, which does the same over SMS. No em dashes or
// en dashes in this file.

namespace GTS\Lib;

class EmailCodes
{
    public const TTL_MINUTES = 1;
    public const MAX_PER_HOUR = 3;
    public const MAX_ATTEMPTS = 5;

    /** Lowercase and trim. */
    public static function normalize(string $email): string
    {
        return strtolower(trim($email));
    }

    /** True when the address looks like a real email address. */
    public static function valid(string $email): bool
    {
        return filter_var(self::normalize($email), FILTER_VALIDATE_EMAIL) !== false;
    }

    /**
     * Create a fresh code for an email and send it. Returns
     * ['ok' => bool, 'message' => string]. Older unused codes for the
     * same email and purpose are cancelled first.
     */
    public static function requestCode(string $email, string $purpose = 'wallet'): array
    {
        $email = self::normalize($email);
        if (!self::valid($email)) {
            return ['ok' => false, 'message' => 'Enter a valid email address.'];
        }
        $recent = (int) Database::fetchColumn(
            "SELECT COUNT(*) FROM email_codes WHERE email = ? AND purpose = ? AND created_at >= ?",
            [$email, $purpose, gmdate('Y-m-d H:i:s', time() - 3600)]
        );
        if ($recent >= self::MAX_PER_HOUR) {
            return ['ok' => false, 'message' => 'Too many codes sent to this email. Try again later.'];
        }
        Database::run(
            "UPDATE email_codes SET used_at = ? WHERE email = ? AND purpose = ? AND used_at IS NULL",
            [Database::now(), $email, $purpose]
        );
        $code = (string) random_int(100000, 999999);
        $hash = self::hash($code);
        Database::run(
            "INSERT INTO email_codes (email, purpose, code_hash, expires_at, attempts, used_at, created_at) VALUES (?, ?, ?, ?, 0, NULL, ?)",
            [$email, $purpose, $hash, gmdate('Y-m-d H:i:s', time() + self::TTL_MINUTES * 60), Database::now()]
        );
        if (!Mailer::sendWalletCode($email, $code)) {
            Database::run(
                "UPDATE email_codes SET used_at = ? WHERE email = ? AND purpose = ? AND code_hash = ? AND used_at IS NULL",
                [Database::now(), $email, $purpose, $hash]
            );
            return ['ok' => false, 'message' => 'The code could not be sent. Try again in a moment.'];
        }
        return ['ok' => true, 'message' => 'Code sent by email to ' . $email . '. It expires in 60 seconds.'];
    }

    /**
     * Check a code. Returns true only for the latest live code for this
     * email and purpose. A wrong guess counts against the code, and after
     * too many guesses the code is cancelled. A good code is used up at
     * once and can never be used again.
     */
    public static function verifyCode(string $email, string $code, string $purpose = 'wallet'): bool
    {
        $email = self::normalize($email);
        $code = trim($code);
        if ($code === '') {
            return false;
        }
        $row = Database::fetch(
            "SELECT * FROM email_codes WHERE email = ? AND purpose = ? AND used_at IS NULL ORDER BY id DESC LIMIT 1",
            [$email, $purpose]
        );
        if ($row === null) {
            return false;
        }
        if (strtotime((string) $row['expires_at']) <= time()) {
            Database::run("UPDATE email_codes SET used_at = ? WHERE id = ?", [Database::now(), (int) $row['id']]);
            return false;
        }
        $attempts = (int) $row['attempts'] + 1;
        Database::run("UPDATE email_codes SET attempts = ? WHERE id = ?", [$attempts, (int) $row['id']]);
        if ($attempts > self::MAX_ATTEMPTS) {
            Database::run("UPDATE email_codes SET used_at = ? WHERE id = ?", [Database::now(), (int) $row['id']]);
            return false;
        }
        if (!hash_equals((string) $row['code_hash'], self::hash($code))) {
            return false;
        }
        Database::run("UPDATE email_codes SET used_at = ? WHERE id = ?", [Database::now(), (int) $row['id']]);
        return true;
    }

    private static function hash(string $code): string
    {
        return hash_hmac('sha256', $code, (string) (gts_config('app_secret') ?? ''));
    }
}
