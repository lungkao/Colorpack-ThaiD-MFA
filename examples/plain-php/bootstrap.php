<?php
require __DIR__ . '/../../core/autoload.php';

use Colorpack\ThaiD\Cache\FileCache;
use Colorpack\ThaiD\Config;
use Colorpack\ThaiD\Crypto\IdentityHasher;
use Colorpack\ThaiD\Crypto\Sealer;
use Colorpack\ThaiD\Http\CurlHttpClient;
use Colorpack\ThaiD\ThaiDClient;
use Colorpack\ThaiD\Tickets;

session_start();
$_SESSION['demo_user_id'] = $_SESSION['demo_user_id'] ?? 1; // pretend user 1 is logged in

function thaid(): array
{
    static $core;
    if ($core) {
        return $core;
    }
    // Put real values in environment variables — never commit secrets.
    $config = Config::fromArray([
        'issuer'       => getenv('THAID_ISSUER') ?: Config::ISSUER_SANDBOX,
        'clientId'     => getenv('THAID_CLIENT_ID'),
        'clientSecret' => getenv('THAID_CLIENT_SECRET'),
        'redirectUri'  => getenv('THAID_REDIRECT_URI'),
        'scope'        => getenv('THAID_SCOPE') ?: 'openid pid',
    ]);
    $secret = getenv('APP_SECRET') ?: 'change-me-to-a-long-random-secret';
    return $core = [
        'client'  => new ThaiDClient($config, new CurlHttpClient(), new FileCache(sys_get_temp_dir() . '/thaid-cache'), new Sealer($secret)),
        'tickets' => new Tickets(new Sealer($secret), new IdentityHasher($secret)),
    ];
}
