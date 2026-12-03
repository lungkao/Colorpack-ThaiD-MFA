<?php
/**
 * Colorpack ThaiD MFA — core library
 * (c) COLORPACK CREATION CO., LTD. — https://colorpack.co.th/
 * License: GNU GPL v2 or later
 */

namespace Colorpack\ThaiD;

use Colorpack\ThaiD\Cache\CacheInterface;
use Colorpack\ThaiD\Crypto\Base64Url;
use Colorpack\ThaiD\Crypto\JwtVerifier;
use Colorpack\ThaiD\Crypto\Sealer;
use Colorpack\ThaiD\Exception\ThaiDException;
use Colorpack\ThaiD\Http\HttpClientInterface;

/**
 * OpenID Connect relying party for ThaiD (DOPA), Authorization Code flow.
 *
 * Framework-agnostic: knows nothing about Joomla / WordPress / sessions.
 * Adapters give it an opaque $context (who started, for what, where to
 * return) which is sealed into `state` and handed back after the callback.
 */
final class ThaiDClient
{
    const DISCOVERY_TTL = 86400;
    const JWKS_TTL      = 3600;

    /** @var Config */ private $config;
    /** @var HttpClientInterface */ private $http;
    /** @var CacheInterface */ private $cache;
    /** @var Sealer */ private $sealer;
    /** @var JwtVerifier */ private $jwt;
    /** @var callable|null fn(string $level, string $message): void */
    private $logger;

    public function __construct(Config $config, HttpClientInterface $http, CacheInterface $cache, Sealer $sealer, ?callable $logger = null)
    {
        $config->validate();
        $this->config = $config;
        $this->http   = $http;
        $this->cache  = $cache;
        $this->sealer = $sealer;
        $this->jwt    = new JwtVerifier($config->allowedAlgs, $config->leeway);
        $this->logger = $logger;
    }

    // ------------------------------------------------------------------ step 1

    /**
     * Builds the URL to send the browser to.
     *
     * @param array<string,mixed> $context adapter data, returned untouched after the callback
     */
    public function createAuthorizationUrl(array $context): string
    {
        $d = $this->discovery();

        $nonce    = Base64Url::encode(random_bytes(24));
        $verifier = Base64Url::encode(random_bytes(48));

        $state = $this->sealer->seal([
            'ctx' => $context,
            'n'   => $this->config->useNonce ? $nonce : null,
            'cv'  => $this->config->usePkce ? $verifier : null,
        ], 'state', $this->config->stateTtl);

        $params = [
            'response_type' => 'code',
            'client_id'     => $this->config->clientId,
            'redirect_uri'  => $this->config->redirectUri,
            'scope'         => $this->config->scope,
            'state'         => $state,
        ];
        if ($this->config->useNonce) {
            $params['nonce'] = $nonce;
        }
        if ($this->config->usePkce) {
            $params['code_challenge']        = Base64Url::encode(hash('sha256', $verifier, true));
            $params['code_challenge_method'] = 'S256';
        }
        foreach ($this->config->extraAuthParams as $k => $v) {
            if (!isset($params[$k])) {
                $params[$k] = (string) $v;
            }
        }

        $endpoint = (string) $d['authorization_endpoint'];
        return $endpoint . (strpos($endpoint, '?') === false ? '?' : '&') . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }

    // ------------------------------------------------------------------ step 2

    /**
     * Reads the context back from `state` without completing the flow —
     * lets an adapter know where to send the user when ThaiD returned an error.
     *
     * @return array<string,mixed>|null
     */
    public function peekContext(string $state): ?array
    {
        try {
            $s = $this->sealer->open($state, 'state');
            return isset($s['ctx']) && is_array($s['ctx']) ? $s['ctx'] : null;
        } catch (ThaiDException $e) {
            return null;
        }
    }

    /**
     * Handles the redirect back from ThaiD.
     *
     * @param array<string,mixed> $query the callback's GET parameters
     * @return array{identity:Identity,context:array<string,mixed>}
     */
    public function completeAuthorization(array $query): array
    {
        $stateRaw = isset($query['state']) && is_string($query['state']) ? $query['state'] : '';
        if ($stateRaw === '') {
            throw new ThaiDException(ThaiDException::STATE_INVALID, 'Callback without state');
        }
        $state   = $this->sealer->open($stateRaw, 'state');
        $context = isset($state['ctx']) && is_array($state['ctx']) ? $state['ctx'] : [];

        if (!empty($query['error'])) {
            // e.g. access_denied when the user presses "cancel" in the ThaiD app
            throw new ThaiDException(ThaiDException::PROVIDER_ERROR, 'Provider returned error: ' . substr((string) $query['error'], 0, 64));
        }
        $code = isset($query['code']) && is_string($query['code']) ? $query['code'] : '';
        if ($code === '') {
            throw new ThaiDException(ThaiDException::TOKEN_EXCHANGE, 'Callback without code');
        }

        $tokens = $this->exchangeCode($code, $state['cv'] ?? null);
        if (empty($tokens['id_token']) || !is_string($tokens['id_token'])) {
            throw new ThaiDException(ThaiDException::ID_TOKEN_INVALID, 'Token response has no id_token');
        }

        $claims = $this->verifyIdToken($tokens['id_token'], $state['n'] ?? null);

        // Some providers put identity attributes only in /userinfo.
        if (($claims[$this->config->bindingClaim] ?? '') === '' && $this->config->userinfoFallback && !empty($tokens['access_token'])) {
            $claims = $this->mergeUserinfo($claims, (string) $tokens['access_token']);
        }

        $identity = new Identity($claims, $this->config->bindingClaim, $this->config->ialClaim);
        if ($identity->getBindingValue() === '') {
            throw new ThaiDException(ThaiDException::CLAIM_MISSING, 'Claim "' . $this->config->bindingClaim . '" not returned — check scope');
        }
        if ($this->config->minIal !== null) {
            $ial = $identity->getIal();
            if ($ial === null || $ial + 1e-9 < $this->config->minIal) {
                throw new ThaiDException(ThaiDException::IAL_TOO_LOW, 'IAL ' . var_export($ial, true) . ' below ' . $this->config->minIal);
            }
        }

        if ($this->config->revokeAfterUse && !empty($tokens['access_token'])) {
            $this->revoke((string) $tokens['access_token']);
        }

        return ['identity' => $identity, 'context' => $context];
    }

    // ------------------------------------------------------------------ internals

    /** @return array<string,mixed> */
    public function discovery(): array
    {
        $key = 'discovery|' . $this->config->getDiscoveryUrl();
        $doc = $this->cache->get($key);
        if (is_array($doc)) {
            return $doc;
        }

        $res = $this->http->request('GET', $this->config->getDiscoveryUrl(), $this->baseHeaders());
        if (!$res->isOk()) {
            throw new ThaiDException(ThaiDException::DISCOVERY, 'Discovery HTTP ' . $res->status);
        }
        $doc = $res->json();
        foreach (['issuer', 'authorization_endpoint', 'token_endpoint', 'jwks_uri'] as $f) {
            if (empty($doc[$f]) || !is_string($doc[$f])) {
                throw new ThaiDException(ThaiDException::DISCOVERY, 'Discovery document lacks ' . $f);
            }
        }
        if (rtrim($doc['issuer'], '/') !== rtrim($this->config->issuer, '/')) {
            throw new ThaiDException(ThaiDException::DISCOVERY, 'Discovery issuer does not match configured issuer');
        }
        $this->cache->set($key, $doc, self::DISCOVERY_TTL);
        return $doc;
    }

    /** @return array<int,array<string,mixed>> */
    private function jwks(bool $forceRefresh = false): array
    {
        $uri = (string) $this->discovery()['jwks_uri'];
        $key = 'jwks|' . $uri;
        if (!$forceRefresh) {
            $keys = $this->cache->get($key);
            if (is_array($keys)) {
                return $keys;
            }
        }
        $res = $this->http->request('GET', $uri, $this->baseHeaders());
        if (!$res->isOk()) {
            throw new ThaiDException(ThaiDException::HTTP, 'JWKS HTTP ' . $res->status);
        }
        $data = $res->json();
        $keys = isset($data['keys']) && is_array($data['keys']) ? array_values($data['keys']) : [];
        if (!$keys) {
            throw new ThaiDException(ThaiDException::ID_TOKEN_INVALID, 'JWKS has no keys');
        }
        $this->cache->set($key, $keys, self::JWKS_TTL);
        return $keys;
    }

    /** @return array<string,mixed> */
    private function verifyIdToken(string $idToken, ?string $nonce): array
    {
        try {
            $claims = $this->jwt->verifySignature($idToken, $this->jwks());
        } catch (ThaiDException $e) {
            // Key rotation: refetch the key set once, then try again.
            $this->log('info', 'id_token verify failed with cached JWKS, refreshing: ' . $e->getMessage());
            $claims = $this->jwt->verifySignature($idToken, $this->jwks(true));
        }
        $this->jwt->validateClaims($claims, $this->config->issuer, $this->config->clientId, $this->config->useNonce ? $nonce : null);
        return $claims;
    }

    /** @return array<string,mixed> */
    private function exchangeCode(string $code, ?string $verifier): array
    {
        $body = [
            'grant_type'   => 'authorization_code',
            'code'         => $code,
            'redirect_uri' => $this->config->redirectUri,
        ];
        if ($verifier) {
            $body['code_verifier'] = $verifier;
        }
        $headers = $this->baseHeaders() + ['Content-Type' => 'application/x-www-form-urlencoded'];
        $this->applyClientAuth($headers, $body);

        $res = $this->http->request('POST', (string) $this->discovery()['token_endpoint'], $headers, http_build_query($body, '', '&'));
        if (!$res->isOk()) {
            $err = '';
            $j = json_decode($res->body, true);
            if (is_array($j) && isset($j['error'])) {
                $err = ' (' . substr((string) $j['error'], 0, 64) . ')';
            }
            throw new ThaiDException(ThaiDException::TOKEN_EXCHANGE, 'Token endpoint HTTP ' . $res->status . $err);
        }
        return $res->json();
    }

    /**
     * @param array<string,mixed> $claims
     * @return array<string,mixed>
     */
    private function mergeUserinfo(array $claims, string $accessToken): array
    {
        $d = $this->discovery();
        if (empty($d['userinfo_endpoint'])) {
            return $claims;
        }
        $res = $this->http->request('GET', (string) $d['userinfo_endpoint'], $this->baseHeaders() + ['Authorization' => 'Bearer ' . $accessToken]);
        if (!$res->isOk()) {
            $this->log('warning', 'userinfo HTTP ' . $res->status);
            return $claims;
        }
        $info = json_decode($res->body, true);
        if (!is_array($info)) {
            return $claims; // signed/encrypted userinfo is not supported; rely on id_token
        }
        // OIDC Core §5.3.2: userinfo sub MUST match id_token sub.
        if (!isset($info['sub']) || (string) $info['sub'] !== (string) ($claims['sub'] ?? '')) {
            throw new ThaiDException(ThaiDException::ID_TOKEN_INVALID, 'userinfo sub mismatch');
        }
        // id_token values win over userinfo values.
        return $claims + $info;
    }

    private function revoke(string $token): void
    {
        $d = $this->discovery();
        if (empty($d['revocation_endpoint'])) {
            return;
        }
        $body    = ['token' => $token, 'token_type_hint' => 'access_token'];
        $headers = $this->baseHeaders() + ['Content-Type' => 'application/x-www-form-urlencoded'];
        $this->applyClientAuth($headers, $body);
        try {
            $this->http->request('POST', (string) $d['revocation_endpoint'], $headers, http_build_query($body, '', '&'));
        } catch (\Throwable $e) {
            $this->log('warning', 'revoke failed: ' . $e->getMessage()); // best effort, never blocks login
        }
    }

    /**
     * @param array<string,string> $headers
     * @param array<string,string> $body
     */
    private function applyClientAuth(array &$headers, array &$body): void
    {
        if ($this->config->tokenAuthMethod === 'client_secret_post') {
            $body['client_id']     = $this->config->clientId;
            $body['client_secret'] = $this->config->clientSecret;
        } else {
            // Plain "id:secret" as in ETDA's official ThaiD samples (most
            // servers, DOPA included, don't url-decode before comparing).
            $headers['Authorization'] = 'Basic ' . base64_encode(
                $this->config->clientId . ':' . $this->config->clientSecret
            );
        }
    }

    /** @return array<string,string> */
    private function baseHeaders(): array
    {
        $h = ['Accept' => 'application/json'];
        if ($this->config->apiKey !== '' && $this->config->apiKeyHeader !== '') {
            $h[$this->config->apiKeyHeader] = $this->config->apiKey;
        }
        return $h;
    }

    private function log(string $level, string $message): void
    {
        if ($this->logger) {
            call_user_func($this->logger, $level, $message);
        }
    }
}
