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
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\ServerBag;

final class NetworkFallbackTest extends TestCase
{
    protected function tearDown(): void
    {
        Request::setTrustedProxies([], -1);
    }

    public function testTheBasePathReadsTheBaseUrlOnce()
    {
        $bag = new class(['REMOTE_ADDR' => '127.0.0.1', 'SCRIPT_NAME' => '/a/app.php', 'SCRIPT_FILENAME' => '/www/a/app.php', 'REQUEST_URI' => '/a/app.php/b']) extends ServerBag {
            public array $reads = [];

            public function get(string $key, mixed $default = null): mixed
            {
                $this->reads[] = $key;

                return parent::get($key, $default);
            }
        };
        $request = new Request();
        (new ReflectionProperty(Request::class, 'server'))->setRawValue($request, $bag);
        self::assertSame('/a/app.php', $request->getBaseUrl());
        $bag->reads = [];
        $request->getBaseUrl();
        $expected = [...$bag->reads, 'SCRIPT_FILENAME'];
        $bag->reads = [];
        self::assertSame('/a', $request->getBasePath());
        self::assertSame($expected, $bag->reads);
    }

    #[DataProvider('prefixLists')]
    public function testTheFirstPrefixOfAListIsUsed(string $header, array $values, string $expected)
    {
        Request::setTrustedProxies(['127.0.0.1'], Request::HEADER_X_FORWARDED_PREFIX);
        for ($i = 0; $i < 3; ++$i) {
            $request = new Request([], [], [], [], [], ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_PREFIX' => $header]);
            self::assertSame($expected, $request->getBaseUrl());
            self::assertSame($expected, $request->getBaseUrl());
            self::assertSame(["32\0$header\0\0" => $values], (new ReflectionProperty(Request::class, 'trustedValuesCache'))->getValue($request));
        }
    }

    public static function prefixLists(): iterable
    {
        yield ['/a, /b', ['/a', '/b'], '/a'];
        yield [' /a/ ,,/b', ['/a/', '', '/b'], '/a'];
        yield [',/b', ['', '/b'], ''];
        yield ['//host, /b', ['//host', '/b'], ''];
        yield ['/é', ['/é'], '/é'];
        yield [$long = str_repeat('/ab', 200), [$long], $long];
    }

    public function testANamespacedTrimFunctionIsCalledForThePrefix()
    {
        $script = <<<'PHP'
            namespace Symfony\Component\HttpFoundation;
            require $argv[1];
            function rtrim(string $value, string $characters) { return '/namespaced'; }
            Request::setTrustedProxies(['127.0.0.1'], Request::HEADER_X_FORWARDED_PREFIX);
            for ($i = 0; $i < 3; ++$i) {
                echo (new Request([], [], [], [], [], ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_PREFIX' => '/api/']))->getBaseUrl();
            }
            PHP;
        $extension = extension_loaded('symfony_rust') ? ['-d', 'extension='.getenv('SYMFONY_RUST_TEST_EXTENSION')] : [];
        $process = proc_open([\PHP_BINARY, '-n', ...$extension, '-r', $script, __DIR__.'/../test-runtime/vendor/autoload.php'], [1 => ['pipe', 'w']], $pipes);
        self::assertSame('/namespaced/namespaced/namespaced', stream_get_contents($pipes[1]));
        self::assertSame(0, proc_close($process));
    }
}
