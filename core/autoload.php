<?php
/**
 * Colorpack ThaiD MFA — core library autoloader (no Composer needed).
 * (c) COLORPACK CREATION CO., LTD. — https://colorpack.co.th/
 * License: GNU GPL v2 or later
 */

if (!defined('COLORPACK_THAID_CORE')) {
    define('COLORPACK_THAID_CORE', '1.0.0');

    spl_autoload_register(static function ($class) {
        $prefix = 'Colorpack\\ThaiD\\';
        if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
            return;
        }
        $file = __DIR__ . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) {
            require $file;
        }
    });
}
