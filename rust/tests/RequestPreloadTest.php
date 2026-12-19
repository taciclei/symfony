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

final class RequestPreloadTest extends TestCase
{
    public function testNestedFormatCallsKeepTheActiveRequestAndTheAttributeBag()
    {
        $other = new Request(attributes: ['_format' => 'json']);
        $request = new Request();
        $bag = new class($other) extends ParameterBag {
            public array $reads = [];

            public function __construct(private Request $other)
            {
            }

            public function get(string $key, mixed $default = null): mixed
            {
                $this->reads[] = [$key, $this->other->getRequestFormat()];

                return 1 === count($this->reads) ? null : '0';
            }
        };
        (new ReflectionProperty(Request::class, 'attributes'))->setRawValue($request, $bag);
        self::assertSame('one', $request->getRequestFormat('one'));
        self::assertSame('0', $request->getRequestFormat(null));
        self::assertSame('0', $request->getRequestFormat('three'));
        self::assertSame([['_format', 'json'], ['_format', 'json']], $bag->reads);
    }

    public function testCachedRouteReadsBothHooksEvenWhenTheSecondValueChanges()
    {
        $request = new class extends Request {
            public array $calls = [];
            protected ?string $format = null {
                get {
                    $this->calls[] = 'get';

                    return 1 === count($this->calls) ? 'csv' : null;
                }
                set {
                    $this->calls[] = 'set';
                    $this->format = $value;
                }
            }
        };
        $request->calls = [];
        self::assertSame('fallback', $request->getRequestFormat('fallback'));
        self::assertSame(['get', 'get'], $request->calls);
    }

    public function testPreferredFormatHonorsOverriddenNegotiationAfterAFalseyRoute()
    {
        $request = new class extends Request {
            public array $calls = [];
            public ?string $preferredFormat = 'shadow';

            public function getRequestFormat(?string $default = 'html'): ?string
            {
                $this->calls[] = ['format', $default];

                return '0';
            }

            public function getAcceptableContentTypes(): array
            {
                $this->calls[] = 'accept';

                return ['application/json'];
            }
        };
        self::assertSame('json', $request->getPreferredFormat());
        self::assertSame('json', $request->getPreferredFormat(null));
        self::assertSame([['format', null], 'accept'], $request->calls);
        self::assertSame('shadow', $request->preferredFormat);
    }

    public function testThrowingDefaultHookDoesNotReadTheExplicitLocale()
    {
        $request = new class extends Request {
            public array $calls = [];
            public ?Throwable $failure = null;
            protected string $defaultLocale = 'en' {
                set {
                    $this->calls[] = ['write', $value];
                    if ($this->failure) {
                        throw $this->failure;
                    }
                    $this->defaultLocale = $value;
                }
            }
            protected ?string $locale = null {
                get {
                    $this->calls[] = 'read';

                    return '';
                }
            }

            private function writeDefaultLocaleScoped(): never
            {
                throw new LogicException('A private child method cannot replace the parent writer.');
            }
        };
        $request->calls = [];
        $request->failure = new LogicException('Stop here.');
        try {
            $request->setDefaultLocale('fr');
            self::fail('Expected the hook to throw.');
        } catch (LogicException $exception) {
            self::assertSame($request->failure, $exception);
        }
        self::assertSame([['write', 'fr']], $request->calls);
        $request->failure = null;
        $request->setDefaultLocale('de');
        self::assertSame([['write', 'fr'], ['write', 'de'], 'read'], $request->calls);
        self::assertSame('de', $request->getDefaultLocale());
    }

    public function testFirstClassCallablesAndReflectionKeepTheirOwnReceiver()
    {
        $first = new Request(attributes: ['_format' => 'json']);
        $second = new Request(attributes: ['_format' => 'xml']);
        $route = $first->getRequestFormat(...);
        $preferred = (new ReflectionMethod(Request::class, 'getPreferredFormat'))->getClosure($second);
        $set = (new ReflectionMethod(Request::class, 'setLocale'))->getClosure($first);
        $default = $second->setDefaultLocale(...);
        $saved = extension_loaded('intl') ? Locale::getDefault() : null;
        try {
            foreach (['de_DE', 'fr_CA', 'en_GB'] as $locale) {
                $set(locale: 'it_IT');
                $default(locale: $locale);
                self::assertSame('it_IT', $first->getLocale());
                self::assertSame($locale, $second->getLocale());
                self::assertSame('xml', $preferred(default: null));
                self::assertSame('json', $route(default: 'csv'));
            }
        } finally {
            if (null !== $saved) {
                Locale::setDefault($saved);
            }
        }
    }

    public function testCallingAnAdapterFromAnUnrelatedScopeDoesNotTouchARequest()
    {
        $request = new class extends Request {
            public function inspect(): array
            {
                if (extension_loaded('symfony_rust')) {
                    symfony_rust_locale_write();
                    symfony_rust_locale_write_default();

                    return [symfony_rust_route_resolve('first'), symfony_rust_preferred_resolve('second')];
                }

                return [null, null];
            }
        };
        $request->attributes->set('_format', 'json');
        self::assertSame('json', $request->getRequestFormat());
        self::assertSame([null, null], $request->inspect());
        self::assertSame('en', $request->getLocale());
        self::assertSame('en', $request->getDefaultLocale());
        self::assertSame('json', $request->getPreferredFormat(null));
        self::assertSame([null, null], $request->inspect());
    }
}
