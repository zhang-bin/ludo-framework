<?php
/**
 * Minimal Swoole stub for running tests without ext-swoole.
 * Only the non-coroutine branch (getCid() === -1) is supported.
 */

namespace Swoole {
    class Coroutine
    {
        public static function getCid(): int
        {
            return -1;
        }

        public static function getContext($cid = null)
        {
            return null;
        }
    }
}

namespace {
    defined('SWOOLE_PROCESS') or define('SWOOLE_PROCESS', 2);
    defined('SWOOLE_SOCK_TCP') or define('SWOOLE_SOCK_TCP', 1);
}