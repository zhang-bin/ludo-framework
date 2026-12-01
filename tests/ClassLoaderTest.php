<?php

namespace LudoTest;

use Ludo\Support\ClassLoader;
use PHPUnit\Framework\TestCase;


class ClassLoaderTest extends TestCase
{
    public function testAddDirectory()
    {
        ClassLoader::addDirectories('src/Ludo/');
        $this->assertSame('Foo/Bar.php', ClassLoader::normalizeClass('Foo\Bar'));
        $this->assertSame('Foo/Bar.php', ClassLoader::normalizeClass('\Foo\Bar'));
    }
}