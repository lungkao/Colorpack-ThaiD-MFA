<?php
/**
 * Colorpack ThaiD MFA — core library
 * (c) COLORPACK CREATION CO., LTD. — https://colorpack.co.th/
 * License: GNU GPL v2 or later
 */

namespace Colorpack\ThaiD\Crypto;

use Colorpack\ThaiD\Exception\ThaiDException;

/**
 * Verifies a compact JWS (the OIDC id_token): signature against a JWK set,
 * then the standard OIDC claims. Deliberately strict:
 *  - algorithm allow-list (never "none", never HS* with a public key);
 *  - iss / aud / azp / exp / iat / nbf / nonce all enforced.
 */
final class JwtVerifier
{
    const ALGS = [
        'RS256' => ['rsa', OPENSSL_ALGO_SHA256, 0],
        'RS384' => ['rsa', OPENSSL_ALGO_SHA384, 0],
        'RS512' => ['rsa', OPENSSL_ALGO_SHA512, 0],
        'ES256' => ['ec',  OPENSSL_ALGO_SHA256, 32],
        'ES384' => ['ec',  OPENSSL_ALGO_SHA384, 48],
    ];

    /** @var string[] */
    private $allowedAlgs;
    /** @var int */
    private $leeway;

    /**
     * @param string[] $allowedAlgs subset of ALGS keys
     */
    public function __construct(array $allowedAlgs = ['RS256', 'ES256'], int $leewaySeconds = 120)
    {
        $this->allowedAlgs = array_values(array_intersect($allowedAlgs, array_keys(self::ALGS)));
        $this->leeway      = max(0, $leewaySeconds);
    }

    /**
     * Read the header without verifying (to pick the key by `kid`).
     * @return array<string,mixed>
     */
    public static function peekHeader(string $jwt): array
    {
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            throw new ThaiDException(ThaiDException::ID_TOKEN_INVALID, 'JWT must have 3 parts');
        }
        $h = json_decode(self::b64($parts[0]), true);
        if (!is_array($h)) {
            throw new ThaiDException(ThaiDException::ID_TOKEN_INVALID, 'JWT header is not JSON');
        }
        return $h;
    }

    /**
     * @param array<int,array<string,mixed>> $keys  JWKS "keys" array
     * @return array<string,mixed> verified claims
     */
    public function verifySignature(string $jwt, array $keys): array
    {
        $parts  = explode('.', $jwt);
        $header = self::peekHeader($jwt);
        $alg    = (string) ($header['alg'] ?? '');

        if (!in_array($alg, $this->allowedAlgs, true)) {
            throw new ThaiDException(ThaiDException::ID_TOKEN_INVALID, 'JWT alg not allowed: ' . $alg);
        }
        list($family, $hashAlgo, $ecPart) = self::ALGS[$alg];

        $candidates = $this->selectKeys($keys, $header, $family);
        if (!$candidates) {
            throw new ThaiDException(ThaiDException::ID_TOKEN_INVALID, 'No matching JWK for kid=' . ($header['kid'] ?? '-'));
        }

        $signed = $parts[0] . '.' . $parts[1];
        $sig    = self::b64($parts[2]);
        if ($family === 'ec') {
            try {
                $sig = Jwk::ecSignatureToDer($sig, $ecPart);
            } catch (\InvalidArgumentException $e) {
                throw new ThaiDException(ThaiDException::ID_TOKEN_INVALID, 'Bad ECDSA signature');
            }
        }

        foreach ($candidates as $jwk) {
            try {
                $pem = Jwk::toPem($jwk);
            } catch (\InvalidArgumentException $e) {
                continue;
            }
            $pub = openssl_pkey_get_public($pem);
            if ($pub === false) {
                continue;
            }
            if (openssl_verify($signed, $sig, $pub, $hashAlgo) === 1) {
                $claims = json_decode(self::b64($parts[1]), true);
                if (!is_array($claims)) {
                    throw new ThaiDException(ThaiDException::ID_TOKEN_INVALID, 'JWT payload is not JSON');
                }
                return $claims;
            }
        }
        throw new ThaiDException(ThaiDException::ID_TOKEN_INVALID, 'JWT signature verification failed');
    }

    /**
     * OIDC Core §3.1.3.7 ID token validation.
     * @param array<string,mixed> $claims
     */
    public function validateClaims(array $claims, string $issuer, string $clientId, ?string $nonce, int $now = 0): void
    {
        $now = $now ?: time();
        $fail = function (string $why) {
            throw new ThaiDException(ThaiDException::ID_TOKEN_INVALID, $why);
        };

        if (rtrim((string) ($claims['iss'] ?? ''), '/') !== rtrim($issuer, '/')) {
            $fail('iss mismatch');
        }
        $aud = $claims['aud'] ?? null;
        $aud = is_array($aud) ? $aud : [$aud];
        if (!in_array($clientId, $aud, true)) {
            $fail('aud does not contain client_id');
        }
        if (count($aud) > 1 && ($claims['azp'] ?? null) !== $clientId) {
            $fail('azp mismatch for multi-audience token');
        }
        if (!isset($claims['exp']) || !is_numeric($claims['exp']) || $now - $this->leeway >= (int) $claims['exp']) {
            $fail('token expired');
        }
        if (isset($claims['iat']) && (int) $claims['iat'] > $now + $this->leeway) {
            $fail('iat in the future');
        }
        if (isset($claims['nbf']) && (int) $claims['nbf'] > $now + $this->leeway) {
            $fail('token not yet valid');
        }
        if ($nonce !== null && !hash_equals($nonce, (string) ($claims['nonce'] ?? ''))) {
            $fail('nonce mismatch');
        }
    }

    /**
     * @param array<int,array<string,mixed>> $keys
     * @param array<string,mixed> $header
     * @return array<int,array<string,mixed>>
     */
    private function selectKeys(array $keys, array $header, string $family): array
    {
        $kty = $family === 'rsa' ? 'RSA' : 'EC';
        $kid = $header['kid'] ?? null;
        $out = [];
        foreach ($keys as $k) {
            if (!is_array($k) || ($k['kty'] ?? '') !== $kty) {
                continue;
            }
            if (isset($k['use']) && $k['use'] !== 'sig') {
                continue;
            }
            if (isset($k['alg']) && $k['alg'] !== $header['alg']) {
                continue;
            }
            if ($kid !== null && isset($k['kid']) && $k['kid'] !== $kid) {
                continue;
            }
            $out[] = $k;
        }
        return $out;
    }

    private static function b64(string $part): string
    {
        try {
            return Base64Url::decode($part);
        } catch (\InvalidArgumentException $e) {
            throw new ThaiDException(ThaiDException::ID_TOKEN_INVALID, 'JWT segment is not base64url');
        }
    }
}
