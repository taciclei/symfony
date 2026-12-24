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
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpFoundation\StreamedJsonResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class ResponseStatusTest extends TestCase
{
    public function testInheritedFieldsUseTheCurrentValue()
    {
        $responses = [
            new Response(),
            new JsonResponse(),
            new RedirectResponse('/target'),
            new StreamedResponse(),
            new StreamedJsonResponse([]),
            new BinaryFileResponse(__FILE__),
            new class extends Response {
                public function getStatusCode(): int
                {
                    throw new LogicException('A predicate should read the property directly.');
                }
            },
        ];
        foreach ([103, 200, 201, 204, 301, 304, 403, 404, 418, 503] as $code) {
            foreach ($responses as $response) {
                $response->setStatusCode($code);
                self::assertFalse($response->isInvalid());
                self::assertSame($code < 200, $response->isInformational());
                self::assertSame($code >= 200 && $code < 300, $response->isSuccessful());
                self::assertSame($code >= 300 && $code < 400, $response->isRedirection());
                self::assertSame($code >= 400 && $code < 500, $response->isClientError());
                self::assertSame($code >= 500, $response->isServerError());
                self::assertSame(200 === $code, $response->isOk());
                self::assertSame(403 === $code, $response->isForbidden());
                self::assertSame(404 === $code, $response->isNotFound());
                self::assertSame(in_array($code, [204, 304], true), $response->isEmpty());
                self::assertSame(in_array($code, [201, 301], true), $response->isRedirect());
            }
        }
    }

    public function testReferencesAndInvalidStatusChangesAreVisible()
    {
        $response = new class extends Response {
            public function bind(int &$value): void
            {
                $this->statusCode = &$value;
            }
        };
        $value = 200;
        $response->bind($value);
        self::assertTrue($response->isOk());
        foreach ([\PHP_INT_MIN, -1, 0, 99, 100, 599, 600, \PHP_INT_MAX] as $value) {
            self::assertSame($value < 100 || $value >= 600, $response->isInvalid());
            self::assertSame($value >= 500 && $value < 600, $response->isServerError());
        }
        $value = 204;
        self::assertTrue($response->isEmpty());
        self::assertFalse($response->isOk());
    }

    public function testLazyResponseInitializesOnlyOnceAfterWarmup()
    {
        self::assertTrue((new StreamedResponse())->isOk());
        $calls = 0;
        $response = (new ReflectionClass(StreamedResponse::class))->newLazyGhost(static function (StreamedResponse $response) use (&$calls) {
            ++$calls;
            $response->__construct(null, 503);
        });
        self::assertSame(0, $calls);
        self::assertTrue($response->isServerError());
        self::assertFalse($response->isOk());
        self::assertSame(1, $calls);
    }

    public function testVirtualStatusKeepsShortCircuitOrderAndExceptions()
    {
        $response = new class extends Response {
            public array $values = [];
            public int $reads = 0;
            protected int $statusCode {
                get {
                    ++$this->reads;
                    $value = array_shift($this->values);

                    return $value instanceof Throwable ? throw $value : $value;
                }
            }

            public function __construct()
            {
            }
        };
        $error = new RuntimeException('Status changed.');
        $response->values = [199, 200, 300, 201, $error];
        self::assertFalse($response->isSuccessful());
        self::assertSame(1, $response->reads);
        self::assertFalse($response->isSuccessful());
        self::assertSame(3, $response->reads);
        try {
            $response->isSuccessful();
            self::fail('Expected the second read to throw.');
        } catch (RuntimeException $e) {
            self::assertSame($error, $e);
        }
        self::assertSame(5, $response->reads);
    }

    public function testRedirectReadsVirtualHeadersExactlyOnce()
    {
        $response = new class extends Response {
            public int $reads = 0;

            private function matchesStatus(string $method, ?string $location = null): bool
            {
                throw new LogicException('A subclass cannot replace the private reader.');
            }

            public ResponseHeaderBag $headers {
                get {
                    ++$this->reads;

                    return new ResponseHeaderBag(['Location' => 1 === $this->reads ? '0' : '/other']);
                }
                set => $this->headers = $value;
            }

            public function __construct()
            {
                $this->statusCode = 302;
            }
        };
        self::assertTrue($response->isRedirection());
        self::assertTrue($response->isRedirect());
        self::assertSame(0, $response->reads);
        self::assertTrue($response->isRedirect('0e1'));
        self::assertSame(1, $response->reads);
        self::assertTrue($response->isRedirect('/other'));
        self::assertSame(2, $response->reads);
    }

    public function testRedirectUsesTheFirstLocationAndThePhpComparison()
    {
        $response = new Response('', 302);
        self::assertTrue($response->isRedirect(''));
        self::assertFalse($response->isRedirect('0'));
        $response->headers->set('Location', ['01', '/next']);
        self::assertTrue($response->isRedirect(location: '1'));
        self::assertFalse($response->isRedirect('/next'));
        $response->headers->set('Location', '/changed');
        self::assertTrue($response->isRedirect('/changed'));

        $response = new Response('', 302, new class extends ResponseHeaderBag {
            public int $calls = 0;

            public function get(string $key, ?string $default = null): ?string
            {
                ++$this->calls;

                return '/override';
            }
        });
        self::assertTrue($response->isRedirect());
        self::assertSame(0, $response->headers->calls);
        self::assertTrue($response->isRedirect('/override'));
        $response->setStatusCode(304);
        self::assertFalse($response->isRedirect('/override'));
        self::assertSame(1, $response->headers->calls);
    }

    public function testSparseLocationPreservesTheWarning()
    {
        $response = new Response('', 307);
        Closure::bind(static function (ResponseHeaderBag $headers) {
            $headers->headers['location'] = [1 => '/other'];
        }, null, ResponseHeaderBag::class)($response->headers);

        $warnings = [];
        set_error_handler(static function ($level, $message) use (&$warnings) {
            $warnings[] = [$level, $message];

            return true;
        });
        try {
            self::assertFalse($response->isRedirect('/other'));
        } finally {
            restore_error_handler();
        }
        self::assertSame([[\E_WARNING, 'Undefined array key 0']], $warnings);
    }

    public function testUninitializedStatusPreservesThePropertyError()
    {
        $response = (new ReflectionClass(Response::class))->newInstanceWithoutConstructor();
        $this->expectException(Error::class);
        $this->expectExceptionMessage('Response::$statusCode must not be accessed before initialization');
        $response->isOk();
    }

    public function testStatusMethodsAreDeclaredOnResponseAndRemainCallable()
    {
        $response = new JsonResponse();
        foreach (['isInvalid', 'isInformational', 'isSuccessful', 'isRedirection', 'isClientError', 'isServerError', 'isOk', 'isForbidden', 'isNotFound', 'isEmpty'] as $name) {
            $method = new ReflectionMethod($response, $name);
            self::assertSame(Response::class, $method->getDeclaringClass()->getName());
            self::assertSame('bool', (string) $method->getReturnType());
            self::assertSame(0, $method->getNumberOfParameters());
            self::assertTrue($method->isPublic());
            self::assertFalse($method->isFinal());
            self::assertSame(extension_loaded('symfony_rust') && !ini_get('opcache.preload'), $method->isInternal());
            self::assertSame($response->$name(), $method->getClosure($response)('extra'));
        }
    }
}
