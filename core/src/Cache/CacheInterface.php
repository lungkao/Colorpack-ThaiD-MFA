<?php
/**
 * Colorpack ThaiD MFA — core library
 * (c) COLORPACK CREATION CO., LTD. — https://colorpack.co.th/
 * License: GNU GPL v2 or later
 */

namespace Colorpack\ThaiD\Cache;

/**
 * Tiny cache contract (discovery document + JWKS only; never personal data).
 */
interface CacheInterface
{
    /** @return mixed|null */
    public function get(string $key);

    /** @param mixed $value */
    public function set(string $key, $value, int $ttlSeconds): void;

    public function delete(string $key): void;
}
