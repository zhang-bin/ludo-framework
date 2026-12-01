<?php

namespace LudoTest;

use Ludo\Support\ServiceProvider;
use PHPUnit\Framework\TestCase;
use Throwable;

class ServiceProviderTest extends TestCase
{
    /**
     * Regression: delDBHandler()/delRedisHandler() used the null default as an array key,
     * deprecated since PHP 8.5. failOnDeprecation turns any E_DEPRECATED into a failure.
     */
    public function testDelHandlersWithoutNameResolveDefaultConnection(): void
    {
        $this->expectNotToPerformAssertions();
        $sp = ServiceProvider::getInstance();
        $sp->delDBHandler();
        $sp->delRedisHandler();
    }

    public function testDelDBHandlerDropsCachedInstance(): void
    {
        $sp = ServiceProvider::getInstance();
        try {
            $first = $sp->getDBHandler('mysql2');
        } catch (Throwable $e) {
            $this->markTestSkipped('MySQL unavailable: ' . $e->getMessage());
        }
        $this->assertSame($first, $sp->getDBHandler('mysql2'));
        $sp->delDBHandler('mysql2');
        // del only clears the local cache entry; DatabaseManager keeps its own connection cache
        $cache = new \ReflectionProperty($sp, 'db');
        $this->assertArrayNotHasKey('mysql2', $cache->getValue($sp));
        $this->assertSame($first, $sp->getDBHandler('mysql2'));
    }
}