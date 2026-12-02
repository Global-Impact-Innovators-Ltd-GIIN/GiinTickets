<?php
// GIIN Ticketing System - console sign in, the Platform Owner entry
// point. In production this is reached at console.gts.giin.co.rw,
// a subdomain pointing at the same document root as gts.giin.co.rw,
// so this file is the door and platform.php is the portal behind it.
// Only the Platform Owner (Super Super Admin, GIIN) signs in here,
// and a sign in here leads only to platform.php. Organizers and gate
// verifiers are refused at this door: they sign in at the staff sign
// in page. Fans never come here: they buy tickets at the buyer hub
// (public/index.php), which carries no staff or console link. Every
// sign in, every refused attempt and every sign out is written to the
// audit log. The entry point address is given only to the Platform
// Owner, it is never linked from the buyer hub or the staff door.
// No em dashes or en dashes in this file.

declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

use GTS\Lib\Audit;
use GTS\Lib\Auth;
use GTS\Lib\Helpers;
use GTS\Pages\Platform;

// --- Sign in: Platform Owner only -----------------------------------------
// The sign in form posts here from Platform::signinPage(). A failed
// attempt and a wrong role are both refused and logged, and the person
// is signed straight back out on a wrong role, so an organizer or gate
// verifier account can never open the platform portal through this door.
if (Helpers::isPost() && Helpers::post('action') === 'login') {
    Helpers::requireCsrf();
    $email = Helpers::post('email');
    $password = Helpers::post('password');
    $user = Auth::attempt($email, $password);
    if ($user === null) {
        Audit::log(null, null, 'platform_login_failed', 'users', null, 'Failed console sign in for ' . $email);
        Helpers::flash('error', 'Email or password is not correct. Please try again.');
        Helpers::redirect('console.php');
    }
    if ($user['role'] !== 'platform_owner') {
        Auth::logout();
        Audit::log((int) $user['id'], null, 'platform_login_refused', 'users', (int) $user['id'], 'Console sign in refused for a ' . $user['role'] . ' account.');
        Helpers::flash('error', 'This door is for the Platform Owner only. Organizers and gate verifiers sign in at the staff sign in page.');
        Helpers::redirect('console.php');
    }
    Helpers::redirect('platform.php');
}

// --- Page -----------------------------------------------------------------
$user = Auth::user();
if ($user !== null) {
    if ($user['role'] === 'platform_owner') {
        Helpers::redirect('platform.php');
    }
    Auth::logout();
    Helpers::flash('error', 'You are signed in as a staff account. The console door is for the Platform Owner only.');
    Helpers::redirect('console.php');
}

echo Platform::signinPage('console.php');
