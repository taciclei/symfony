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

final class RequestOverrideListTest extends TestCase
{
    private ?array $previous;

    protected function setUp(): void
    {
        $this->previous = Request::getAllowedHttpMethodOverride();
    }

    protected function tearDown(): void
    {
        Request::setAllowedHttpMethodOverride($this->previous);
    }

    public function testSparseKeysAndReferencesSurvivePublication()
    {
        $method = 'PATCH';
        $methods = ['first' => 'PUT', -5 => &$method, 'gone' => 'GET', 17 => "TRACE\0", 19 => 'head'];
        unset($methods['gone']);
        Request::setAllowedHttpMethodOverride($methods);
        $method = 'DELETE';

        self::assertSame($methods, Request::getAllowedHttpMethodOverride());
        self::assertSame('DELETE', Request::getAllowedHttpMethodOverride()[-5]);
        Request::setAllowedHttpMethodOverride([]);
        self::assertSame([], Request::getAllowedHttpMethodOverride());
        Request::setAllowedHttpMethodOverride(null);
        self::assertNull(Request::getAllowedHttpMethodOverride());
    }

    public function testForbiddenMethodDoesNotReplacePreviousList()
    {
        Request::setAllowedHttpMethodOverride(['PATCH']);
        foreach (['GET', 'HEAD', 'CONNECT', 'TRACE'] as $invalid) {
            try {
                Request::setAllowedHttpMethodOverride([false, 'POST', 0, null, 'duplicate' => $invalid]);
                self::fail('Invalid method accepted.');
            } catch (InvalidArgumentException $e) {
                self::assertSame('The HTTP methods "GET", "HEAD", "CONNECT", and "TRACE" cannot be overridden.', $e->getMessage());
                self::assertSame(['PATCH'], Request::getAllowedHttpMethodOverride());
            }
        }
    }

    public function testConversionAfterForbiddenMethodCanReenterTheSetter()
    {
        $item = new class implements Stringable {
            public int $calls = 0;

            public function __toString(): string
            {
                ++$this->calls;
                Request::setAllowedHttpMethodOverride(['PUT']);

                return 'PUT';
            }
        };
        Request::setAllowedHttpMethodOverride(['POST']);
        try {
            Request::setAllowedHttpMethodOverride(['GET', $item]);
            self::fail('Invalid method accepted.');
        } catch (InvalidArgumentException) {
            self::assertGreaterThan(0, $item->calls);
            self::assertSame(['PUT'], Request::getAllowedHttpMethodOverride());
        }
    }

    public function testConversionExceptionTakesPrecedenceOverValidation()
    {
        $item = new class implements Stringable {
            public function __toString(): string
            {
                throw new LogicException('method conversion failed');
            }
        };
        Request::setAllowedHttpMethodOverride(['PATCH']);
        try {
            Request::setAllowedHttpMethodOverride(['TRACE', $item]);
            self::fail('The exception was lost.');
        } catch (LogicException $e) {
            self::assertSame('method conversion failed', $e->getMessage());
            self::assertSame(['PATCH'], Request::getAllowedHttpMethodOverride());
        }
    }
}
