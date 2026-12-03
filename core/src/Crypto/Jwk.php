<?php
/**
 * Colorpack ThaiD MFA — core library
 * (c) COLORPACK CREATION CO., LTD. — https://colorpack.co.th/
 * License: GNU GPL v2 or later
 */

namespace Colorpack\ThaiD\Crypto;

/**
 * Converts a public JWK (RSA or EC P-256/P-384) to a PEM public key that
 * openssl_verify() understands. No Composer dependency, so the library
 * installs on shared hosting (DirectAdmin / HestiaCP) as-is.
 */
final class Jwk
{
    /**
     * @param array<string,mixed> $jwk
     */
    public static function toPem(array $jwk): string
    {
        // Prefer the X.509 certificate when the provider publishes one.
        if (!empty($jwk['x5c'][0]) && is_string($jwk['x5c'][0])) {
            return "-----BEGIN CERTIFICATE-----\n"
                . chunk_split($jwk['x5c'][0], 64, "\n")
                . "-----END CERTIFICATE-----\n";
        }

        $kty = $jwk['kty'] ?? '';
        if ($kty === 'RSA') {
            return self::rsaToPem($jwk);
        }
        if ($kty === 'EC') {
            return self::ecToPem($jwk);
        }
        throw new \InvalidArgumentException('Unsupported JWK kty: ' . $kty);
    }

    /** @param array<string,mixed> $jwk */
    private static function rsaToPem(array $jwk): string
    {
        if (empty($jwk['n']) || empty($jwk['e'])) {
            throw new \InvalidArgumentException('RSA JWK needs n and e');
        }
        $n = Base64Url::decode($jwk['n']);
        $e = Base64Url::decode($jwk['e']);

        $rsaKey = self::seq(self::int($n) . self::int($e));
        $algId  = self::seq("\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01" . "\x05\x00"); // rsaEncryption, NULL
        $spki   = self::seq($algId . self::bitString($rsaKey));

        return self::pem($spki);
    }

    /** @param array<string,mixed> $jwk */
    private static function ecToPem(array $jwk): string
    {
        $curves = [
            'P-256' => ["\x06\x08\x2a\x86\x48\xce\x3d\x03\x01\x07", 32],
            'P-384' => ["\x06\x05\x2b\x81\x04\x00\x22", 48],
        ];
        $crv = $jwk['crv'] ?? '';
        if (!isset($curves[$crv]) || empty($jwk['x']) || empty($jwk['y'])) {
            throw new \InvalidArgumentException('Unsupported EC JWK');
        }
        list($curveOid, $size) = $curves[$crv];
        $x = str_pad(Base64Url::decode($jwk['x']), $size, "\0", STR_PAD_LEFT);
        $y = str_pad(Base64Url::decode($jwk['y']), $size, "\0", STR_PAD_LEFT);

        $algId = self::seq("\x06\x07\x2a\x86\x48\xce\x3d\x02\x01" . $curveOid); // id-ecPublicKey
        $spki  = self::seq($algId . self::bitString("\x04" . $x . $y));

        return self::pem($spki);
    }

    /** JOSE ECDSA signature (r||s) → DER SEQUENCE{INTEGER r, INTEGER s}. */
    public static function ecSignatureToDer(string $raw, int $partLength): string
    {
        if (strlen($raw) !== 2 * $partLength) {
            throw new \InvalidArgumentException('Bad ECDSA signature length');
        }
        $r = substr($raw, 0, $partLength);
        $s = substr($raw, $partLength);
        return self::seq(self::int($r) . self::int($s));
    }

    // ---- tiny DER helpers -------------------------------------------------

    private static function len(int $len): string
    {
        if ($len < 0x80) {
            return chr($len);
        }
        $bytes = ltrim(pack('N', $len), "\0");
        return chr(0x80 | strlen($bytes)) . $bytes;
    }

    private static function seq(string $content): string
    {
        return "\x30" . self::len(strlen($content)) . $content;
    }

    private static function int(string $bytes): string
    {
        $bytes = ltrim($bytes, "\0");
        if ($bytes === '' || (ord($bytes[0]) & 0x80)) {
            $bytes = "\0" . $bytes;
        }
        return "\x02" . self::len(strlen($bytes)) . $bytes;
    }

    private static function bitString(string $content): string
    {
        return "\x03" . self::len(strlen($content) + 1) . "\x00" . $content;
    }

    private static function pem(string $der): string
    {
        return "-----BEGIN PUBLIC KEY-----\n"
            . chunk_split(base64_encode($der), 64, "\n")
            . "-----END PUBLIC KEY-----\n";
    }
}
