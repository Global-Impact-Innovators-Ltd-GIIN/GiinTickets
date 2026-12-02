<?php
// GIIN Ticketing System - staff sign in, the entry point for organizers
// and gate verifiers. Separate from the buyer hub (public/index.php):
// buyers never come here, they just buy. The person picks who they are
// first (Organizer or Gate Verifier), then enters the email and password
// the admin gave them, and the page takes them to their own portal:
// staff.php or gate.php. A role that does not match the account is
// refused, so a gate verifier cannot open the staff portal and an
// organizer cannot open the gate page. The Platform Owner never signs
// in here: that door is console.php, the console entry point. The admin
// sets up organizers, gate verifiers and the other staff accounts in
// the staff portal, and hands each person their credentials. Every sign
// in and every refused pick is written to the audit log.
// No em dashes or en dashes in this file.

declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

use GTS\Lib\Audit;
use GTS\Lib\Auth;
use GTS\Lib\Database;
use GTS\Lib\Helpers;
use GTS\Lib\Layout;

$workspace = Database::fetch(
    "SELECT * FROM workspaces WHERE slug = 'ministry-youth-sports' LIMIT 1"
);

// --- Sign out -------------------------------------------------------------
if (Helpers::isPost() && Helpers::post('form') === 'logout') {
    Helpers::requireCsrf();
    $u = Auth::user();
    if ($u !== null) {
        Audit::log((int) $u['id'], $u['workspace_id'] === null ? null : (int) $u['workspace_id'], 'staff_logout', 'users', (int) $u['id'], 'Staff sign out: ' . $u['role']);
    }
    Auth::logout();
    Helpers::redirect('staff-signin.php');
}

// --- Sign in --------------------------------------------------------------
// Pick who you are first, then the credentials. The pick is checked
// against the account with Auth::portalForRole(); a mismatch signs the
// person straight back out and says so.
if (Helpers::isPost() && Helpers::post('form') === 'signin') {
    Helpers::requireCsrf();
    $picked = Helpers::post('role');
    if (!isset(Auth::SIGNIN_ROLES[$picked])) {
        Helpers::flash('error', 'Pick who you are first, then enter your email and password.');
        Helpers::redirect('staff-signin.php');
    }
    $user = Auth::attempt(Helpers::post('email'), Helpers::post('password'));
    if ($user === null) {
        Audit::log(null, null, 'staff_login_failed', 'users', null, 'Failed staff sign in for ' . Helpers::post('email'));
        Helpers::flash('error', 'Email or password is not correct. Please try again.');
        Helpers::redirect('staff-signin.php');
    }
    $target = Auth::portalForRole($picked, $user);
    if ($target === null) {
        Auth::logout();
        Helpers::flash('error', 'That account is not a ' . Auth::SIGNIN_ROLES[$picked] . ' account. Pick the role that matches your account and try again.');
        Helpers::redirect('staff-signin.php');
    }
    Helpers::redirect($target);
}

// --- Page -----------------------------------------------------------------
$body = Layout::flashes();
$user = Auth::user();

if ($user !== null) {
    $role = $user['role'];
    $portal = null;
    if (in_array($role, Auth::ORGANIZER_ROLES, true)) {
        $portal = 'staff.php';
    } elseif ($role === 'gate_verifier') {
        $portal = 'gate.php';
    }
    $body .= '<h1>Staff sign in</h1>'
        . '<p>Signed in as <strong>' . Helpers::esc($user['name']) . '</strong> (' . Helpers::esc(Auth::ROLES[$role] ?? $role) . ').</p>';
    if ($role === 'platform_owner') {
        $body .= '<p class="muted">The Platform Owner does not sign in here. Use the console sign in page, the console entry point.</p>';
    }
    if ($portal !== null) {
        $body .= '<p><a href="' . $portal . '"><button type="button" data-tip="Open your portal">Open your portal</button></a></p>';
    }
    $body .= '<form method="post" action="staff-signin.php">'
        . Helpers::csrfField()
        . '<input type="hidden" name="form" value="logout">'
        . '<button type="submit" data-tip="Sign out of this staff account">Sign out</button>'
        . '</form>';
    echo Layout::page('Staff sign in', $workspace, $body);
    exit;
}

$body .= '<h1>' . Layout::icon('shield') . ' Staff sign in</h1>'
    . '<p class="muted">Pick who you are first, then enter the email and password the admin gave you. You go straight to your own portal. Buyers do not sign in here, they just buy. The Platform Owner signs in at the console entry point, not here.</p>'
    . '<div class="card"><form class="form" method="post" action="staff-signin.php">' . Helpers::csrfField()
    . '<input type="hidden" name="form" value="signin">'
    . '<p><strong>Who are you?</strong></p>'
    . '<label><input type="radio" name="role" value="organizer" required> Organizer</label><br>'
    . '<p class="muted">Ministry Super Admin, Ticket Monitor, Finance Monitor and Seat Monitor. Opens the organizer portal: tickets, money, seats and staff.</p>'
    . '<label><input type="radio" name="role" value="gate_verifier" required> Gate Verifier</label><br>'
    . '<p class="muted">The people scanning tickets at the gates. Opens the gate page: scan tickets and see the live counts.</p>'
    . '<label for="email">Email</label><input id="email" name="email" type="email" required autocomplete="username" maxlength="200">'
    . '<label for="password">Password</label><input id="password" name="password" type="password" required autocomplete="current-password">'
    . '<p><button class="btn btn-block" type="submit" data-tip="Sign in and open your portal">Sign in</button></p></form></div>'
    . '<p class="muted">Every sign in is written to the audit log. If you cannot sign in, ask the admin who gave you your credentials to check your account.</p>';

echo Layout::page('Staff sign in', $workspace, $body);
