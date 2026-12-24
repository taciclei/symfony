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
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

final class ResponseAssignmentTest extends TestCase
{
    private static function reason(Response $response): string
    {
        return (new ReflectionProperty(Response::class, 'statusText'))->getValue($response);
    }

    public function testNativeMethodsPreserveThePublicContract()
    {
        $response = new JsonResponse();
        $internal = extension_loaded('symfony_rust') && !ini_get('opcache.preload');
        foreach (['getStatusCode' => 'int', 'setStatusCode' => 'static'] as $name => $type) {
            $method = new ReflectionMethod($response, $name);
            self::assertSame(Response::class, $method->getDeclaringClass()->getName());
            self::assertSame($internal, $method->isInternal());
            self::assertTrue($method->isPublic());
            self::assertFalse($method->isFinal());
            self::assertSame($type, (string) $method->getReturnType());
            self::assertStringContainsString('@final', $method->getDocComment());
        }
        [$code, $text] = $method->getParameters();
        self::assertSame(['code', 'int', false], [$code->getName(), (string) $code->getType(), $code->isOptional()]);
        self::assertSame(['text', '?string', null], [$text->getName(), (string) $text->getType(), $text->getDefaultValue()]);
        self::assertSame('Parameter #1 [ <optional> ?string $text = NULL ]', (string) $text);
        self::assertSame($response, $method->getClosure($response)(text: 'new', code: 201));
        self::assertSame(201, $response->getStatusCode('ignored'));
        self::assertSame('new', self::reason($response));
    }

    public function testEachCodeUsesTheCurrentTableAndReturnsItsReceiver()
    {
        $saved = Response::$statusTexts;
        try {
            foreach ([new Response(), new JsonResponse()] as $response) {
                for ($code = 100; $code < 600; ++$code) {
                    self::assertSame($response, $response->setStatusCode($code));
                    self::assertSame($code, $response->getStatusCode());
                    self::assertSame(Response::$statusTexts[$code] ?? 'unknown status', self::reason($response));
                }
                foreach (["a\0b\xff", '', '0', str_repeat('b', 4096)] as $text) {
                    Response::$statusTexts[298] = $text;
                    $response->setStatusCode(298, null);
                    Response::$statusTexts[298] = 'replaced';
                    self::assertSame($text, self::reason($response));
                    $response->setStatusCode(298, $text, 'extra');
                    self::assertSame($text, self::reason($response));
                    self::assertSame('replaced', self::reason($response->setStatusCode(298)));
                }
                Response::$statusTexts[298] = null;
                self::assertSame('unknown status', self::reason($response->setStatusCode(298)));
            }
        } finally {
            Response::$statusTexts = $saved;
        }
    }

    public function testInvalidCodeIsPublishedBeforeThrowingAndTextIsUntouched()
    {
        $response = new Response();
        foreach ([\PHP_INT_MIN, -1, 0, 99, 600, 700, \PHP_INT_MAX] as $code) {
            try {
                $response->setStatusCode($code, 'not published');
                self::fail('An invalid code must fail.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame(sprintf('The HTTP status code "%s" is not valid.', $code), $exception->getMessage());
            }
            self::assertSame($code, $response->getStatusCode());
            self::assertSame('OK', self::reason($response));
        }
        self::assertSame('Created', self::reason($response->setStatusCode(201)));
    }

    public function testAliasesRemainLiveAcrossReadsAndWrites()
    {
        $response = new Response();
        $bind = Closure::bind(static function (Response $target, &$code, &$text) {
            $target->statusCode = &$code;
            $target->statusText = &$text;
        }, null, Response::class);
        $code = 202;
        $text = 'original';
        $bind($response, $code, $text);
        self::assertSame(202, $response->getStatusCode());
        $response->setStatusCode(203, 'saved');
        self::assertSame([203, 'saved'], [$code, $text]);
        $code = 304;
        $text = 'changed';
        self::assertSame([304, 'changed'], [$response->getStatusCode(), self::reason($response)]);
        $copy = clone $response;
        $copy->setStatusCode(404);
        self::assertSame([404, 'Not Found'], [$response->getStatusCode(), $text]);
    }

    public function testWeakArgumentConversionPrecedesBothWrites()
    {
        $response = new Response();
        $value = new class($response) implements Stringable {
            public function __construct(private Response $response)
            {
            }

            public function __toString(): string
            {
                return 'before='.$this->response->getStatusCode();
            }
        };
        $response->setStatusCode('299', $value);
        self::assertSame([299, 'before=200'], [$response->getStatusCode(), self::reason($response)]);
        $response->setStatusCode(204.0, 0);
        self::assertSame('0', self::reason($response));
        foreach ([[null], [[]], [200, []], ['bad', $value]] as $arguments) {
            try {
                $response->setStatusCode(...$arguments);
                self::fail('The argument should be rejected.');
            } catch (TypeError $exception) {
                self::assertStringContainsString('Response::setStatusCode()', $exception->getMessage());
            }
            self::assertSame([204, '0'], [$response->getStatusCode(), self::reason($response)]);
        }
    }

    public function testSuspendedConversionObservesTheCurrentReceiver()
    {
        $response = new JsonResponse();
        $value = new class implements Stringable {
            public function __toString(): string
            {
                return Fiber::suspend('paused');
            }
        };
        $fiber = new Fiber(static fn () => $response->setStatusCode(202, $value));
        self::assertSame('paused', $fiber->start());
        self::assertSame(200, $response->getStatusCode());
        $response->setStatusCode(201);
        self::assertSame('Created', self::reason($response));
        $fiber->resume('resumed');
        self::assertSame($response, $fiber->getReturn());
        self::assertSame([202, 'resumed'], [$response->getStatusCode(), self::reason($response)]);
    }

    public function testValidatorAndReasonHooksRunOnInheritedWrites()
    {
        $response = new class extends JsonResponse {
            public array $seen = [];
            protected string $statusText {
                set => '['.$value.']';
            }

            public function isInvalid(): bool
            {
                $this->seen[] = $this->getStatusCode();

                return 600 !== $this->statusCode && parent::isInvalid();
            }
        };
        $response->setStatusCode(600, 'permitted');
        self::assertSame([200, 600], $response->seen);
        self::assertSame('[permitted]', self::reason($response));
    }

    public function testHookedStatusAndPrivateHelpersOnAChild()
    {
        $response = new class extends Response {
            public array $reads = [];
            protected int $statusCode {
                get {
                    $this->reads[] = $this->statusCode;

                    return $this->statusCode;
                }
                set => $value + 1;
            }

            private function readStatusCodeScoped(): never
            {
                throw new LogicException('Wrong scope.');
            }

            private function writeStatusCodeScoped(): never
            {
                throw new LogicException('Wrong scope.');
            }
        };
        $response->reads = [];
        self::assertSame(201, $response->getStatusCode());
        self::assertSame([201], $response->reads);
        $response->setStatusCode(203);
        self::assertSame(204, $response->getStatusCode());
        self::assertSame('Non-Authoritative Information', self::reason($response));
    }

    public function testLazyInitializationAndRecoveryAfterUnset()
    {
        $reflection = new ReflectionClass(Response::class);
        $calls = 0;
        $lazy = $reflection->newLazyGhost(static function (Response $response) use (&$calls) {
            ++$calls;
            $response->__construct('', 202);
        });
        self::assertSame(202, $lazy->getStatusCode());
        self::assertSame(1, $calls);
        $reset = Closure::bind(static function (Response $response) {
            unset($response->statusCode, $response->statusText);
        }, null, Response::class);
        $reset($lazy);
        try {
            $lazy->getStatusCode();
            self::fail('An unset status must fail.');
        } catch (Error $exception) {
            self::assertStringContainsString('Response::$statusCode must not be accessed before initialization', $exception->getMessage());
        }
        self::assertSame(301, $lazy->setStatusCode(301)->getStatusCode());
        self::assertSame('Moved Permanently', self::reason($lazy));
    }
}
