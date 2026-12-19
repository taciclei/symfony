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
use Symfony\Component\HttpFoundation\ParameterBag;
use Symfony\Component\HttpFoundation\Request;

final class RequestFormatDispatchTest extends TestCase
{
    public function testOmittedAndExplicitDefaultsNeverBecomeRouteValues()
    {
        $request = new Request();
        foreach (['getRequestFormat', 'getPreferredFormat'] as $name) {
            $method = new ReflectionMethod(Request::class, $name);
            self::assertSame('default', $method->getParameters()[0]->getName());
            self::assertSame('html', $method->getParameters()[0]->getDefaultValue());
            self::assertSame('?string', (string) $method->getReturnType());
            self::assertSame('html', $request->$name());
            self::assertNull($request->$name(default: null));
            self::assertSame('0', $method->invokeArgs($request, ['default' => '0']));
            self::assertSame('', $request->$name('', 'extra'));
            self::assertSame("a\0b", $request->$name(default: "a\0b"));
        }
        $request->attributes->set('_format', 'json');
        self::assertSame('json', $request->getPreferredFormat());
        self::assertSame('json', $request->getRequestFormat());
    }

    public function testInheritedReadersRespectPropertyHooksAndPrivateScope()
    {
        $plain = new class(attributes: ['_format' => 'csv']) extends Request {
        };
        $hooked = new class(attributes: ['_format' => 'yaml']) extends Request {
            public array $events = [];
            private ?string $preferredFormat = 'shadow';

            public ParameterBag $attributes {
                get {
                    $this->events[] = 'attributes';

                    return $this->attributes;
                }
            }

            protected ?string $format = null {
                get {
                    $this->events[] = 'read';

                    return $this->format;
                }
                set {
                    $this->events[] = ['write', $value];
                    $this->format = $value;
                }
            }

            public function readRequestFormatScoped(): never
            {
                throw new LogicException('Called a child helper.');
            }

            public function readPreferredFormatScoped(): never
            {
                throw new LogicException('Called a child helper.');
            }
        };
        $hooked->events = [];
        self::assertSame('csv', $plain->getRequestFormat());
        self::assertSame('yaml', $hooked->getPreferredFormat());
        self::assertSame(['read', 'attributes', ['write', 'yaml'], 'read'], $hooked->events);
        $hooked->events = [];
        self::assertSame('csv', $plain->getRequestFormat());
        self::assertSame('yaml', $hooked->getPreferredFormat());
        self::assertSame([], $hooked->events);
        self::assertSame('yaml', $hooked->getRequestFormat());
        self::assertSame(['read', 'read'], $hooked->events);
    }

    public function testOnlyTheRouteKeepsFalseyFormatsWhenNegotiating()
    {
        foreach (['', '0'] as $format) {
            $request = new Request(attributes: ['_format' => $format], server: ['HTTP_ACCEPT' => 'application/xml']);
            self::assertSame($format, $request->getRequestFormat());
            self::assertSame('xml', $request->getPreferredFormat());
            self::assertSame($format, $request->getRequestFormat(null));
        }
    }

    public function testRouteReferenceStaysLiveAcrossAnAssignmentFailure()
    {
        $request = new Request(attributes: ['_format' => []]);
        $slot = null;
        Closure::bind(static function () use ($request, &$slot) {
            $request->format = &$slot;
        }, null, Request::class)();
        try {
            $request->getRequestFormat();
            self::fail('An array must fail the typed assignment.');
        } catch (TypeError $e) {
            self::assertStringContainsString('::$format', $e->getMessage());
        }
        self::assertNull($slot);
        $request->attributes->set('_format', 'csv');
        self::assertSame('csv', $request->getRequestFormat());
        self::assertSame('csv', $slot);
        $slot = 'html';
        self::assertSame('html', $request->getPreferredFormat());
    }

    public function testLazyRequestResolvesOnceAndRetainsEachCache()
    {
        $class = new ReflectionClass(Request::class);
        $calls = 0;
        $proxy = $class->newLazyProxy(static function () use (&$calls) {
            ++$calls;

            return new Request(attributes: ['_format' => 'json']);
        });
        self::assertSame(0, $calls);
        self::assertSame('json', $proxy->getPreferredFormat(null));
        $proxy->setRequestFormat('txt');
        self::assertSame('txt', $proxy->getRequestFormat());
        self::assertSame('json', $proxy->getPreferredFormat());
        self::assertSame(1, $calls);
    }
}
