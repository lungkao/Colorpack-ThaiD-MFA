<?php
/**
 * Colorpack ThaiD MFA — core library
 * (c) COLORPACK CREATION CO., LTD. — https://colorpack.co.th/
 * License: GNU GPL v2 or later
 */

namespace Colorpack\ThaiD\Cache;

/**
 * File cache stored as JSON (never PHP, so a poisoned cache file can't execute).
 * Writes are atomic (temp file + rename). Failures are silent: the cache is
 * an optimisation, the library still works without it.
 */
final class FileCache implements CacheInterface
{
    /** @var string */
    private $dir;

    public function __construct(string $dir)
    {
        $this->dir = rtrim($dir, '/\\');
    }

    private function path(string $key): string
    {
        return $this->dir . '/cpthaid_' . hash('sha256', $key) . '.json';
    }

    public function get(string $key)
    {
        $file = $this->path($key);
        if (!is_file($file)) {
            return null;
        }
        $data = json_decode((string) @file_get_contents($file), true);
        if (!is_array($data) || !isset($data['exp']) || $data['exp'] < time()) {
            @unlink($file);
            return null;
        }
        return $data['value'] ?? null;
    }

    public function set(string $key, $value, int $ttlSeconds): void
    {
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0755, true) && !is_dir($this->dir)) {
            return;
        }
        $file = $this->path($key);
        $tmp  = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        $json = json_encode(['exp' => time() + $ttlSeconds, 'value' => $value]);
        if ($json !== false && @file_put_contents($tmp, $json, LOCK_EX) !== false) {
            @rename($tmp, $file);
        }
        @unlink($tmp);
    }

    public function delete(string $key): void
    {
        @unlink($this->path($key));
    }
}
