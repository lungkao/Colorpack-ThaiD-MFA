<?php
/**
 * Self-contained test suite (no PHPUnit needed):  php core/tests/run.php
 * Spins up a fake ThaiD provider in memory and runs the full OIDC flow.
 */

require __DIR__ . '/../autoload.php';

use Colorpack\ThaiD\Cache\ArrayCache;
use Colorpack\ThaiD\Cache\FileCache;
use Colorpack\ThaiD\Config;
use Colorpack\ThaiD\Crypto\Base64Url;
use Colorpack\ThaiD\Crypto\IdentityHasher;
use Colorpack\ThaiD\Crypto\JwtVerifier;
use Colorpack\ThaiD\Crypto\Sealer;
use Colorpack\ThaiD\Exception\ThaiDException;
use Colorpack\ThaiD\Http\HttpClientInterface;
use Colorpack\ThaiD\Http\HttpResponse;
use Colorpack\ThaiD\ThaiDClient;
use Colorpack\ThaiD\Tickets;

// ------------------------------------------------------------------ mini runner
$pass = 0; $fail = 0;
function test(string $name, callable $fn) {
    global $pass, $fail;
    try { $fn(); $pass++; echo "  \033[32m✔\033[0m $name\n"; }
    catch (\Throwable $e) { $fail++; echo "  \033[31m✘ $name\033[0m\n    " . get_class($e) . ': ' . $e->getMessage() . "\n"; }
}
function ok($cond, string $msg = 'assertion failed') { if (!$cond) throw new \Exception($msg); }
function throwsCode(string $code, callable $fn) {
    try { $fn(); } catch (ThaiDException $e) {
        if ($e->getErrorCode() === $code) return;
        throw new \Exception("expected $code, got " . $e->getErrorCode() . ' (' . $e->getMessage() . ')');
    }
    throw new \Exception("expected ThaiDException $code, nothing thrown");
}

// ------------------------------------------------------------------ fake provider
const ISS = 'https://idp.test';
const CID = 'client-123';
const SECRET = 'top-secret';
const REDIRECT = 'https://site.test/callback';
const PID = '1101700203451';

final class FakeIdp implements HttpClientInterface
{
    public $rsa; public $ec; public $jwks; public $calls = [];
    public $claimsOverride = []; public $signWith = 'rsa'; public $kid = 'k1';
    public $putPidInIdToken = true; public $lastAuthParams = []; public $codes = [];

    public function __construct() {
        $this->rsa = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        $this->ec  = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        $r = openssl_pkey_get_details($this->rsa)['rsa'];
        $e = openssl_pkey_get_details($this->ec)['ec'];
        $this->jwks = ['keys' => [
            ['kty' => 'RSA', 'kid' => 'k1', 'use' => 'sig', 'alg' => 'RS256', 'n' => Base64Url::encode($r['n']), 'e' => Base64Url::encode($r['e'])],
            ['kty' => 'EC',  'kid' => 'k2', 'use' => 'sig', 'crv' => 'P-256', 'x' => Base64Url::encode($e['x']), 'y' => Base64Url::encode($e['y'])],
        ]];
    }

    public function authorize(string $url): string {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $p);
        $this->lastAuthParams = $p;
        $code = bin2hex(random_bytes(8));
        $this->codes[$code] = $p;
        return $code;
    }

    public function sign(array $claims): string {
        $alg = $this->signWith === 'rsa' ? 'RS256' : 'ES256';
        $h = Base64Url::encode(json_encode(['alg' => $alg, 'kid' => $this->kid, 'typ' => 'JWT']));
        $b = Base64Url::encode(json_encode($claims));
        if ($this->signWith === 'rsa') {
            openssl_sign("$h.$b", $sig, $this->rsa, OPENSSL_ALGO_SHA256);
        } else {
            openssl_sign("$h.$b", $der, $this->ec, OPENSSL_ALGO_SHA256);
            $sig = self::derToRaw($der, 32);
        }
        return "$h.$b." . Base64Url::encode($sig);
    }

    private static function derToRaw(string $der, int $len): string {
        $o = 2; $out = '';
        for ($i = 0; $i < 2; $i++) {
            $l = ord($der[$o + 1]); $v = substr($der, $o + 2, $l); $o += 2 + $l;
            $out .= str_pad(ltrim($v, "\0"), $len, "\0", STR_PAD_LEFT);
        }
        return $out;
    }

    public function request(string $method, string $url, array $headers = [], ?string $body = null): HttpResponse {
        $this->calls[] = [$method, $url, $headers, $body];
        switch ($url) {
            case ISS . '/.well-known/openid-configuration':
                return new HttpResponse(200, json_encode([
                    'issuer' => ISS, 'authorization_endpoint' => ISS . '/auth', 'token_endpoint' => ISS . '/token',
                    'jwks_uri' => ISS . '/jwks', 'userinfo_endpoint' => ISS . '/userinfo', 'revocation_endpoint' => ISS . '/revoke',
                ]));
            case ISS . '/jwks':
                return new HttpResponse(200, json_encode($this->jwks));
            case ISS . '/token':
                parse_str((string) $body, $f);
                if (($headers['Authorization'] ?? '') !== 'Basic ' . base64_encode(CID . ':' . SECRET)) return new HttpResponse(401, '{"error":"invalid_client"}');
                $p = $this->codes[$f['code'] ?? ''] ?? null;
                if (!$p) return new HttpResponse(400, '{"error":"invalid_grant"}');
                unset($this->codes[$f['code']]);
                if (isset($p['code_challenge'])) {
                    $calc = Base64Url::encode(hash('sha256', $f['code_verifier'] ?? '', true));
                    if (!hash_equals($p['code_challenge'], $calc)) return new HttpResponse(400, '{"error":"invalid_grant"}');
                }
                $claims = ['iss' => ISS, 'aud' => CID, 'sub' => 'sub-abc', 'iat' => time(), 'exp' => time() + 300, 'nonce' => $p['nonce'] ?? null, 'ial' => '2.3'];
                if ($this->putPidInIdToken) $claims['pid'] = PID;
                $claims = array_merge($claims, $this->claimsOverride);
                return new HttpResponse(200, json_encode(['access_token' => 'at-1', 'token_type' => 'Bearer', 'id_token' => $this->sign($claims)]));
            case ISS . '/userinfo':
                return new HttpResponse(200, json_encode(['sub' => 'sub-abc', 'pid' => PID, 'given_name' => 'สมชาย']));
            case ISS . '/revoke':
                return new HttpResponse(200, '');
        }
        return new HttpResponse(404, '{}');
    }
}

function makeClient(FakeIdp $idp, array $over = []): ThaiDClient {
    $cfg = Config::fromArray($over + ['issuer' => ISS, 'clientId' => CID, 'clientSecret' => SECRET, 'redirectUri' => REDIRECT]);
    return new ThaiDClient($cfg, $idp, new ArrayCache(), new Sealer(str_repeat('s', 32)));
}

/** Simulates: build URL → user approves in ThaiD → browser hits our callback */
function roundTrip(ThaiDClient $c, FakeIdp $idp, array $ctx = ['purpose' => 'login']): array {
    $url  = $c->createAuthorizationUrl($ctx);
    $code = $idp->authorize($url);
    return $c->completeAuthorization(['code' => $code, 'state' => $idp->lastAuthParams['state']]);
}

echo "\nColorpack ThaiD MFA — core tests\n\n";

// ------------------------------------------------------------------ crypto
test('Sealer round-trip, purpose separation, tamper detection', function () {
    $s = new Sealer(str_repeat('k', 32));
    $v = $s->seal(['a' => 1], 'state', 60);
    ok($s->open($v, 'state')['a'] === 1);
    throwsCode(ThaiDException::STATE_INVALID, function () use ($s, $v) { $s->open($v, 'ticket'); });
    $t = $v; $t[10] = $t[10] === 'A' ? 'B' : 'A';
    throwsCode(ThaiDException::STATE_INVALID, function () use ($s, $t) { $s->open($t, 'state'); });
    throwsCode(ThaiDException::STATE_INVALID, function () use ($v) { (new Sealer(str_repeat('x', 32)))->open($v, 'state'); });
});

test('Sealer rejects expired payloads', function () {
    $s = new Sealer(str_repeat('k', 32));
    $v = $s->seal(['a' => 1], 'state', -1);
    throwsCode(ThaiDException::STATE_INVALID, function () use ($s, $v) { $s->open($v, 'state'); });
});

test('IdentityHasher: keyed, normalised, masked, checksum', function () {
    $h1 = new IdentityHasher(str_repeat('a', 32));
    $h2 = new IdentityHasher(str_repeat('b', 32));
    ok($h1->hash('1-1017-00203-45-1') === $h1->hash(PID), 'normalise dashes');
    ok($h1->hash(PID) !== $h2->hash(PID), 'different site → different hash');
    ok(strpos($h1->hash(PID), PID) === false, 'no raw id in hash');
    ok($h1->matches(PID, $h1->hash(PID)));
    ok(IdentityHasher::mask(PID) === 'xxxxxxxxx3451');
    ok(IdentityHasher::isValidThaiCitizenId('1101700203450'), 'valid checksum');
    ok(!IdentityHasher::isValidThaiCitizenId('1101700203451'), 'bad checksum');
    ok(!IdentityHasher::isValidThaiCitizenId('12345'));
});

test('JwtVerifier rejects alg=none and HS256', function () {
    $idp = new FakeIdp();
    $v = new JwtVerifier();
    foreach (['none', 'HS256'] as $alg) {
        $jwt = Base64Url::encode(json_encode(['alg' => $alg])) . '.' . Base64Url::encode('{}') . '.';
        throwsCode(ThaiDException::ID_TOKEN_INVALID, function () use ($v, $jwt, $idp) { $v->verifySignature($jwt, $idp->jwks['keys']); });
    }
});

// ------------------------------------------------------------------ full flow
test('Full flow RS256 + PKCE + nonce → identity with pid', function () {
    $idp = new FakeIdp(); $c = makeClient($idp);
    $r = roundTrip($c, $idp, ['purpose' => 'login', 'uid' => 42]);
    ok($r['identity']->getBindingValue() === PID);
    ok($r['context']['uid'] === 42);
    ok(isset($idp->lastAuthParams['code_challenge'], $idp->lastAuthParams['nonce']), 'PKCE + nonce sent');
    ok($idp->lastAuthParams['scope'] === 'openid pid', 'minimal scope by default');
    $revoked = array_filter($idp->calls, function ($c) { return substr($c[1], -7) === '/revoke'; });
    ok(count($revoked) === 1, 'access token revoked');
});

test('Full flow ES256', function () {
    $idp = new FakeIdp(); $idp->signWith = 'ec'; $idp->kid = 'k2';
    ok(roundTrip(makeClient($idp), $idp)['identity']->getBindingValue() === PID);
});

test('PKCE/nonce can be switched off (provider compatibility)', function () {
    $idp = new FakeIdp(); $c = makeClient($idp, ['usePkce' => false, 'useNonce' => false]);
    roundTrip($c, $idp);
    ok(!isset($idp->lastAuthParams['code_challenge']) && !isset($idp->lastAuthParams['nonce']));
});

test('Wrong audience / issuer / nonce / expired are rejected', function () {
    foreach ([['aud' => 'other'], ['iss' => 'https://evil.test'], ['nonce' => 'x'], ['exp' => time() - 1000]] as $bad) {
        $idp = new FakeIdp(); $idp->claimsOverride = $bad;
        throwsCode(ThaiDException::ID_TOKEN_INVALID, function () use ($idp) { roundTrip(makeClient($idp), $idp); });
    }
});

test('Signature by unknown key is rejected', function () {
    $idp = new FakeIdp(); $c = makeClient($idp);
    $idp->rsa = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
    throwsCode(ThaiDException::ID_TOKEN_INVALID, function () use ($c, $idp) { roundTrip($c, $idp); });
});

test('Key rotation: unknown kid triggers one JWKS refresh', function () {
    $idp = new FakeIdp(); $c = makeClient($idp);
    roundTrip($c, $idp); // warms cache
    $new = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
    $d = openssl_pkey_get_details($new)['rsa'];
    $idp->rsa = $new; $idp->kid = 'k9';
    $idp->jwks['keys'][] = ['kty' => 'RSA', 'kid' => 'k9', 'n' => Base64Url::encode($d['n']), 'e' => Base64Url::encode($d['e'])];
    ok(roundTrip($c, $idp)['identity']->getBindingValue() === PID);
});

test('pid missing in id_token → fetched from userinfo', function () {
    $idp = new FakeIdp(); $idp->putPidInIdToken = false;
    $r = roundTrip(makeClient($idp), $idp);
    ok($r['identity']->getBindingValue() === PID);
    ok($r['identity']->getDisplayName() === 'สมชาย');
});

test('Minimum IAL policy', function () {
    $idp = new FakeIdp();
    ok(roundTrip(makeClient($idp, ['minIal' => '2.3']), $idp)['identity']->getIal() === 2.3);
    $idp = new FakeIdp();
    throwsCode(ThaiDException::IAL_TOO_LOW, function () use ($idp) { roundTrip(makeClient($idp, ['minIal' => '3']), $idp); });
});

test('Provider error (user cancelled) still returns context', function () {
    $idp = new FakeIdp(); $c = makeClient($idp);
    $c->createAuthorizationUrl(['ret' => '/back']); $idp->authorize($c->createAuthorizationUrl(['ret' => '/back']));
    $state = $idp->lastAuthParams['state'];
    ok($c->peekContext($state)['ret'] === '/back');
    throwsCode(ThaiDException::PROVIDER_ERROR, function () use ($c, $state) { $c->completeAuthorization(['error' => 'access_denied', 'state' => $state]); });
});

test('Code replay is refused by provider → TOKEN_EXCHANGE', function () {
    $idp = new FakeIdp(); $c = makeClient($idp);
    $code = $idp->authorize($c->createAuthorizationUrl([]));
    $q = ['code' => $code, 'state' => $idp->lastAuthParams['state']];
    $c->completeAuthorization($q);
    throwsCode(ThaiDException::TOKEN_EXCHANGE, function () use ($c, $q) { $c->completeAuthorization($q); });
});

test('Discovery issuer mismatch is refused', function () {
    $idp = new FakeIdp();
    throwsCode(ThaiDException::DISCOVERY, function () use ($idp) {
        makeClient($idp, ['issuer' => 'https://idp.test/other', 'discoveryUrl' => ISS . '/.well-known/openid-configuration'])->createAuthorizationUrl([]);
    });
});

// ------------------------------------------------------------------ tickets
test('Tickets: issue → redeem with context + session binding', function () {
    $idp = new FakeIdp(); $c = makeClient($idp);
    $bind = Tickets::newSessionBinding();
    $r = roundTrip($c, $idp, ['purpose' => 'login', 'uid' => 42, 'rid' => 7, 'sn' => $bind['raw']]);
    $tickets = new Tickets(new Sealer(str_repeat('s', 32)), new IdentityHasher(str_repeat('s', 32)));
    $t = $tickets->issue($r['identity'], $r['context']);
    ok(strpos(Base64Url::decode($t), PID) === false, 'raw pid not visible in ticket bytes');
    $data = $tickets->redeem($t, ['purpose' => 'login', 'uid' => 42, 'rid' => 7]);
    ok(Tickets::checkSessionBinding($data['ctx']['sn'], $bind['hash']));
    ok(!Tickets::checkSessionBinding($data['ctx']['sn'], hash('sha256', 'other-session')));
    ok($tickets->hasher()->matches(PID, $data['ph']));
    ok($data['pm'] === 'xxxxxxxxx3451');
    throwsCode(ThaiDException::TICKET_INVALID, function () use ($tickets, $t) { $tickets->redeem($t, ['uid' => 43]); });
    throwsCode(ThaiDException::TICKET_INVALID, function () use ($tickets, $t) { $tickets->redeem($t, ['purpose' => 'setup']); });
});

test('A state can never be redeemed as a ticket', function () {
    $s = new Sealer(str_repeat('s', 32));
    $state = $s->seal(['ctx' => ['purpose' => 'login']], 'state', 60);
    $tickets = new Tickets($s, new IdentityHasher(str_repeat('s', 32)));
    throwsCode(ThaiDException::TICKET_INVALID, function () use ($tickets, $state) { $tickets->redeem($state, []); });
});

test('Config validation', function () {
    throwsCode(ThaiDException::CONFIG, function () { Config::fromArray(['clientId' => 'x']); });
    throwsCode(ThaiDException::CONFIG, function () { Config::fromArray(['issuer' => 'http://x', 'clientId' => 'a', 'clientSecret' => 'b', 'redirectUri' => 'c']); });
    $c = Config::fromArray(['clientId' => 'a', 'clientSecret' => 'b', 'redirectUri' => 'c', 'scope' => 'pid name']);
    ok($c->scope === 'openid pid name', 'openid auto-added');
    ok($c->getDiscoveryUrl() === Config::ISSUER_PRODUCTION . '/.well-known/openid-configuration');
});

test('FileCache stores JSON, expires, survives bad dir', function () {
    $dir = sys_get_temp_dir() . '/cpthaid-test-' . bin2hex(random_bytes(3));
    $fc = new FileCache($dir);
    $fc->set('k', ['a' => 1], 60);
    ok($fc->get('k') === ['a' => 1]);
    $fc->set('e', 1, -1); ok($fc->get('e') === null);
    (new FileCache('/proc/forbidden'))->set('k', 1, 10); // must not throw
    array_map('unlink', glob("$dir/*")); rmdir($dir);
});

echo "\n  $pass passed, $fail failed\n\n";
exit($fail ? 1 : 0);
