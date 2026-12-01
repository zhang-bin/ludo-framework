<?php
/**
 * PHPUnit bootstrap: constants, autoload, service providers.
 * When ext-swoole is absent (e.g. CLI without the extension), a minimal
 * Coroutine stub is loaded so non-coroutine code paths remain testable.
 */

$_SERVER['SERVER_NAME'] = $_SERVER['SERVER_NAME'] ?? 'localhost';
require __DIR__ . '/../config.inc.php';
define('LD_LOG_PATH', SITE_ROOT . '/log');

require __DIR__ . '/../vendor/autoload.php';

if (!extension_loaded('swoole')) {
    require __DIR__ . '/stubs/swoole.php';
}

require SITE_ROOT . '/src/Ludo/Foundation/start.php';

// Any deprecation emitted during tests fails the test immediately.
set_error_handler(function ($no, $str, $file, $line) {
    if ($no === E_DEPRECATED || $no === E_USER_DEPRECATED) {
        throw new ErrorException($str, 0, $no, $file, $line);
    }
    return false;
}, E_ALL);