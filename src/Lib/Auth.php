<?php
// GIIN Ticketing System - staff authentication (Argon2id, sessions).
// Buyer checkout needs no account. Organizers and gate verifiers sign
// in at staff-signin.php. The Platform Owner signs in at console.php
// only, never through the staff door.
// No em dashes or en dashes in this file.

namespace GTS\Lib;

class Auth
{
    public const ROLES = [
        'platform_owner' => 'Platform Owner',
        'super_admin' => 'Ministry Super Admin',
        'ticket_monitor' => 'Ticket Monitor',
        'finance_monitor' => 'Finance Monitor',
        'seat_monitor' => 'Seat Monitor',
        'gate_verifier' => 'Gate Verifier',
    ];

    /** Roles that sign in as Organizer and open the staff portal. */
    public const ORGANIZER_ROLES = ['super_admin', 'ticket_monitor', 'finance_monitor', 'seat_monitor'];

    /** The two choices on the staff sign in page. The Platform Owner
     *  is not one of them: the owner signs in at console.php only. */
    public const SIGNIN_ROLES = [
        'organizer' => 'Organizer',
        'gate_verifier' => 'Gate Verifier',
    ];

    /**
     * The staff sign in page asks the person to pick who they are first,
     * then checks the account against that pick. Returns the portal the
     * person is taken to (staff.php or gate.php), or null when the account
     * does not match the pick. A gate verifier cannot open the staff
     * portal, and an organizer cannot open the gate page. The Platform
     * Owner is never routed from this page: that door is console.php.
     */
    public static function portalForRole(string $picked, array $user): ?string
    {
        if ($picked === 'organizer' && in_array($user['role'], self::ORGANIZER_ROLES, true)) {
            return 'staff.php';
        }
        if ($picked === 'gate_verifier' && $user['role'] === 'gate_verifier') {
            return 'gate.php';
        }
        return null;
    }

    public static function hashPassword(string $password): string
    {
        return password_hash($password, PASSWORD_ARGON2ID);
    }

    public static function verifyPassword(string $password, string $hash): bool
    {
        return password_verify($password, $hash);
    }

    /** Attempt a staff sign in. Returns the user row or null. */
    public static function attempt(string $email, string $password): ?array
    {
        // Too many failed attempts locks the account for the lockout
        // window set in Platform Settings, even with the right password.
        if (PlatformSettings::isLockedOut($email)) {
            Audit::log(null, null, 'login_locked', 'users', null, 'Sign in locked after too many failed attempts for ' . $email);
            return null;
        }
        $user = Database::fetch(
            "SELECT * FROM users WHERE email = ? AND status = 'active' LIMIT 1",
            [$email]
        );
        if ($user === null) {
            return null;
        }
        if (!self::verifyPassword($password, $user['password_hash'])) {
            return null;
        }
        session_regenerate_id(true);
        $_SESSION['user_id'] = (int) $user['id'];
        $_SESSION['user_role'] = $user['role'];
        $_SESSION['workspace_id'] = $user['workspace_id'] === null ? null : (int) $user['workspace_id'];
        $_SESSION['last_activity'] = time();
        Database::run(
            "UPDATE users SET last_login_at = ? WHERE id = ?",
            [Database::now(), $user['id']]
        );
        Audit::log((int) $user['id'], $user['workspace_id'] === null ? null : (int) $user['workspace_id'], 'staff_login', 'users', (int) $user['id'], 'Staff sign in: ' . $user['role']);
        return $user;
    }

    public static function logout(): void
    {
        unset($_SESSION['user_id'], $_SESSION['user_role'], $_SESSION['workspace_id'], $_SESSION['last_activity']);
        session_regenerate_id(true);
    }

    public static function user(): ?array
    {
        if (empty($_SESSION['user_id'])) {
            return null;
        }
        // Session timeout from Platform Settings: no activity for this
        // long signs the person out. A session from before this rule
        // has no activity stamp yet, so it starts fresh instead.
        $timeout = (int) (PlatformSettings::get('session_timeout_minutes') ?? 60);
        if ($timeout > 0 && isset($_SESSION['last_activity']) && (time() - (int) $_SESSION['last_activity']) > $timeout * 60) {
            self::logout();
            return null;
        }
        $_SESSION['last_activity'] = time();
        return Database::fetch(
            "SELECT * FROM users WHERE id = ? AND status = 'active' LIMIT 1",
            [(int) $_SESSION['user_id']]
        );
    }

    public static function check(): bool
    {
        return self::user() !== null;
    }

    public static function role(): ?string
    {
        return $_SESSION['user_role'] ?? null;
    }

    /** Require one of the given roles, else send the user to the sign in page. */
    public static function requireRole(array $roles, string $loginUrl): array
    {
        $user = self::user();
        if ($user === null || !in_array($user['role'], $roles, true)) {
            Helpers::redirect($loginUrl);
        }
        return $user;
    }

    /** Create a staff user. Returns the new user id. */
    public static function createUser(?int $workspaceId, string $name, string $email, string $password, string $role): int
    {
        if (!isset(self::ROLES[$role])) {
            throw new \InvalidArgumentException('Unknown role: ' . $role);
        }
        Database::run(
            "INSERT INTO users (workspace_id, name, email, password_hash, role, status, created_at) VALUES (?, ?, ?, ?, ?, 'active', ?)",
            [$workspaceId, $name, $email, self::hashPassword($password), $role, Database::now()]
        );
        return (int) Database::lastInsertId();
    }

    /** Set a new password for a staff user. The old password stops working at once. */
    public static function resetPassword(int $userId, string $password): void
    {
        Database::run(
            "UPDATE users SET password_hash = ? WHERE id = ?",
            [self::hashPassword($password), $userId]
        );
    }
}
