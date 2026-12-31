<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\HeaderBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpCache\Store;

/** The store reads the headers of a request once for each cached entry. */
final class HttpCacheInheritedHeadersTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/symfony_rust_store_'.bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->directory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $file) {
            $file->isDir() ? rmdir($file) : unlink($file);
        }
        rmdir($this->directory);
    }

    #[DataProvider('provideLookups')]
    public function testAnOverriddenBagIsReadOncePerEntry(string $foo, ?string $expected, int $calls)
    {
        $store = new Store($this->directory);
        foreach (['one', 'two'] as $value) {
            $request = Request::create('/entry', 'GET', [], [], [], ['HTTP_FOO' => $value]);
            $store->write($request, new Response($value, 200, ['Vary' => 'Foo', 'X-Value' => $value]));
        }

        $request = Request::create('/entry');
        $bag = new class(['Foo' => $foo]) extends HeaderBag {
            public int $calls = 0;

            public function all(?string $key = null): array
            {
                null === $key && ++$this->calls;

                return parent::all($key);
            }
        };
        (new ReflectionProperty(Request::class, 'headers'))->setRawValue($request, $bag);
        $bag->calls = 0;

        $response = $store->lookup($request);
        self::assertSame($expected, $response?->headers->get('X-Value'));
        self::assertSame($calls, $bag->calls);
        $store->cleanup();
    }

    public static function provideLookups(): iterable
    {
        yield 'last entry' => ['two', 'two', 1];
        yield 'first entry' => ['one', 'one', 2];
        yield 'no entry' => ['three', null, 2];
    }
}
