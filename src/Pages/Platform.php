<?php
// GIIN Ticketing System - Platform Owner portal (Super Super Admin, GIIN).
// System health only. Organiser business data (ticket counts, buyers,
// amounts, revenue) is LOCKED unless the organiser approved a consent
// request for that workspace, or a court order is recorded with a
// reference. The lock is enforced in code in canViewBusiness(), not just
// in words: every business data view calls it first, and a locked view
// shows no numbers at all. Court orders are recorded in the settings
// table under court_order_ref, because the schema has no separate court
// order table; the reference and the audit entry are the record.
// Rent requests are workspaces with status pending: creating a workspace
// files a rent request, approving it makes the workspace active.
// No em dashes or en dashes in this file.

namespace GTS\Pages;

use GTS\Lib\Analytics;
use GTS\Lib\Audit;
use GTS\Lib\Auth;
use GTS\Lib\Database;
use GTS\Lib\Helpers;
use GTS\Lib\Layout;
use GTS\Lib\PlatformSettings;
use GTS\Lib\Schema;

class Platform
{
    public const CONSENT_SCOPE = 'business_data';

    /** Entry point for public/platform.php. */
    public static function handle(): void
    {
        // Public Rent a Workspace page: application form only. A visitor
        // must NOT see any workspaces already using the system, so this
        // page lists none, no names, no logos, no details. Filing the form
        // creates a workspace with status pending, which is the rent
        // request the Platform Owner approves inside the owner portal.
        if (Helpers::get('view', '') === 'rent') {
            if (Helpers::isPost() && Helpers::post('action') === 'rent_request') {
                Helpers::requireCsrf();
                $name = trim(Helpers::post('name'));
                $contactName = trim(Helpers::post('contact_name'));
                $email = trim(Helpers::post('contact_email'));
                $phone = trim(Helpers::post('contact_phone'));
                if ($name === '' || $contactName === '' || !Helpers::validEmail($email)) {
                    Helpers::flash('error', 'Please fill in the organisation name, your name and a valid email.');
                    echo self::rentPage();
                    return;
                }
                if (PlatformSettings::workspacesAtLimit()) {
                    Helpers::flash('error', 'GIIN is not taking new workspaces at the moment. Please try again later.');
                    echo self::rentPage();
                    return;
                }
                $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($name)), '-');
                $slug = $slug !== '' ? $slug : 'workspace-' . strtolower(Helpers::code(6));
                $base = $slug;
                $n = 2;
                while (Database::fetch("SELECT id FROM workspaces WHERE slug = ? LIMIT 1", [$slug]) !== null) {
                    $slug = $base . '-' . $n++;
                }
                Database::run(
                    "INSERT INTO workspaces (name, slug, logo_path, plan, status, contact_name, contact_email, contact_phone, created_at) VALUES (?, ?, NULL, 'standard', 'pending', ?, ?, ?, ?)",
                    [$name, $slug, $contactName, $email, $phone, Database::now()]
                );
                $id = (int) Database::lastInsertId();
                PlatformSettings::seedWorkspaceDefaults($id);
                Audit::log(null, $id, 'rent_request_filed', 'workspaces', $id, 'Rent request filed for ' . $name . ' by ' . $contactName . ' (' . $email . ').');
                PlatformSettings::notifyAlert(
                    'New rent request: ' . $name,
                    'A rent request was filed for ' . $name . ' by ' . $contactName . ' (' . $email . '). Approve or reject it in the Platform Owner portal, under Workspaces.'
                );
                echo self::rentDonePage();
                return;
            }
            echo self::rentPage();
            return;
        }

        // Sign in lives at console.php only, the console entry point.
        // This portal never takes a sign in itself: anyone who is not a
        // signed in Platform Owner is sent to the console door, which
        // signs the person straight back out when the account is not a
        // Platform Owner account.

        if (Helpers::isPost() && Helpers::post('action') === 'logout') {
            Helpers::requireCsrf();
            $u = Auth::user();
            if ($u !== null) {
                Audit::log((int) $u['id'], null, 'platform_logout', 'users', (int) $u['id'], 'Platform Owner sign out.');
            }
            Auth::logout();
            Helpers::redirect('console.php');
        }

        $user = Auth::user();
        if ($user === null || $user['role'] !== 'platform_owner') {
            Helpers::redirect('console.php');
        }

        $view = Helpers::get('view', 'health');
        if (Helpers::isPost()) {
            self::handlePost($user);
        }

        $body = Layout::flashes() . self::ownerBar($user);
        switch ($view) {
            case 'workspaces':
                $body .= self::workspacesView($user);
                break;
            case 'workspace':
                $body .= self::workspaceDetail($user, Helpers::getInt('id'));
                break;
            case 'consent':
                $body .= self::consentView($user);
                break;
            case 'venue':
                $body .= self::venueView($user);
                break;
            case 'settings':
                $body .= self::settingsView($user);
                break;
            case 'audit':
                $body .= self::auditView($user);
                break;
            default:
                $body .= self::healthView($user);
                break;
        }
        echo Layout::page('Platform portal', null, $body, 'platform.php', 'Platform home');
    }

    /** Platform Owner sign in page, rendered by the console door
     *  (public/console.php). Separate from the buyer hub and staff
     *  portal. The form posts back to the door given in $action, never
     *  to the portal itself. */
    public static function signinPage(string $action = 'console.php'): string
    {
        $body = Layout::flashes()
            . '<h1>' . Layout::icon('shield') . ' Platform Owner sign in</h1>'
            . '<p class="muted">GIIN Platform Owner only. This is the console entry point: it leads only to the platform portal, which shows system health. Organiser business data is locked unless the organiser approves a consent request, or a court order is recorded.</p>'
            . '<div class="card"><form class="form" method="post" action="' . Helpers::esc($action) . '">' . Helpers::csrfField()
            . '<input type="hidden" name="action" value="login">'
            . '<label for="email">Email</label><input id="email" name="email" type="email" required autocomplete="username" maxlength="200">'
            . '<label for="password">Password</label><input id="password" name="password" type="password" required autocomplete="current-password">'
            . '<p><button class="btn btn-block" type="submit" data-tip="Sign in to the platform portal">Sign in</button></p></form></div>'
            . '<p class="muted">Every sign in is written to the audit log.</p>'
            . '<p><a href="platform.php?view=rent" data-tip="Apply to rent a workspace">Rent a workspace for your organisation</a></p>';
        $support = PlatformSettings::supportContact();
        if ($support !== '') {
            $body .= '<p class="muted">Support: ' . Helpers::esc($support) . '</p>';
        }
        return Layout::page('Platform Owner sign in', null, $body);
    }

    /** Public Rent a Workspace application form. No workspace list here. */
    public static function rentPage(): string
    {
        $body = Layout::flashes()
            . '<h1>' . Layout::icon('shield') . ' Rent a Workspace</h1>'
            . '<p class="muted">GIIN owns the platform and rents workspaces. Fill in this form to apply. GIIN will contact you about your workspace, your venue and your plan.</p>'
            . '<div class="card"><form class="form" method="post" action="platform.php?view=rent">' . Helpers::csrfField()
            . '<input type="hidden" name="action" value="rent_request">'
            . '<label for="name">Organisation name</label><input id="name" name="name" type="text" required maxlength="200" data-tip="Your organisation or company name">'
            . '<label for="contact_name">Your name</label><input id="contact_name" name="contact_name" type="text" required maxlength="200" data-tip="The person GIIN should contact">'
            . '<label for="contact_email">Email</label><input id="contact_email" name="contact_email" type="email" required maxlength="200" data-tip="Email GIIN will reply to">'
            . '<label for="contact_phone">Phone</label><input id="contact_phone" name="contact_phone" type="tel" maxlength="50" data-tip="Phone GIIN can reach you on">'
            . '<p><button class="btn btn-block" type="submit" data-tip="Send your rent request">Send rent request</button></p></form></div>'
            . '<p><a href="platform.php" data-tip="Back to the platform sign in">Back to sign in</a></p>';
        return Layout::page('Rent a Workspace', null, $body);
    }

    /** Confirmation after a rent request is filed. */
    public static function rentDonePage(): string
    {
        $body = '<h1>Request received</h1>'
            . '<p>Your rent request was received. GIIN will contact you about your workspace, your venue and your plan.</p>'
            . '<p><a class="btn" href="index.php?page=hub" data-tip="Back to the buyer home">Back to home</a></p>';
        return Layout::page('Rent request received', null, $body);
    }

    private static function ownerBar(array $user): string
    {
        $tiles = [
            ['health', 'home', 'Health', 'System health'],
            ['workspaces', 'users', 'Workspaces', 'Rent and plans'],
            ['consent', 'shield', 'Consent', 'Business data access'],
            ['venue', 'venue', 'Venue setup', 'Venues for organisers'],
            ['settings', 'settings', 'Settings', 'Platform settings'],
            ['audit', 'list', 'Audit log', 'Who did what'],
        ];
        $out = '<p><b>' . Helpers::esc($user['name']) . '</b> <span class="pill">Platform Owner</span></p><div class="adminhub">';
        foreach ($tiles as $t) {
            $out .= '<a class="ahub-card" href="platform.php?view=' . $t[0] . '" data-tip="' . Helpers::esc($t[3]) . '">' . Layout::icon($t[1]) . '<b>' . $t[2] . '</b><span>' . $t[3] . '</span></a>';
        }
        $out .= '</div>'
            . '<form method="post" action="platform.php" style="margin:10px 0">' . Helpers::csrfField()
            . '<input type="hidden" name="action" value="logout">'
            . '<button class="btn btn-ghost btn-sm" type="submit" data-tip="Sign out of the platform portal">Sign out</button></form>';
        return $out;
    }

    /**
     * The business data lock. True only when the organiser approved a
     * consent request for business data, or a court order reference is
     * recorded for the workspace. Nothing else unlocks it.
     */
    /**
     * The approved consent that still unlocks business data for a
     * workspace, or null. A consent expires after the number of days in
     * Platform Settings (0 means it never expires). An expired consent
     * unlocks nothing, exactly like no consent at all.
     */
    private static function consentUnlock(int $workspaceId): ?array
    {
        $consent = Database::fetch(
            "SELECT * FROM consent_requests WHERE workspace_id = ? AND scope = ? AND status = 'approved' ORDER BY decided_at DESC LIMIT 1",
            [$workspaceId, self::CONSENT_SCOPE]
        );
        if ($consent === null) {
            return null;
        }
        $validDays = (int) (PlatformSettings::get('consent_valid_days') ?? 0);
        if ($validDays > 0 && !empty($consent['decided_at'])
            && strtotime((string) $consent['decided_at']) < time() - $validDays * 86400) {
            return null;
        }
        return $consent;
    }

    /** True when an approved consent for a workspace has expired. */
    private static function consentExpired(int $workspaceId): bool
    {
        $consent = Database::fetch(
            "SELECT * FROM consent_requests WHERE workspace_id = ? AND scope = ? AND status = 'approved' ORDER BY decided_at DESC LIMIT 1",
            [$workspaceId, self::CONSENT_SCOPE]
        );
        if ($consent === null) {
            return false;
        }
        $validDays = (int) (PlatformSettings::get('consent_valid_days') ?? 0);
        return $validDays > 0 && !empty($consent['decided_at'])
            && strtotime((string) $consent['decided_at']) < time() - $validDays * 86400;
    }

    public static function canViewBusiness(int $workspaceId): bool
    {
        if (self::consentUnlock($workspaceId) !== null) {
            return true;
        }
        return self::courtOrderRef($workspaceId) !== null;
    }

    /** Court order reference recorded for a workspace, or null. */
    public static function courtOrderRef(int $workspaceId): ?string
    {
        $row = Database::fetch(
            "SELECT setting_value FROM settings WHERE workspace_id = ? AND setting_key = 'court_order_ref'",
            [$workspaceId]
        );
        if ($row === null || trim((string) $row['setting_value']) === '') {
            return null;
        }
        return (string) $row['setting_value'];
    }

    /** Short lock state text for a workspace, used on every business data view. */
    public static function lockState(int $workspaceId): string
    {
        $consent = self::consentUnlock($workspaceId);
        if ($consent !== null) {
            return 'Unlocked by organiser consent, approved ' . $consent['decided_at'] . '.';
        }
        $ref = self::courtOrderRef($workspaceId);
        if ($ref !== null) {
            return 'Unlocked by court order, reference ' . $ref . '.';
        }
        if (self::consentExpired($workspaceId)) {
            return 'Locked. The organiser consent has expired. Ask for consent again, or record a court order.';
        }
        $pending = Database::fetch(
            "SELECT * FROM consent_requests WHERE workspace_id = ? AND scope = ? AND status = 'pending' ORDER BY created_at DESC LIMIT 1",
            [$workspaceId, self::CONSENT_SCOPE]
        );
        if ($pending !== null) {
            return 'Locked. A consent request is waiting for the organiser since ' . $pending['created_at'] . '.';
        }
        return 'Locked. No consent granted and no court order recorded.';
    }

    /** Handle Platform Owner POST actions. Redirects after every action. */
    private static function handlePost(array $user): void
    {
        if (!Helpers::isPost()) {
            return;
        }
        $action = Helpers::post('action');
        $uid = (int) $user['id'];
        Helpers::requireCsrf();

        if ($action === 'workspace_create') {
            $name = Helpers::post('name');
            $slug = Helpers::slug(Helpers::post('slug', $name));
            $plan = Helpers::post('plan', 'standard');
            $contactName = Helpers::post('contact_name');
            $contactEmail = Helpers::post('contact_email');
            $contactPhone = Helpers::post('contact_phone');
            if ($name === '' || $slug === '' || !in_array($plan, ['standard', 'ministry', 'premium'], true)) {
                Helpers::flash('error', 'Enter a workspace name and pick a plan.');
            } elseif (PlatformSettings::workspacesAtLimit()) {
                Helpers::flash('error', 'The workspace limit in Platform Settings is reached. Raise the limit before creating another workspace.');
            } else {
                $exists = Database::fetch("SELECT id FROM workspaces WHERE slug = ? LIMIT 1", [$slug]);
                if ($exists !== null) {
                    Helpers::flash('error', 'That short name is already in use. Pick another one.');
                } else {
                    Database::run(
                        "INSERT INTO workspaces (name, slug, logo_path, plan, status, contact_name, contact_email, contact_phone, created_at) VALUES (?, ?, NULL, ?, 'pending', ?, ?, ?, ?)",
                        [$name, $slug, $plan, $contactName, $contactEmail, $contactPhone, Database::now()]
                    );
                    $id = (int) Database::lastInsertId();
                    PlatformSettings::seedWorkspaceDefaults($id);
                    Audit::log($uid, $id, 'workspace_create', 'workspaces', $id, 'Workspace created as a rent request: ' . $name . ' (plan ' . $plan . ')');
                    Helpers::flash('ok', 'Workspace created as a rent request. Approve it below to make it active.');
                }
            }
            Helpers::redirect('platform.php?view=workspaces');
        }

        if (in_array($action, ['workspace_approve', 'workspace_reject', 'workspace_suspend', 'workspace_reactivate', 'workspace_close'], true)) {
            $id = Helpers::postInt('workspace_id');
            $ws = Database::fetch("SELECT * FROM workspaces WHERE id = ?", [$id]);
            if ($ws === null) {
                Helpers::flash('error', 'That workspace was not found.');
                Helpers::redirect('platform.php?view=workspaces');
            }
            $map = [
                'workspace_approve' => ['active', 'rent_approved', 'Rent request approved. The workspace is now active.'],
                'workspace_reject' => ['closed', 'rent_rejected', 'Rent request rejected. The workspace is closed.'],
                'workspace_suspend' => ['suspended', 'workspace_suspended', 'Workspace suspended. Its staff cannot sign in until it is reactivated.'],
                'workspace_reactivate' => ['active', 'workspace_reactivated', 'Workspace reactivated.'],
                'workspace_close' => ['closed', 'workspace_closed', 'Workspace closed.'],
            ];
            [$status, $auditAction, $message] = $map[$action];
            if ($action === 'workspace_suspend' || $action === 'workspace_close') {
                Database::run("UPDATE users SET status = 'disabled' WHERE workspace_id = ? AND role != 'platform_owner'", [$id]);
            }
            if ($action === 'workspace_reactivate') {
                Database::run("UPDATE users SET status = 'active' WHERE workspace_id = ? AND role != 'platform_owner'", [$id]);
            }
            Database::run("UPDATE workspaces SET status = ? WHERE id = ?", [$status, $id]);
            Audit::log($uid, $id, $auditAction, 'workspaces', $id, $message . ' Workspace: ' . $ws['name']);
            Helpers::flash('ok', $message);
            Helpers::redirect('platform.php?view=workspaces');
        }

        if ($action === 'workspace_plan') {
            $id = Helpers::postInt('workspace_id');
            $plan = Helpers::post('plan', 'standard');
            $ws = Database::fetch("SELECT * FROM workspaces WHERE id = ?", [$id]);
            if ($ws === null || !in_array($plan, ['standard', 'ministry', 'premium'], true)) {
                Helpers::flash('error', 'That workspace was not found, or the plan is not valid.');
            } else {
                Database::run("UPDATE workspaces SET plan = ? WHERE id = ?", [$plan, $id]);
                Audit::log($uid, $id, 'workspace_plan', 'workspaces', $id, 'Plan changed to ' . $plan . ' for ' . $ws['name']);
                Helpers::flash('ok', 'Plan updated to ' . $plan . '.');
            }
            Helpers::redirect('platform.php?view=workspaces');
        }

        // Workspace staff administration by the Platform Owner. Account
        // administration only: these actions never touch sales, buyers
        // or revenue, and the business data lock is unchanged. Every
        // action is scoped to one workspace, refuses Platform Owner
        // accounts as targets, and is written to the audit log. The
        // Platform Owner designates the workspace admin, resets staff
        // passwords when they are forgotten, and disables or enables
        // staff accounts, the full jurisdiction Suku asked for.
        if (in_array($action, ['workspace_admin_create', 'workspace_admin_promote', 'workspace_staff_reset', 'workspace_staff_disable', 'workspace_staff_enable'], true)) {
            $wsId = Helpers::postInt('workspace_id');
            $ws = Database::fetch("SELECT * FROM workspaces WHERE id = ?", [$wsId]);
            if ($ws === null) {
                Helpers::flash('error', 'That workspace was not found.');
                Helpers::redirect('platform.php?view=workspaces');
            }
            $back = 'platform.php?view=workspace&id=' . $wsId;

            if ($action === 'workspace_admin_create') {
                $name = Helpers::post('name');
                $email = Helpers::post('email');
                $password = Helpers::post('password');
                if ($name === '' || !Helpers::validEmail($email) || strlen($password) < 8) {
                    Helpers::flash('error', 'Fill in a name, a valid email, and a temporary password of at least 8 characters.');
                } else {
                    $exists = Database::fetch("SELECT id FROM users WHERE email = ? LIMIT 1", [$email]);
                    if ($exists !== null) {
                        Helpers::flash('error', 'That email is already in use by another staff account.');
                    } else {
                        $newId = Auth::createUser($wsId, $name, $email, $password, 'super_admin');
                        Audit::log($uid, $wsId, 'workspace_admin_create', 'users', $newId, 'Workspace admin designated for ' . $ws['name'] . ': ' . $name . ' (' . $email . ').');
                        Helpers::flash('ok', 'Workspace admin created for ' . $name . '. Share the temporary password with them securely.');
                    }
                }
            }

            if ($action === 'workspace_admin_promote') {
                $targetId = Helpers::postInt('user_id');
                $target = Database::fetch("SELECT * FROM users WHERE id = ? AND workspace_id = ? AND role != 'platform_owner'", [$targetId, $wsId]);
                if ($target === null) {
                    Helpers::flash('error', 'That staff account was not found in this workspace.');
                } elseif ($target['role'] === 'super_admin') {
                    Helpers::flash('error', $target['name'] . ' is already the workspace admin.');
                } else {
                    Database::run("UPDATE users SET role = 'super_admin' WHERE id = ? AND workspace_id = ?", [$targetId, $wsId]);
                    Audit::log($uid, $wsId, 'workspace_admin_promote', 'users', $targetId, $target['name'] . ' promoted to workspace admin for ' . $ws['name'] . ' (was ' . (Auth::ROLES[$target['role']] ?? $target['role']) . ').');
                    Helpers::flash('ok', $target['name'] . ' is now the workspace admin for ' . $ws['name'] . '.');
                }
            }

            if ($action === 'workspace_staff_reset') {
                $targetId = Helpers::postInt('user_id');
                $password = Helpers::post('new_password');
                $target = Database::fetch("SELECT * FROM users WHERE id = ? AND workspace_id = ? AND role != 'platform_owner'", [$targetId, $wsId]);
                if ($target === null) {
                    Helpers::flash('error', 'That staff account was not found in this workspace.');
                } elseif (strlen($password) < 8) {
                    Helpers::flash('error', 'The new temporary password must be at least 8 characters.');
                } else {
                    Auth::resetPassword($targetId, $password);
                    Audit::log($uid, $wsId, 'staff_password_reset', 'users', $targetId, 'Password reset for ' . $target['name'] . ' (' . $target['email'] . ') in ' . $ws['name'] . ' by the Platform Owner. The old password no longer works.');
                    Helpers::flash('ok', 'Temporary password set for ' . $target['name'] . '. The old password no longer works. Share the new one with them securely.');
                }
            }

            if ($action === 'workspace_staff_disable' || $action === 'workspace_staff_enable') {
                $targetId = Helpers::postInt('user_id');
                $target = Database::fetch("SELECT * FROM users WHERE id = ? AND workspace_id = ? AND role != 'platform_owner'", [$targetId, $wsId]);
                if ($target === null) {
                    Helpers::flash('error', 'That staff account was not found in this workspace.');
                } else {
                    $status = $action === 'workspace_staff_disable' ? 'disabled' : 'active';
                    Database::run("UPDATE users SET status = ? WHERE id = ? AND workspace_id = ?", [$status, $targetId, $wsId]);
                    Audit::log($uid, $wsId, $status === 'disabled' ? 'staff_disable' : 'staff_enable', 'users', $targetId, 'Staff account ' . $status . ' by the Platform Owner: ' . $target['name'] . ' (' . $target['email'] . ') in ' . $ws['name'] . '.');
                    Helpers::flash('ok', $target['name'] . ' is now ' . $status . '.');
                }
            }

            Helpers::redirect($back);
        }

        if ($action === 'consent_request') {
            $wsId = Helpers::postInt('workspace_id');
            $ws = Database::fetch("SELECT * FROM workspaces WHERE id = ?", [$wsId]);
            if ($ws === null) {
                Helpers::flash('error', 'That workspace was not found.');
            } else {
                $open = Database::fetch(
                    "SELECT * FROM consent_requests WHERE workspace_id = ? AND scope = ? AND status = 'pending' LIMIT 1",
                    [$wsId, self::CONSENT_SCOPE]
                );
                if ($open !== null) {
                    Helpers::flash('error', 'A consent request is already waiting for this workspace.');
                } else {
                    Database::run(
                        "INSERT INTO consent_requests (workspace_id, requested_by, scope, status, created_at) VALUES (?, ?, ?, 'pending', ?)",
                        [$wsId, $uid, self::CONSENT_SCOPE, Database::now()]
                    );
                    $reqId = (int) Database::lastInsertId();
                    Audit::log($uid, $wsId, 'consent_request', 'consent_requests', $reqId, 'Consent requested to view business data for ' . $ws['name'] . '. Data stays locked until the organiser approves.');
                    Helpers::flash('ok', 'Consent request sent. The data stays locked until the organiser approves it.');
                }
            }
            Helpers::redirect('platform.php?view=consent');
        }

        if ($action === 'court_order_record') {
            $wsId = Helpers::postInt('workspace_id');
            $ref = Helpers::post('reference');
            $ws = Database::fetch("SELECT * FROM workspaces WHERE id = ?", [$wsId]);
            if ($ws === null || $ref === '') {
                Helpers::flash('error', 'Pick a workspace and enter the court order reference.');
            } else {
                $driver = Database::driver();
                if ($driver === 'sqlite') {
                    Database::run("INSERT OR REPLACE INTO settings (workspace_id, setting_key, setting_value) VALUES (?, 'court_order_ref', ?)", [$wsId, $ref]);
                } else {
                    Database::run(
                        "INSERT INTO settings (workspace_id, setting_key, setting_value) VALUES (?, 'court_order_ref', ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)",
                        [$wsId, $ref]
                    );
                }
                Audit::log($uid, $wsId, 'court_order_record', 'settings', null, 'Court order recorded for ' . $ws['name'] . ', reference ' . $ref . '. Business data unlocked under that order.');
                Helpers::flash('ok', 'Court order recorded. Business data for this workspace is now unlocked under that order.');
            }
            Helpers::redirect('platform.php?view=consent');
        }

        if ($action === 'court_order_remove') {
            $wsId = Helpers::postInt('workspace_id');
            $ws = Database::fetch("SELECT * FROM workspaces WHERE id = ?", [$wsId]);
            if ($ws === null) {
                Helpers::flash('error', 'That workspace was not found.');
            } else {
                Database::run("DELETE FROM settings WHERE workspace_id = ? AND setting_key = 'court_order_ref'", [$wsId]);
                Audit::log($uid, $wsId, 'court_order_remove', 'settings', null, 'Court order removed for ' . $ws['name'] . '. Business data is locked again unless consent is approved.');
                Helpers::flash('ok', 'Court order removed. Business data is locked again unless consent is approved.');
            }
            Helpers::redirect('platform.php?view=consent');
        }

        if ($action === 'platform_settings_save') {
            $changed = [];
            $errors = [];
            foreach (PlatformSettings::definitions() as $group) {
                foreach ($group['keys'] as $key => $def) {
                    $type = $def['type'];
                    $present = $type === 'checkbox' ? isset($_POST[$key]) : array_key_exists($key, $_POST);
                    [$ok, $value, $error] = PlatformSettings::validate($key, $type === 'checkbox' ? null : Helpers::post($key, ''), $present);
                    if (!$ok) {
                        $errors[] = $def['label'] . ': ' . $error;
                        continue;
                    }
                    $old = (string) (PlatformSettings::get($key) ?? '');
                    if ($value !== $old) {
                        PlatformSettings::set($key, $value);
                        $changed[] = $key;
                    }
                }
            }
            if ($errors !== []) {
                Helpers::flash('error', implode(' ', $errors));
            } else {
                Audit::log($uid, null, 'platform_settings_save', 'settings', null, 'Platform settings saved' . ($changed === [] ? ' (nothing changed).' : ': ' . implode(', ', $changed) . '.'));
                if (in_array('maintenance_mode', $changed, true)) {
                    PlatformSettings::notifyAlert(
                        'GIIN Tickets maintenance mode ' . (PlatformSettings::isMaintenance() ? 'switched on' : 'switched off'),
                        'Maintenance mode was ' . (PlatformSettings::isMaintenance() ? 'switched on' : 'switched off') . ' by the Platform Owner. ' . PlatformSettings::maintenanceMessage()
                    );
                }
                Helpers::flash('ok', $changed === [] ? 'Nothing changed. The settings are already as saved.' : 'Settings saved: ' . implode(', ', $changed) . '.');
            }
            Helpers::redirect('platform.php?view=settings');
        }

        if ($action === 'audit_prune') {
            $days = (int) (PlatformSettings::get('audit_retention_days') ?? 365);
            $removed = Audit::pruneOlderThan($days);
            Audit::log($uid, null, 'audit_pruned', 'audit_log', null, $removed . ' audit entries older than ' . $days . ' days were removed.');
            Helpers::flash('ok', $removed . ' audit entries older than ' . $days . ' days were removed.');
            Helpers::redirect('platform.php?view=settings');
        }

        if ($action === 'venue_setup') {
            $wsId = Helpers::postInt('workspace_id');
            $name = Helpers::post('name');
            $city = Helpers::post('city', 'Monrovia');
            $layout = Helpers::post('layout', 'skd');
            $ws = Database::fetch("SELECT * FROM workspaces WHERE id = ?", [$wsId]);
            if ($ws === null || $name === '') {
                Helpers::flash('error', 'Pick a workspace and enter a venue name.');
                Helpers::redirect('platform.php?view=venue');
            }
            Database::run(
                "INSERT INTO venues (workspace_id, name, city, capacity, layout_note, created_at) VALUES (?, ?, ?, ?, ?, ?)",
                [$wsId, $name, $city, $layout === 'skd' ? 22000 : 0, 'Working layout. Pending the official seating plan.', Database::now()]
            );
            $venueId = (int) Database::lastInsertId();
            $sections = [];
            foreach ([['VIP Stand', 'north', 1], ['Main Grandstand', 'north', 2], ['Popular Stand', 'east', 3], ['Around the Field', 'south', 4]] as $s) {
                Database::run("INSERT INTO sections (venue_id, name, side, sort) VALUES (?, ?, ?, ?)", [$venueId, $s[0], $s[1], $s[2]]);
                $sections[$s[0]] = (int) Database::lastInsertId();
            }
            $gateCount = 0;
            $seatCount = 0;
            foreach (Schema::skdGates() as $g) {
                Database::run(
                    "INSERT INTO gates (venue_id, section_id, gate_number, label, side, seat_count, rows_json) VALUES (?, ?, ?, ?, ?, ?, ?)",
                    [$venueId, $sections[$g['section']], $g['gate'], 'Gate ' . $g['gate'], $g['side'], $g['seats'], json_encode(array_keys(Schema::rowsForGate($g['seats'])))]
                );
                $gateId = (int) Database::lastInsertId();
                $gateCount++;
                if ($layout === 'skd') {
                    $batch = [];
                    foreach (Schema::rowsForGate($g['seats']) as $rowLabel => $count) {
                        for ($n = 1; $n <= $count; $n++) {
                            $batch[] = [$gateId, $sections[$g['section']], $rowLabel, $n, ($rowLabel === 'A' && $n <= 10) ? 1 : 0];
                        }
                    }
                    $seatCount += count($batch);
                    foreach (array_chunk($batch, 1000) as $chunk) {
                        $placeholders = [];
                        $params = [];
                        foreach ($chunk as $r) {
                            $placeholders[] = '(?, ?, ?, ?, ?)';
                            array_push($params, ...$r);
                        }
                        Database::run('INSERT INTO seats (gate_id, section_id, row_label, seat_number, `accessible`) VALUES ' . implode(',', $placeholders), $params);
                    }
                }
            }
            Database::run("UPDATE venues SET capacity = ? WHERE id = ?", [$layout === 'skd' ? 22000 : 0, $venueId]);
            Audit::log($uid, $wsId, 'venue_setup', 'venues', $venueId, 'Venue set up for ' . $ws['name'] . ': ' . $name . ', ' . $gateCount . ' gates, ' . $seatCount . ' seats generated.');
            Helpers::flash('ok', 'Venue set up: ' . $name . ', ' . $gateCount . ' gates' . ($layout === 'skd' ? ', ' . number_format($seatCount) . ' seats generated.' : ', no seats generated yet.'));
            Helpers::redirect('platform.php?view=venue');
        }
    }

    /** System health only: uptime, performance, errors, settings, configuration, integrations. */
    private static function healthView(array $user): string
    {
        $uptime = 'Not available on this server.';
        if (is_readable('/proc/uptime')) {
            $parts = explode(' ', (string) file_get_contents('/proc/uptime'));
            $seconds = (int) ((float) $parts[0]);
            $days = intdiv($seconds, 86400);
            $hours = intdiv($seconds % 86400, 3600);
            $minutes = intdiv($seconds % 3600, 60);
            $uptime = $days . ' days, ' . $hours . ' hours, ' . $minutes . ' minutes';
        }
        $start = microtime(true);
        Database::fetchColumn("SELECT COUNT(*) FROM workspaces");
        $queryMs = round((microtime(true) - $start) * 1000, 2);
        $workspaces = (int) Database::fetchColumn("SELECT COUNT(*) FROM workspaces");
        $users = (int) Database::fetchColumn("SELECT COUNT(*) FROM users");
        $venues = (int) Database::fetchColumn("SELECT COUNT(*) FROM venues");
        $cfg = gts_config();
        $mailMode = $cfg['mail']['mode'] ?? 'test';
        $payMode = $cfg['payments']['mode'] ?? 'test';
        $smsMode = $cfg['sms']['mode'] ?? 'test';
        $waMode = $cfg['whatsapp']['mode'] ?? 'test';
        $logDir = GTS_ROOT . '/storage/logs';
        $logs = [];
        if (is_dir($logDir)) {
            foreach (glob($logDir . '/*') as $file) {
                $logs[] = ['name' => basename($file), 'size' => filesize($file)];
            }
        }
        $out = '<h1>' . Layout::icon('home') . ' System health</h1>';
        $out .= '<p class="muted">System health only. No organiser sales, buyers or revenue appear on this page, or anywhere in this portal without consent or a court order.</p>';
        $out .= '<div class="stat-grid">'
            . '<div class="stat"><b>' . Helpers::esc($uptime) . '</b><span>Server uptime</span></div>'
            . '<div class="stat"><b>' . $queryMs . ' ms</b><span>Database test query</span></div>'
            . '<div class="stat"><b>' . number_format($workspaces) . '</b><span>Workspaces</span></div>'
            . '<div class="stat"><b>' . number_format($users) . '</b><span>Staff accounts</span></div>'
            . '<div class="stat"><b>' . number_format($venues) . '</b><span>Venues</span></div>'
            . '<div class="stat"><b>' . Helpers::esc(PHP_VERSION) . '</b><span>PHP version</span></div>'
            . '<div class="stat"><b>' . Helpers::esc(Database::driver()) . '</b><span>Database driver</span></div>'
            . '<div class="stat"><b>' . Helpers::esc(number_format((int) (disk_free_space(GTS_ROOT) / 1024 / 1024))) . ' MB</b><span>Free disk space</span></div></div>';
        $out .= '<div class="card"><h2>Configuration</h2>'
            . '<div class="kv"><span>Mail mode</span><b>' . Helpers::esc($mailMode) . '</b></div>'
            . '<div class="kv"><span>Payments mode</span><b>' . Helpers::esc($payMode) . '</b></div>'
            . '<div class="kv"><span>SMS mode</span><b>' . Helpers::esc($smsMode) . '</b></div>'
            . '<div class="kv"><span>WhatsApp mode</span><b>' . Helpers::esc($waMode) . '</b></div>'
            . '<div class="kv"><span>Seat hold</span><b>' . (int) (gts_config('hold_minutes') ?? 10) . ' minutes</b></div>'
            . '<div class="kv"><span>Currency</span><b>' . Helpers::esc((string) (gts_config('currency') ?? 'LD')) . '</b></div>'
            . '<div class="kv"><span>Base URL</span><b>' . Helpers::esc((string) (gts_config('base_url') ?? '')) . '</b></div>'
            . '<p class="muted">Secrets are never shown here. They live in config.php only.</p></div>';
        $out .= '<div class="card"><h2>Integrations</h2>'
            . '<div class="kv"><span>MTN Mobile Money</span><b>' . ($payMode === 'test' ? 'Test mode (no live credentials)' : 'Live mode') . '</b></div>'
            . '<div class="kv"><span>Orange Money</span><b>' . ($payMode === 'test' ? 'Test mode (no live credentials)' : 'Live mode') . '</b></div>'
            . '<div class="kv"><span>Mail</span><b>' . ($mailMode === 'test' ? 'Test mode (outbox)' : 'SMTP') . '</b></div>'
            . '<div class="kv"><span>SMS</span><b>' . ($smsMode === 'test' ? 'Test mode (logged)' : 'Live provider') . '</b></div>'
            . '<div class="kv"><span>WhatsApp</span><b>' . ($waMode === 'test' ? 'Test mode (logged)' : ($waMode === 'live' ? 'Live (codes by WhatsApp)' : 'Off')) . '</b></div>'
            . '<p class="muted">The system never claims a live payment works without credentials.</p></div>';
        $out .= '<div class="card"><h2>Errors and logs</h2>';
        if ($logs === []) {
            $out .= '<p class="muted">No log files in storage/logs.</p>';
        } else {
            $out .= '<div class="table-wrap"><table class="data"><thead><tr><th>Log file</th><th>Size</th></tr></thead><tbody>';
            foreach ($logs as $log) {
                $out .= '<tr><td>' . Helpers::esc($log['name']) . '</td><td>' . number_format((int) $log['size']) . ' bytes</td></tr>';
            }
            $out .= '</tbody></table></div>';
        }
        $out .= '<p class="muted">Recent errors are also in the audit log. See the Audit log card.</p></div>';
        $recent = Audit::recent(null, 10);
        $out .= '<div class="card"><h2>Latest audit entries</h2><div class="table-wrap"><table class="data"><thead><tr><th>When</th><th>Who</th><th>Action</th><th>Details</th></tr></thead><tbody>';
        foreach ($recent as $r) {
            $out .= '<tr><td>' . Helpers::esc($r['created_at']) . '</td><td>' . Helpers::esc((string) ($r['user_name'] ?? 'System')) . '</td><td>' . Helpers::esc($r['action']) . '</td><td>' . Helpers::esc((string) ($r['details'] ?? '')) . '</td></tr>';
        }
        $out .= '</tbody></table></div></div>';
        return $out;
    }

    /** Workspaces panel: create, rent requests, plan, suspend, reactivate, close. */
    private static function workspacesView(array $user): string
    {
        $workspaces = Database::fetchAll("SELECT * FROM workspaces ORDER BY status, name");
        $out = '<h1>' . Layout::icon('users') . ' Workspaces</h1>';
        $out .= '<p class="muted">Creating a workspace files a rent request. Approve it to make the workspace active, or reject it to close it. Suspend stops staff sign in until you reactivate it.</p>';
        $out .= '<div class="card"><h2>New workspace (rent request)</h2><form class="form" method="post" action="platform.php?view=workspaces">' . Helpers::csrfField()
            . '<input type="hidden" name="action" value="workspace_create">'
            . '<label for="ws-name">Workspace name</label><input id="ws-name" name="name" type="text" required maxlength="200">'
            . '<label for="ws-slug">Short name (letters, numbers and dashes)</label><input id="ws-slug" name="slug" type="text" maxlength="100">'
            . '<label for="ws-plan">Plan</label><select id="ws-plan" name="plan"><option value="standard">Standard</option><option value="ministry">Ministry</option><option value="premium">Premium</option></select>'
            . '<label for="ws-contact">Contact name</label><input id="ws-contact" name="contact_name" type="text" maxlength="200">'
            . '<label for="ws-email">Contact email</label><input id="ws-email" name="contact_email" type="email" maxlength="200">'
            . '<label for="ws-phone">Contact phone</label><input id="ws-phone" name="contact_phone" type="tel" maxlength="50">'
            . '<p><button class="btn" type="submit" data-tip="Create this workspace as a rent request">Create rent request</button></p></form></div>';
        $pending = array_filter($workspaces, function ($w) { return $w['status'] === 'pending'; });
        $out .= '<div class="card"><h2>Rent requests (' . count($pending) . ' waiting)</h2>';
        if ($pending === []) {
            $out .= '<p class="muted">No rent requests waiting.</p>';
        } else {
            foreach ($pending as $w) {
                $out .= '<div class="kv"><span>' . Helpers::esc($w['name']) . ' <span class="muted">(plan ' . Helpers::esc($w['plan']) . ', ' . Helpers::esc((string) ($w['contact_email'] ?? '')) . ')</span></span><span>'
                    . '<form method="post" action="platform.php?view=workspaces" style="display:inline">' . Helpers::csrfField()
                    . '<input type="hidden" name="action" value="workspace_approve"><input type="hidden" name="workspace_id" value="' . (int) $w['id'] . '">'
                    . '<button class="btn btn-sm" type="submit">Approve</button></form> '
                    . '<form method="post" action="platform.php?view=workspaces" style="display:inline">' . Helpers::csrfField()
                    . '<input type="hidden" name="action" value="workspace_reject"><input type="hidden" name="workspace_id" value="' . (int) $w['id'] . '">'
                    . '<button class="btn btn-ghost btn-sm" type="submit">Reject</button></form></span></div>';
            }
        }
        $out .= '</div>';
        $out .= '<div class="card"><h2>All workspaces</h2><div class="table-wrap"><table class="data"><thead><tr><th>Workspace</th><th>Plan</th><th>Status</th><th>Business data</th><th></th></tr></thead><tbody>';
        foreach ($workspaces as $w) {
            $locked = !self::canViewBusiness((int) $w['id']);
            $out .= '<tr><td>' . Helpers::esc($w['name']) . '<br><span class="muted">' . Helpers::esc($w['slug']) . '</span></td>'
                . '<td>' . Helpers::esc($w['plan']) . '</td>'
                . '<td><span class="pill ' . ($w['status'] === 'active' ? 'pill-green' : ($w['status'] === 'pending' ? '' : 'pill-red')) . '">' . Helpers::esc($w['status']) . '</span></td>'
                . '<td>' . ($locked ? '<span class="pill pill-red">Locked</span>' : '<span class="pill pill-green">Unlocked</span>') . '</td>'
                . '<td><a href="platform.php?view=workspace&amp;id=' . (int) $w['id'] . '">Open</a></td></tr>';
        }
        $out .= '</tbody></table></div></div>';
        return $out;
    }

    /** One workspace: admin details always visible, business data only when unlocked. */
    private static function workspaceDetail(array $user, int $wsId): string
    {
        $ws = Database::fetch("SELECT * FROM workspaces WHERE id = ?", [$wsId]);
        if ($ws === null) {
            return '<h1>Workspace not found</h1><p><a href="platform.php?view=workspaces">Back to workspaces</a></p>';
        }
        $unlocked = self::canViewBusiness($wsId);
        $out = '<h1>' . Layout::icon('users') . ' ' . Helpers::esc($ws['name']) . '</h1>';
        $out .= '<p><span class="pill ' . ($ws['status'] === 'active' ? 'pill-green' : 'pill-red') . '">' . Helpers::esc($ws['status']) . '</span> <span class="pill">Plan: ' . Helpers::esc($ws['plan']) . '</span> '
            . ($unlocked ? '<span class="pill pill-green">Business data: unlocked</span>' : '<span class="pill pill-red">Business data: locked</span>') . '</p>';
        $out .= '<p class="muted">' . Helpers::esc(self::lockState($wsId)) . '</p>';
        $out .= '<div class="card"><h2>Workspace details</h2>'
            . '<div class="kv"><span>Short name</span><b>' . Helpers::esc($ws['slug']) . '</b></div>'
            . '<div class="kv"><span>Contact</span><b>' . Helpers::esc((string) ($ws['contact_name'] ?? '')) . '</b></div>'
            . '<div class="kv"><span>Contact email</span><b>' . Helpers::esc((string) ($ws['contact_email'] ?? '')) . '</b></div>'
            . '<div class="kv"><span>Contact phone</span><b>' . Helpers::esc((string) ($ws['contact_phone'] ?? '')) . '</b></div>'
            . '<div class="kv"><span>Created</span><b>' . Helpers::esc($ws['created_at']) . '</b></div></div>';
        $out .= '<div class="card"><h2>Plan and status</h2><form class="form" method="post" action="platform.php?view=workspace&amp;id=' . $wsId . '">' . Helpers::csrfField()
            . '<input type="hidden" name="action" value="workspace_plan"><input type="hidden" name="workspace_id" value="' . $wsId . '">'
            . '<label for="pl-plan">Plan</label><select id="pl-plan" name="plan">'
            . '<option value="standard"' . ($ws['plan'] === 'standard' ? ' selected' : '') . '>Standard</option>'
            . '<option value="ministry"' . ($ws['plan'] === 'ministry' ? ' selected' : '') . '>Ministry</option>'
            . '<option value="premium"' . ($ws['plan'] === 'premium' ? ' selected' : '') . '>Premium</option></select>'
            . '<p><button class="btn btn-sm" type="submit">Save plan</button></p></form>'
            . '<p><form method="post" action="platform.php?view=workspaces" style="display:inline">' . Helpers::csrfField()
            . '<input type="hidden" name="action" value="' . ($ws['status'] === 'suspended' ? 'workspace_reactivate' : 'workspace_suspend') . '"><input type="hidden" name="workspace_id" value="' . $wsId . '">'
            . '<button class="btn btn-sm" type="submit">' . ($ws['status'] === 'suspended' ? 'Reactivate' : 'Suspend') . '</button></form> '
            . '<form method="post" action="platform.php?view=workspaces" style="display:inline">' . Helpers::csrfField()
            . '<input type="hidden" name="action" value="workspace_close"><input type="hidden" name="workspace_id" value="' . $wsId . '">'
            . '<button class="btn btn-red btn-sm" type="submit" data-tip="Close this workspace">Close workspace</button></form></p></div>';
        // Staff administration by the Platform Owner. This is account
        // administration, not business data, so it is shown whether the
        // business data lock is open or closed. It lists names, emails,
        // roles and statuses only, never sales, buyers or revenue.
        $staff = Database::fetchAll("SELECT id, name, email, role, status, last_login_at FROM users WHERE workspace_id = ? AND role != 'platform_owner' ORDER BY role, name", [$wsId]);
        $admins = array_values(array_filter($staff, function ($s) { return $s['role'] === 'super_admin'; }));
        $promotable = array_values(array_filter($staff, function ($s) { return $s['role'] !== 'super_admin'; }));
        $out .= '<div class="card"><h2>Staff administration</h2>'
            . '<p class="muted">Designate the workspace admin, reset a forgotten password, or disable and enable staff accounts. Account administration only: no sales, buyer or revenue data appears here.</p>';
        if ($admins === []) {
            $out .= '<p><b>Workspace admin:</b> none designated yet.</p>';
        } else {
            foreach ($admins as $a) {
                $out .= '<p><b>Workspace admin:</b> ' . Helpers::esc($a['name']) . ' (' . Helpers::esc($a['email']) . ') <span class="pill">' . Helpers::esc($a['status']) . '</span></p>';
            }
        }
        $out .= '<h3>Designate a new workspace admin</h3><form class="form" method="post" action="platform.php?view=workspace&amp;id=' . $wsId . '">' . Helpers::csrfField()
            . '<input type="hidden" name="action" value="workspace_admin_create"><input type="hidden" name="workspace_id" value="' . $wsId . '">'
            . '<label for="na-name">Name</label><input id="na-name" name="name" type="text" required maxlength="200">'
            . '<label for="na-email">Email</label><input id="na-email" name="email" type="email" required maxlength="200">'
            . '<label for="na-password">Temporary password</label><input id="na-password" name="password" type="text" required minlength="8" maxlength="100" data-tip="At least 8 characters. Share it with them securely.">'
            . '<p><button class="btn btn-sm" type="submit">Create workspace admin</button></p></form>';
        if ($promotable === []) {
            $out .= '<p class="muted">No other staff to promote to admin.</p>';
        } else {
            $out .= '<h3>Or promote existing staff to admin</h3><form class="form" method="post" action="platform.php?view=workspace&amp;id=' . $wsId . '">' . Helpers::csrfField()
                . '<input type="hidden" name="action" value="workspace_admin_promote"><input type="hidden" name="workspace_id" value="' . $wsId . '">'
                . '<label for="pr-user">Staff member</label><select id="pr-user" name="user_id">';
            foreach ($promotable as $s) {
                $out .= '<option value="' . (int) $s['id'] . '">' . Helpers::esc($s['name']) . ' (' . Helpers::esc(Auth::ROLES[$s['role']] ?? $s['role']) . ')</option>';
            }
            $out .= '</select><p><button class="btn btn-sm" type="submit">Promote to workspace admin</button></p></form>';
        }
        $out .= '<h3>Staff accounts (' . count($staff) . ')</h3>';
        if ($staff === []) {
            $out .= '<p class="muted">No staff accounts in this workspace yet.</p>';
        } else {
            $out .= '<div class="table-wrap"><table class="data"><thead><tr><th>Name</th><th>Email</th><th>Role</th><th>Status</th><th>Last sign in</th><th>Password</th><th></th></tr></thead><tbody>';
            foreach ($staff as $s) {
                $out .= '<tr><td>' . Helpers::esc($s['name']) . '</td><td>' . Helpers::esc($s['email']) . '</td><td>' . Helpers::esc(Auth::ROLES[$s['role']] ?? $s['role']) . '</td><td>' . Helpers::esc($s['status']) . '</td><td>' . Helpers::esc((string) ($s['last_login_at'] ?? '')) . '</td>'
                    . '<td><form method="post" action="platform.php?view=workspace&amp;id=' . $wsId . '" style="display:inline">' . Helpers::csrfField()
                    . '<input type="hidden" name="action" value="workspace_staff_reset"><input type="hidden" name="workspace_id" value="' . $wsId . '"><input type="hidden" name="user_id" value="' . (int) $s['id'] . '">'
                    . '<input type="text" name="new_password" required minlength="8" maxlength="100" placeholder="New temporary password" style="width:11em"> '
                    . '<button class="btn btn-sm" type="submit">Reset password</button></form></td>'
                    . '<td><form method="post" action="platform.php?view=workspace&amp;id=' . $wsId . '" style="display:inline">' . Helpers::csrfField()
                    . '<input type="hidden" name="action" value="' . ($s['status'] === 'disabled' ? 'workspace_staff_enable' : 'workspace_staff_disable') . '"><input type="hidden" name="workspace_id" value="' . $wsId . '"><input type="hidden" name="user_id" value="' . (int) $s['id'] . '">'
                    . '<button class="btn btn-ghost btn-sm" type="submit">' . ($s['status'] === 'disabled' ? 'Enable' : 'Disable') . '</button></form></td></tr>';
            }
            $out .= '</tbody></table></div>';
        }
        $out .= '</div>';
        if (!$unlocked) {
            $notice = (string) (PlatformSettings::get('locked_data_notice') ?? '');
            if (trim($notice) === '') {
                $notice = 'Ticket counts, buyers, amounts and revenue for this workspace are locked. The Platform Owner cannot see them until the organiser approves a consent request, or a court order is recorded with a reference.';
            }
            $out .= '<div class="card"><h2>Business data: locked</h2>'
                . '<p>' . Helpers::esc($notice) . '</p>'
                . '<p><a class="btn" href="platform.php?view=consent">Go to consent requests</a></p></div>';
            return $out;
        }
        $totals = Analytics::totals($wsId);
        $out .= '<div class="card"><h2>Business data: unlocked</h2><p class="muted">' . Helpers::esc(self::lockState($wsId)) . '</p>'
            . '<div class="stat-grid">'
            . '<div class="stat"><b>' . number_format($totals['tickets']) . '</b><span>Tickets sold</span></div>'
            . '<div class="stat"><b>' . Helpers::money((float) $totals['revenue']) . '</b><span>Revenue</span></div>'
            . '<div class="stat"><b>' . number_format($totals['entries']) . '</b><span>Entries</span></div>'
            . '<div class="stat"><b>' . number_format($totals['games']) . '</b><span>Published games</span></div></div></div>';
        return $out;
    }

    /** Consent requests and court orders. */
    private static function consentView(array $user): string
    {
        $workspaces = Database::fetchAll("SELECT * FROM workspaces ORDER BY name");
        $requests = Database::fetchAll(
            "SELECT c.*, w.name AS workspace_name FROM consent_requests c JOIN workspaces w ON w.id = c.workspace_id ORDER BY c.id DESC LIMIT 50"
        );
        $out = '<h1>' . Layout::icon('shield') . ' Consent and court orders</h1>';
        $out .= '<p class="muted">Business data for a workspace stays locked until the organiser approves a consent request, or a court order is recorded with a reference. Asking does not unlock anything. The organiser answers in the staff portal, under Settings.</p>';
        $out .= '<div class="card"><h2>Request consent</h2><form class="form" method="post" action="platform.php?view=consent">' . Helpers::csrfField()
            . '<input type="hidden" name="action" value="consent_request">'
            . '<label for="cs-ws">Workspace</label><select id="cs-ws" name="workspace_id">';
        foreach ($workspaces as $w) {
            $out .= '<option value="' . (int) $w['id'] . '">' . Helpers::esc($w['name']) . ' (' . Helpers::esc(self::lockState((int) $w['id'])) . ')</option>';
        }
        $out .= '</select><p><button class="btn" type="submit" data-tip="Ask the organiser for consent to view business data">Request consent to view business data</button></p></form></div>';
        $out .= '<div class="card"><h2>Record a court order</h2><form class="form" method="post" action="platform.php?view=consent">' . Helpers::csrfField()
            . '<input type="hidden" name="action" value="court_order_record">'
            . '<label for="co-ws">Workspace</label><select id="co-ws" name="workspace_id">';
        foreach ($workspaces as $w) {
            $out .= '<option value="' . (int) $w['id'] . '">' . Helpers::esc($w['name']) . '</option>';
        }
        $out .= '</select><label for="co-ref">Court order reference</label><input id="co-ref" name="reference" type="text" required maxlength="200" placeholder="For example: CV-2026-0142">'
            . '<p><button class="btn" type="submit">Record court order</button></p></form></div>';
        $out .= '<div class="card"><h2>Consent requests</h2>';
        if ($requests === []) {
            $out .= '<p class="muted">No consent requests yet.</p>';
        } else {
            $out .= '<div class="table-wrap"><table class="data"><thead><tr><th>Workspace</th><th>Scope</th><th>Status</th><th>Asked</th><th>Decided</th></tr></thead><tbody>';
            foreach ($requests as $r) {
                $out .= '<tr><td>' . Helpers::esc($r['workspace_name']) . '</td><td>' . Helpers::esc($r['scope']) . '</td><td>' . Helpers::esc($r['status']) . '</td><td>' . Helpers::esc($r['created_at']) . '</td><td>' . Helpers::esc((string) ($r['decided_at'] ?? '')) . '</td></tr>';
            }
            $out .= '</tbody></table></div>';
        }
        $out .= '</div>';
        $out .= '<div class="card"><h2>Court orders on record</h2>';
        $orders = Database::fetchAll(
            "SELECT s.*, w.name AS workspace_name FROM settings s JOIN workspaces w ON w.id = s.workspace_id WHERE s.setting_key = 'court_order_ref' ORDER BY w.name"
        );
        if ($orders === []) {
            $out .= '<p class="muted">No court order recorded.</p>';
        } else {
            foreach ($orders as $o) {
                $out .= '<div class="kv"><span>' . Helpers::esc($o['workspace_name']) . '</span><b>' . Helpers::esc((string) $o['setting_value']) . '</b> '
                    . '<form method="post" action="platform.php?view=consent" style="display:inline">' . Helpers::csrfField()
                    . '<input type="hidden" name="action" value="court_order_remove"><input type="hidden" name="workspace_id" value="' . (int) $o['workspace_id'] . '">'
                    . '<button class="btn btn-ghost btn-sm" type="submit">Remove</button></form></div>';
            }
        }
        $out .= '</div>';
        return $out;
    }

    /** Venue setup for an organiser. */
    private static function venueView(array $user): string
    {
        $workspaces = Database::fetchAll("SELECT * FROM workspaces WHERE status = 'active' ORDER BY name");
        $venues = Database::fetchAll(
            "SELECT v.*, w.name AS workspace_name FROM venues v JOIN workspaces w ON w.id = v.workspace_id ORDER BY w.name, v.name"
        );
        $out = '<h1>' . Layout::icon('venue') . ' Venue setup</h1>';
        $out .= '<p class="muted">Set up a venue for an organiser. The SKD layout creates 19 gates and 22,000 seats in rows A to H, labelled as the working layout pending the official seating plan. The empty layout creates the gates with seat counts but no seat rows yet.</p>';
        $out .= '<div class="card"><h2>New venue for an organiser</h2><form class="form" method="post" action="platform.php?view=venue">' . Helpers::csrfField()
            . '<input type="hidden" name="action" value="venue_setup">'
            . '<label for="pv-ws">Workspace</label><select id="pv-ws" name="workspace_id">';
        foreach ($workspaces as $w) {
            $out .= '<option value="' . (int) $w['id'] . '">' . Helpers::esc($w['name']) . '</option>';
        }
        $out .= '</select><label for="pv-name">Venue name</label><input id="pv-name" name="name" type="text" required maxlength="200" value="SKD Sports Complex">'
            . '<label for="pv-city">City</label><input id="pv-city" name="city" type="text" maxlength="100" value="Paynesville, Monrovia">'
            . '<label for="pv-layout">Layout</label><select id="pv-layout" name="layout"><option value="skd">SKD working layout (19 gates, 22,000 seats)</option><option value="empty">Gates only, no seats yet</option></select>'
            . '<p><button class="btn" type="submit" data-tip="Create this venue with its gates">Set up venue</button></p></form></div>';
        $out .= '<div class="card"><h2>Venues</h2>';
        if ($venues === []) {
            $out .= '<p class="muted">No venues yet.</p>';
        } else {
            $out .= '<div class="table-wrap"><table class="data"><thead><tr><th>Venue</th><th>Workspace</th><th>City</th><th>Capacity</th></tr></thead><tbody>';
            foreach ($venues as $v) {
                $out .= '<tr><td>' . Helpers::esc($v['name']) . '</td><td>' . Helpers::esc($v['workspace_name']) . '</td><td>' . Helpers::esc($v['city']) . '</td><td>' . number_format((int) $v['capacity']) . '</td></tr>';
            }
            $out .= '</tbody></table></div>';
        }
        $out .= '</div>';
        return $out;
    }

    /**
     * Platform Settings: every system-wide setting, grouped and clean.
     * Short labels, icons, detail one tap away. No workspace sales,
     * buyer information or revenue is shown anywhere on this page.
     */
    private static function settingsView(array $user): string
    {
        $out = '<h1>' . Layout::icon('settings') . ' Platform settings</h1>';
        $out .= '<p class="muted">System-wide settings for the whole platform. Settings saved here are written to the audit log. Nothing on this page shows a workspace sales, buyer information or revenue.</p>';
        $out .= '<form class="form" method="post" action="platform.php">' . Helpers::csrfField()
            . '<input type="hidden" name="action" value="platform_settings_save">';
        foreach (PlatformSettings::definitions() as $group) {
            $out .= '<div class="card"><h2>' . Layout::icon($group['icon']) . ' ' . Helpers::esc($group['title']) . '</h2>'
                . '<p class="muted">' . Helpers::esc($group['about']) . '</p>';
            foreach ($group['keys'] as $key => $def) {
                $current = (string) (PlatformSettings::get($key) ?? '');
                $out .= self::settingField($key, $def, $current);
            }
            $out .= '</div>';
        }
        $out .= '<p><button class="btn btn-block" type="submit" data-tip="Save every setting on this page">Save settings</button></p></form>';
        // Audit log retention: prune older entries from here, on purpose.
        $retention = (int) (PlatformSettings::get('audit_retention_days') ?? 365);
        $out .= '<div class="card"><h2>' . Layout::icon('list') . ' Audit log retention</h2>'
            . '<p class="muted">Audit entries older than ' . $retention . ' days can be removed. This does not remove the audit of the removal itself, which is written after the prune.</p>'
            . '<form class="form" method="post" action="platform.php">' . Helpers::csrfField()
            . '<input type="hidden" name="action" value="audit_prune">'
            . '<p><button class="btn" type="submit" data-tip="Remove audit entries older than the retention setting">Remove entries older than ' . $retention . ' days</button></p></form></div>';
        // Current state, one glance.
        $out .= '<div class="card"><h2>' . Layout::icon('home') . ' As it stands now</h2><ul>'
            . '<li>Platform name: <b>' . Helpers::esc(PlatformSettings::platformName()) . '</b></li>'
            . '<li>Default theme: <b>' . Helpers::esc(PlatformSettings::themeDefault()) . '</b> (light is primary, dark is secondary)</li>'
            . '<li>Maintenance mode: <b>' . (PlatformSettings::isMaintenance() ? 'ON, ticket sales are paused' : 'off, ticket sales are open') . '</b></li>'
            . '<li>Workspaces: <b>' . (int) Database::fetchColumn("SELECT COUNT(*) FROM workspaces WHERE status <> 'closed'") . '</b> of a limit of <b>' . (int) (PlatformSettings::get('max_workspaces') ?? 0) . '</b> (0 means no limit)</li>'
            . '<li>Consent grants last: <b>' . (int) (PlatformSettings::get('consent_valid_days') ?? 0) . ' days</b> (0 means never expires)</li>'
            . '</ul></div>';
        return $out;
    }

    /**
     * One setting field. Checkbox fields render as a tick box; the rest
     * render as a text field, a drop down or a short text area.
     */
    private static function settingField(string $key, array $def, string $current): string
    {
        $label = Helpers::esc($def['label']);
        $hint = Helpers::esc($def['hint']);
        $tip = ' data-tip="' . Helpers::esc($def['hint']) . '"';
        $type = $def['type'];
        if ($type === 'checkbox') {
            $checked = $current === '1' ? ' checked' : '';
            return '<label' . $tip . '><input type="checkbox" name="' . Helpers::esc($key) . '" value="1"' . $checked . '> ' . $label . '</label>'
                . '<p class="muted">' . $hint . '</p>';
        }
        $field = '';
        if ($type === 'select') {
            $field = '<select id="' . Helpers::esc($key) . '" name="' . Helpers::esc($key) . '">';
            foreach ($def['options'] as $value => $text) {
                $selected = $current === (string) $value ? ' selected' : '';
                $field .= '<option value="' . Helpers::esc((string) $value) . '"' . $selected . '>' . Helpers::esc($text) . '</option>';
            }
            $field .= '</select>';
        } elseif ($type === 'textarea') {
            $field = '<textarea id="' . Helpers::esc($key) . '" name="' . Helpers::esc($key) . '" rows="3">' . Helpers::esc($current) . '</textarea>';
        } else {
            $field = '<input id="' . Helpers::esc($key) . '" name="' . Helpers::esc($key) . '" type="text" value="' . Helpers::esc($current) . '">';
        }
        return '<label for="' . Helpers::esc($key) . '"' . $tip . '>' . $label . '</label>' . $field
            . '<p class="muted">' . $hint . '</p>';
    }

    /** Platform audit log: all workspaces. */
    private static function auditView(array $user): string
    {
        $rows = Audit::recent(null, 100);
        $out = '<h1>' . Layout::icon('list') . ' Audit log</h1>';
        $out .= '<p class="muted">Every staff and platform sign in and every change is recorded here, across all workspaces. The newest 100 entries are shown.</p>';
        $out .= '<div class="card"><div class="table-wrap"><table class="data"><thead><tr><th>When</th><th>Who</th><th>Action</th><th>Details</th><th>IP</th></tr></thead><tbody>';
        foreach ($rows as $r) {
            $out .= '<tr><td>' . Helpers::esc($r['created_at']) . '</td><td>' . Helpers::esc((string) ($r['user_name'] ?? 'System')) . '</td><td>' . Helpers::esc($r['action']) . '</td><td>' . Helpers::esc((string) ($r['details'] ?? '')) . '</td><td>' . Helpers::esc((string) ($r['ip'] ?? '')) . '</td></tr>';
        }
        $out .= '</tbody></table></div></div>';
        return $out;
    }
}
