<?php
/**
 * Colorpack ThaiD MFA — core library
 * (c) COLORPACK CREATION CO., LTD. — https://colorpack.co.th/
 * License: GNU GPL v2 or later
 */

namespace Colorpack\ThaiD\Crypto;

/**
 * Turns the national ID (or any binding claim) into a keyed hash so the
 * website never stores the raw 13-digit number (PDPA data minimisation).
 *
 * HMAC with a site-specific key → a leaked database can't be reversed with
 * a precomputed table of all 13-digit IDs. The "h1:" prefix lets us rotate
 * the scheme later without breaking existing bindings.
 */
final class IdentityHasher
{
    const PREFIX = 'h1:';

    /** @var string */
    private $key;

    public function __construct(string $masterSecret)
    {
        $this->key = hash_hkdf('sha256', $masterSecret, 32, 'colorpack-thaid/identity/v1');
    }

    public static function normalize(string $value): string
    {
        $v = trim($value);
        // Thai citizen IDs are sometimes formatted 1-2345-67890-12-3
        if (preg_match('/^[0-9\- ]+$/', $v)) {
            $v = preg_replace('/[^0-9]/', '', $v);
        }
        return (string) $v;
    }

    public function hash(string $value): string
    {
        return self::PREFIX . hash_hmac('sha256', self::normalize($value), $this->key);
    }

    public function matches(string $value, string $storedHash): bool
    {
        return $storedHash !== '' && hash_equals($storedHash, $this->hash($value));
    }

    /** "xxxxxxxxx2123" — enough for a human to recognise their own binding. */
    public static function mask(string $value, int $visible = 4): string
    {
        $v = self::normalize($value);
        $len = strlen($v);
        if ($len <= $visible) {
            return str_repeat('x', $len);
        }
        return str_repeat('x', $len - $visible) . substr($v, -$visible);
    }

    /** Checksum check for 13-digit Thai citizen IDs (mod 11). */
    public static function isValidThaiCitizenId(string $value): bool
    {
        $v = self::normalize($value);
        if (!preg_match('/^[0-9]{13}$/', $v)) {
            return false;
        }
        $sum = 0;
        for ($i = 0; $i < 12; $i++) {
            $sum += ((int) $v[$i]) * (13 - $i);
        }
        return ((11 - ($sum % 11)) % 10) === (int) $v[12];
    }
}
