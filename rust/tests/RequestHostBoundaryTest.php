<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class RequestHostBoundaryTest extends TestCase
{
    protected function tearDown(): void
    {
        Request::setTrustedHosts([]);
    }

    public function testHostPatternConversionRetainsOrderAndNativeSelection()
    {
        $calls = [];
        $pattern = new class($calls) implements Stringable {
            public function __construct(private array &$calls)
            {
            }

            public function __toString(): string
            {
                $this->calls[] = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

                return '^EXAMPLE\\.COM$';
            }
        };
        Request::setTrustedHosts(['named' => $pattern, 7 => '^other\\.test$']);
        self::assertSame(['named' => '{^EXAMPLE\\.COM$}i', 7 => '{^other\\.test$}i'], Request::getTrustedHosts());
        self::assertCount(2, $calls);
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_request_hosts', $calls[0], true));
        self::assertSame('example.com', Request::create('http://example.com/')->getHost());
    }

    public function testPatternFailurePreservesPublishedPatternsAndPreviousRegexps()
    {
        Request::setTrustedHosts(['^old[.]test$']);
        $failure = new RuntimeException('Pattern conversion failed.');
        $pattern = new class($failure) implements Stringable {
            private int $calls = 0;

            public function __construct(private RuntimeException $failure)
            {
            }

            public function __toString(): string
            {
                if (2 === ++$this->calls) {
                    throw $this->failure;
                }

                return '^new[.]test$';
            }
        };
        try {
            Request::setTrustedHosts(['^literal\\.test$', $pattern]);
            self::fail('Pattern conversion must fail.');
        } catch (RuntimeException $error) {
            self::assertSame($failure, $error);
        }
        self::assertSame(['{^literal\\.test$}i', '{^new[.]test$}i'], Request::getTrustedHosts());
        self::assertSame('literal.test', Request::create('http://literal.test/')->getHost());
        self::assertSame('old.test', Request::create('http://old.test/')->getHost());
    }

    public function testHostValidationUsesNativePathAndKeepsIpv6Rules()
    {
        $seen = [];
        $host = new class($seen) implements Stringable {
            public function __construct(private array &$seen)
            {
            }

            public function __toString(): string
            {
                $this->seen = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

                return '[2001:db8::1]';
            }
        };
        $request = new Request([], [], [], [], [], ['SERVER_NAME' => $host]);
        self::assertSame('[2001:db8::1]', $request->getHost());
        self::assertSame(extension_loaded('symfony_rust'), in_array('symfony_rust_request_host', $seen, true));
        self::assertFalse((new ReflectionMethod(Request::class, 'isHostValid'))->invoke(null, '[127.0.0.1]'));
        self::assertTrue((new ReflectionMethod(Request::class, 'isHostValid'))->invoke(null, '127.0.0.1'));
    }

    public function testCompiledPatternsKeepBranchLocalCapturesAndSplitLargePatterns()
    {
        $patterns = ['^(x)\\1\\.test$', '^(a)(b)\\2\\.test$', '^(?-i:Case)\\.test$'];
        for ($i = 0; $i < 5000; ++$i) {
            $patterns[] = '^h'.$i.'[.]test$';
        }
        Request::setTrustedHosts($patterns);
        self::assertSame('xx.test', Request::create('http://xx.test/')->getHost());
        self::assertSame('abb.test', Request::create('http://abb.test/')->getHost());
        self::assertSame('h4999.test', Request::create('http://h4999.test/')->getHost());
        self::assertGreaterThan(1, count((new ReflectionProperty(Request::class, 'trustedHostsRegexps'))->getValue()));
    }
}
