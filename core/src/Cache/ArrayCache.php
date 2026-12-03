<?php
/**
 * Colorpack ThaiD MFA — core library
 * (c) COLORPACK CREATION CO., LTD. — https://colorpack.co.th/
 * License: GNU GPL v2 or later
 */

namespace Colorpack\ThaiD\Cache;

/** In-memory cache (per request). Useful for tests and as a safe fallback. */
final class ArrayCache implements CacheInterface
{
    /** @var array<string,array{0:int,1:mixed}> */
    private $items = [];

    public function get(string $key)
    {
        if (!isset($this->items[$key])) {
            return null;
        }
        list($exp, $value) = $this->items[$key];
        if ($exp < time()) {
            unset($this->items[$key]);
            return null;
        }
        return $value;
    }

    public function set(string $key, $value, int $ttlSeconds): void
    {
        $this->items[$key] = [time() + $ttlSeconds, $value];
    }

    public function delete(string $key): void
    {
        unset($this->items[$key]);
    }
}
