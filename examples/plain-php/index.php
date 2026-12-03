<?php
/**
 * Minimal plain-PHP example: use the core library in ANY PHP app
 * (custom systems, CodeIgniter, Laravel, WordPress…). Two files:
 *   index.php    → shows status, starts the flow
 *   callback.php → the redirect_uri registered with DOPA
 *
 * Run locally:  php -S localhost:8080 -t examples/plain-php
 * (ThaiD needs a public HTTPS callback for real tests — use the sandbox + a tunnel.)
 */

require __DIR__ . '/bootstrap.php';

use Colorpack\ThaiD\Tickets;

$action = $_GET['action'] ?? '';

if ($action === 'start') {
    $purpose = ($_GET['purpose'] ?? '') === 'bind' ? 'bind' : 'verify';
    $binding = Tickets::newSessionBinding();
    $_SESSION['thaid_binding'] = $binding['hash'];
    header('Location: ' . thaid()['client']->createAuthorizationUrl([
        'purpose' => $purpose,
        'uid'     => $_SESSION['demo_user_id'],
        'sn'      => $binding['raw'],
        'ret'     => 'index.php',
    ]));
    exit;
}

$msg = '';
if (!empty($_GET['ticket'])) {
    $stored = $_SESSION['thaid_binding'] ?? null;
    unset($_SESSION['thaid_binding']); // single use
    try {
        $t = thaid()['tickets']->redeem($_GET['ticket'], ['uid' => $_SESSION['demo_user_id']]);
        if (!Tickets::checkSessionBinding($t['ctx']['sn'] ?? '', $stored)) {
            throw new RuntimeException('Ticket not for this session / already used');
        }
        if ($t['ctx']['purpose'] === 'bind') {
            $_SESSION['demo_bound_hash'] = $t['ph'];      // in a real app: save to the user table
            $msg = 'Bound to ID ' . htmlspecialchars($t['pm']);
        } elseif (isset($_SESSION['demo_bound_hash']) && hash_equals($_SESSION['demo_bound_hash'], $t['ph'])) {
            $msg = '✅ Same person — step-up passed';
        } else {
            $msg = '❌ Different person or not bound yet';
        }
    } catch (Throwable $e) {
        $msg = 'Error: ' . htmlspecialchars($e->getMessage());
    }
}
if (!empty($_GET['error'])) {
    $msg = 'ThaiD error: ' . htmlspecialchars($_GET['error']);
}
?>
<!doctype html>
<meta charset="utf-8">
<title>ThaiD MFA demo</title>
<body style="font:17px system-ui;max-width:640px;margin:3rem auto">
<h1>ThaiD MFA demo</h1>
<p><?= $msg ?></p>
<p>Bound: <?= isset($_SESSION['demo_bound_hash']) ? 'yes' : 'no' ?></p>
<p><a href="?action=start&purpose=bind">1) Bind ThaiD</a> · <a href="?action=start&purpose=verify">2) Verify (MFA / step-up)</a></p>
</body>
