<?php
// GIIN Ticketing System - CLI installer.
// Creates the schema with Schema::install(), seeds with Seed::run(), and
// creates the platform owner account from --email and --password.
// Usage:
//   php tools/install.php --email=owner@giin.co.rw --password='...' [--name='...'] [--demo] [--force]
// --demo also seeds the test staff accounts (local testing only, never
// live). --force drops the existing tables first and reinstalls.
// CLI only. A web request is refused unless a one time token from config
// (install_token) is supplied, and even then the email and password must
// come by POST, never in the URL.
// No em dashes or en dashes in this file.

declare(strict_types=1);

$isCli = php_sapi_name() === 'cli';

try {
    require __DIR__ . '/../src/bootstrap.php';
} catch (\Throwable $e) {
    fwrite(STDERR, 'FAIL: Could not load the system: ' . $e->getMessage() . "\n");
    exit(1);
}

use GTS\Lib\Auth;
use GTS\Lib\Database;
use GTS\Lib\Helpers;
use GTS\Lib\Schema;
use GTS\Lib\Seed;

if (!$isCli) {
    $token = (string) (gts_config('install_token') ?? '');
    $given = (string) ($_GET['token'] ?? '');
    if ($token === '' || !hash_equals($token, $given)) {
        http_response_code(403);
        exit('The installer runs from the command line only.');
    }
}

function gts_install_fail(string $message): void
{
    fwrite(STDERR, 'FAIL: ' . $message . "\n");
    exit(1);
}

function gts_install_line(string $message): void
{
    echo $message . "\n";
}

if ($isCli) {
    $opts = getopt('', ['email:', 'password:', 'name::', 'demo', 'force', 'help']);
    if (isset($opts['help'])) {
        echo "Usage: php tools/install.php --email=OWNER_EMAIL --password=PASSWORD [--name=NAME] [--demo] [--force]\n";
        exit(0);
    }
    $email = (string) ($opts['email'] ?? '');
    $password = (string) ($opts['password'] ?? '');
    $name = (string) ($opts['name'] ?? 'GIIN Platform Owner');
    $demo = isset($opts['demo']);
    $force = isset($opts['force']);
} else {
    $email = (string) ($_POST['email'] ?? '');
    $password = (string) ($_POST['password'] ?? '');
    $name = (string) ($_POST['name'] ?? 'GIIN Platform Owner');
    $demo = false;
    $force = false;
}

if ($email === '' || !Helpers::validEmail($email)) {
    gts_install_fail('Give a valid platform owner email with --email.');
}
if (strlen($password) < 8) {
    gts_install_fail('Give a platform owner password of at least 8 characters with --password.');
}
if ($demo) {
    gts_install_line('Demo mode: test staff accounts will be seeded. Do not use --demo on a live install.');
}

try {
    $pdo = Database::pdo();
    $driver = Database::driver();
} catch (\Throwable $e) {
    gts_install_fail('Database is not reachable: ' . $e->getMessage());
}
gts_install_line('Database driver: ' . $driver);

// Refuse to install over existing data unless --force was given.
$existing = 0;
try {
    $existing = (int) Database::fetchColumn("SELECT COUNT(*) FROM workspaces");
} catch (\Throwable $e) {
    $existing = 0; // Table does not exist yet, which is fine.
}
if ($existing > 0 && !$force) {
    gts_install_fail('The database already has ' . $existing . ' workspace(s). Run again with --force to drop the tables and reinstall, or use the existing install.');
}
if ($existing > 0 && $force) {
    gts_install_line('Force mode: dropping existing tables.');
    foreach (array_keys(Schema::tables()) as $table) {
        $pdo->exec('DROP TABLE IF EXISTS ' . ($driver === 'mysql' ? '`' . $table . '`' : '"' . $table . '"'));
    }
}

try {
    Schema::install($pdo, $driver);
    gts_install_line('Schema created: ' . count(Schema::tables()) . ' tables.');
} catch (\Throwable $e) {
    gts_install_fail('Schema install failed: ' . $e->getMessage());
}

try {
    $seed = Seed::run($pdo, $driver, $demo);
    gts_install_line('Seed data created: Ministry workspace id ' . $seed['ministry_workspace_id']
        . ', venue id ' . $seed['venue_id'] . ', ' . $seed['seats'] . ' seats across '
        . count($seed['gates']) . ' gates, ' . count($seed['leagues']) . ' leagues.');
} catch (\Throwable $e) {
    gts_install_fail('Seed failed: ' . $e->getMessage());
}

try {
    $existingUser = Database::fetch("SELECT id FROM users WHERE email = ? LIMIT 1", [$email]);
    if ($existingUser !== null) {
        gts_install_line('Platform owner ' . $email . ' already exists (user id ' . (int) $existingUser['id'] . '). Password left unchanged.');
    } else {
        $userId = Auth::createUser(null, $name, $email, $password, 'platform_owner');
        gts_install_line('Platform owner created: ' . $email . ' (user id ' . $userId . ').');
    }
} catch (\Throwable $e) {
    gts_install_fail('Could not create the platform owner account: ' . $e->getMessage());
}

// Manifest signing keypair (Ed25519). The private key signs the offline
// manifest on the server and never leaves it; the public key verifies it.
// Generated once and written into config/config.php when empty. If the
// config file cannot be written, the keys are printed instead and must
// be pasted into config.php by hand.
try {
    $priv = (string) (gts_config('manifest_private_key') ?? '');
    $pub = (string) (gts_config('manifest_public_key') ?? '');
    if ($priv === '' || $pub === '') {
        if (!function_exists('sodium_crypto_sign_keypair')) {
            gts_install_fail('Sodium is not available in this PHP. The manifest cannot be signed without it.');
        }
        $keypair = sodium_crypto_sign_keypair();
        $priv = base64_encode(sodium_crypto_sign_secretkey($keypair));
        $pub = base64_encode(sodium_crypto_sign_publickey($keypair));
        $configPath = __DIR__ . '/../config/config.php';
        $configText = is_file($configPath) ? (string) file_get_contents($configPath) : '';
        $written = false;
        if ($configText !== '' && str_contains($configText, "'manifest_private_key' => ''") && str_contains($configText, "'manifest_public_key' => ''")) {
            $configText = str_replace("'manifest_private_key' => ''", "'manifest_private_key' => '" . $priv . "'", $configText);
            $configText = str_replace("'manifest_public_key' => ''", "'manifest_public_key' => '" . $pub . "'", $configText);
            $written = file_put_contents($configPath, $configText) !== false;
        }
        if ($written) {
            gts_install_line('Manifest signing keypair generated and saved in config/config.php.');
        } else {
            gts_install_line('Manifest signing keypair generated. Paste these two lines into config/config.php:');
            gts_install_line("  'manifest_private_key' => '" . $priv . "',");
            gts_install_line("  'manifest_public_key' => '" . $pub . "',");
        }
    } else {
        gts_install_line('Manifest signing keypair already configured.');
    }
} catch (\Throwable $e) {
    gts_install_fail('Could not generate the manifest signing keypair: ' . $e->getMessage());
}

gts_install_line('Install complete. Next: run php tools/check.php, then start the server with php -S localhost:8000 -t public');
exit(0);
