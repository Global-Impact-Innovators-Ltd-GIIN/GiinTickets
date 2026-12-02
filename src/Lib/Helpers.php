<?php
// GIIN Ticketing System - small helpers: escaping, money, CSRF, flashes.
// No em dashes or en dashes in this file.

namespace GTS\Lib;

class Helpers
{
    public static function esc(?string $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function money(float $amount, string $currency = 'LD'): string
    {
        return 'L$' . number_format($amount, 2);
    }

    /**
     * US dollar value of a Liberian dollar amount at the given rate
     * (Liberian dollars per US$1). The rate comes from the workspace
     * setting usd_rate_ld, so the figure on screen always names the
     * rate it was computed with. A zero or negative rate renders as
     * zero rather than dividing by it.
     */
    public static function moneyUsd(float $ldAmount, float $rate): string
    {
        if ($rate <= 0) {
            return '$0.00';
        }
        return '$' . number_format($ldAmount / $rate, 2);
    }

    public static function moneyShort(float $amount): string
    {
        return 'L$' . number_format($amount, 0);
    }

    /** One short random code, uppercase letters and digits, no confusing chars. */
    public static function code(int $length = 8): string
    {
        $chars = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
        $out = '';
        for ($i = 0; $i < $length; $i++) {
            $out .= $chars[random_int(0, strlen($chars) - 1)];
        }
        return $out;
    }

    public static function csrfToken(): string
    {
        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['csrf_token'];
    }

    public static function csrfField(): string
    {
        return '<input type="hidden" name="csrf_token" value="' . self::esc(self::csrfToken()) . '">';
    }

    public static function csrfCheck(): bool
    {
        $sent = $_POST['csrf_token'] ?? '';
        return is_string($sent) && hash_equals(self::csrfToken(), $sent);
    }

    public static function requireCsrf(): void
    {
        if (!self::csrfCheck()) {
            http_response_code(403);
            exit('Invalid request. Please go back and try again.');
        }
    }

    public static function flash(string $key, ?string $message = null): ?string
    {
        if ($message !== null) {
            $_SESSION['flash_' . $key] = $message;
            return null;
        }
        $value = $_SESSION['flash_' . $key] ?? null;
        unset($_SESSION['flash_' . $key]);
        return $value;
    }

    public static function redirect(string $url): void
    {
        header('Location: ' . $url);
        exit;
    }

    public static function clientIp(): string
    {
        return $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    }

    public static function isPost(): bool
    {
        return ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
    }

    public static function post(string $key, string $default = ''): string
    {
        return trim((string) ($_POST[$key] ?? $default));
    }

    public static function get(string $key, string $default = ''): string
    {
        return trim((string) ($_GET[$key] ?? $default));
    }

    public static function postInt(string $key, int $default = 0): int
    {
        return (int) ($_POST[$key] ?? $default);
    }

    public static function getInt(string $key, int $default = 0): int
    {
        return (int) ($_GET[$key] ?? $default);
    }

    public static function slug(string $text): string
    {
        $text = strtolower(trim($text));
        $text = preg_replace('/[^a-z0-9]+/', '-', $text);
        return trim($text, '-');
    }

    public static function validEmail(string $email): bool
    {
        return filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
    }
}
