<?php
/**
 * Colorpack ThaiD MFA — core library
 * (c) COLORPACK CREATION CO., LTD. — https://colorpack.co.th/
 * License: GNU GPL v2 or later
 */

namespace Colorpack\ThaiD\Crypto;

use Colorpack\ThaiD\Exception\ThaiDException;

/**
 * Authenticated encryption (AES-256-GCM) for small JSON payloads that must
 * travel through the browser: the OAuth `state` and the verification ticket.
 *
 * Why sealed instead of server-side storage?
 *  - the ThaiD callback may land on a different session (frontend vs admin)
 *    or a different server behind a load balancer;
 *  - nothing to clean up, nothing to lock.
 * Replay is prevented by the adapter binding each payload to a one-time
 * nonce kept in the initiating session (see Tickets / ThaiDClient).
 *
 * Each payload carries a purpose (used as AAD) so a `state` can never be
 * accepted as a `ticket` and vice-versa.
 */
final class Sealer
{
    const VERSION = "\x01";

    /** @var string */
    private $key;

    public function __construct(string $masterSecret)
    {
        if (strlen($masterSecret) < 16) {
            throw new ThaiDException(ThaiDException::CONFIG, 'Master secret is too short (min 16 bytes)');
        }
        $this->key = hash_hkdf('sha256', $masterSecret, 32, 'colorpack-thaid/seal/v1');
    }

    /**
     * @param array<string,mixed> $payload
     */
    public function seal(array $payload, string $purpose, int $ttlSeconds): string
    {
        $payload['_p']   = $purpose;
        $payload['_exp'] = time() + $ttlSeconds;
        $iv   = random_bytes(12);
        $tag  = '';
        $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $ct   = openssl_encrypt((string) $json, 'aes-256-gcm', $this->key, OPENSSL_RAW_DATA, $iv, $tag, $purpose, 16);
        if ($ct === false) {
            throw new ThaiDException(ThaiDException::CONFIG, 'AES-256-GCM is not available in OpenSSL');
        }
        return Base64Url::encode(self::VERSION . $iv . $tag . $ct);
    }

    /**
     * @return array<string,mixed>
     */
    public function open(string $sealed, string $purpose, string $errorCode = ThaiDException::STATE_INVALID): array
    {
        try {
            $raw = Base64Url::decode($sealed);
        } catch (\InvalidArgumentException $e) {
            throw new ThaiDException($errorCode, 'Sealed value is not base64url');
        }
        if (strlen($raw) < 1 + 12 + 16 + 1 || $raw[0] !== self::VERSION) {
            throw new ThaiDException($errorCode, 'Sealed value has wrong format/version');
        }
        $iv  = substr($raw, 1, 12);
        $tag = substr($raw, 13, 16);
        $ct  = substr($raw, 29);
        $json = openssl_decrypt($ct, 'aes-256-gcm', $this->key, OPENSSL_RAW_DATA, $iv, $tag, $purpose);
        if ($json === false) {
            throw new ThaiDException($errorCode, 'Sealed value failed authentication');
        }
        $data = json_decode($json, true);
        if (!is_array($data) || ($data['_p'] ?? null) !== $purpose) {
            throw new ThaiDException($errorCode, 'Sealed value purpose mismatch');
        }
        if (!isset($data['_exp']) || (int) $data['_exp'] < time()) {
            throw new ThaiDException($errorCode, 'Sealed value expired');
        }
        unset($data['_p'], $data['_exp']);
        return $data;
    }
}
