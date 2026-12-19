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

final class RequestLocaleDispatchTest extends TestCase
{
    private ?string $saved = null;

    protected function setUp(): void
    {
        if (extension_loaded('intl')) {
            $this->saved = Locale::getDefault();
        }
    }

    protected function tearDown(): void
    {
        if (null !== $this->saved) {
            Locale::setDefault($this->saved);
        }
    }

    public function testTheSettersKeepTheRequestContract()
    {
        $request = new class extends Request {
        };
        foreach (['setDefaultLocale', 'setLocale'] as $name) {
            $method = new ReflectionMethod($request, $name);
            self::assertSame(Request::class, $method->getDeclaringClass()->getName());
            self::assertSame('void', (string) $method->getReturnType());
            self::assertTrue($method->isPublic());
            self::assertFalse($method->isFinal());
            self::assertSame(1, $method->getNumberOfRequiredParameters());
            self::assertSame(1, $method->getNumberOfParameters());
            self::assertSame('locale', $method->getParameters()[0]->getName());
            self::assertSame('string', (string) $method->getParameters()[0]->getType());
            self::assertSame(extension_loaded('symfony_rust') && !ini_get('opcache.preload'), $method->isInternal());
            $method->invokeArgs($request, ['locale' => 'de_DE']);
            self::assertSame('de_DE', $request->getLocale());
        }
    }

    public function testARepeatedWriteRestoresTheProcessLocale()
    {
        $first = new Request();
        $second = new Request();
        $first->setDefaultLocale('fr_CA');
        $second->setLocale('it_IT');
        $first->setDefaultLocale('fr_CA');
        self::assertSame('fr_CA', $first->getLocale());
        $this->assertActiveLocale('fr_CA');
        $first->setLocale('en_US');
        $second->setLocale('it_IT');
        $first->setDefaultLocale('de_DE');
        self::assertSame('de_DE', $first->getDefaultLocale());
        self::assertSame('en_US', $first->getLocale());
        $this->assertActiveLocale('it_IT');
        $first->setLocale('en_US');
        $this->assertActiveLocale('en_US');
    }

    public function testAReferencedLocaleKeepsItsAliasAndAnExplicitEmptyValue()
    {
        $request = new Request();
        $current = '';
        $default = 'en';
        Closure::bind(static function () use ($request, &$current, &$default) {
            $request->locale = &$current;
            $request->defaultLocale = &$default;
        }, null, Request::class)();
        $request->setDefaultLocale('it_IT');
        self::assertSame('it_IT', $default);
        self::assertSame('', $current);
        self::assertSame('', $request->getLocale());
        $current = null;
        $request->setDefaultLocale('pt_BR');
        self::assertSame('pt_BR', $request->getLocale());
        $this->assertActiveLocale('pt_BR');
        $request->setLocale('de_DE');
        self::assertSame('de_DE', $current);
        $this->assertActiveLocale('de_DE');
    }

    public function testAnExplicitWriteActivatesTheInputAfterTheHook()
    {
        $request = new class extends Request {
            public array $writes = [];
            protected ?string $locale = null {
                set {
                    $this->writes[] = $value;
                    $this->locale = 'stored';
                }
            }

            private function writeLocaleScoped(string $locale): void
            {
                throw new LogicException('A subclass cannot replace the scoped setter.');
            }
        };
        $request->setLocale('fr_CA');
        self::assertSame(['fr_CA'], $request->writes);
        self::assertSame('stored', $request->getLocale());
        $this->assertActiveLocale('fr_CA');
        $request->setDefaultLocale('ja_JP');
        $this->assertActiveLocale('fr_CA');
    }

    public function testCoercionPrecedesTheWriteAndThrowsBeforeChangingTheRequest()
    {
        $request = new Request();
        $string = new class($request) implements Stringable {
            public function __construct(private Request $request)
            {
            }

            public function __toString(): string
            {
                $this->request->setLocale('fr_CA');

                return 'ja_JP';
            }
        };
        $request->setDefaultLocale($string);
        self::assertSame('fr_CA', $request->getLocale());
        self::assertSame('ja_JP', $request->getDefaultLocale());
        $this->assertActiveLocale('fr_CA');
        $error = new RuntimeException('Locale conversion failed.');
        $bad = new class($error) implements Stringable {
            public function __construct(private Throwable $error)
            {
            }

            public function __toString(): string
            {
                throw $this->error;
            }
        };
        foreach (['setLocale', 'setDefaultLocale'] as $name) {
            try {
                $request->$name($bad);
                self::fail('The exception must escape the setter.');
            } catch (RuntimeException $e) {
                self::assertSame($error, $e);
            }
            self::assertSame('fr_CA', $request->getLocale());
            self::assertSame('ja_JP', $request->getDefaultLocale());
        }
    }

    public function testNullAndMissingArgumentsKeepThePublicErrorAndCallSite()
    {
        $request = new Request();
        foreach (['setLocale', 'setDefaultLocale'] as $name) {
            foreach ([null, [], new stdClass()] as $argument) {
                try {
                    $line = __LINE__ + 1;
                    $request->$name($argument);
                    self::fail('The invalid argument must be rejected.');
                } catch (TypeError $e) {
                    self::assertSame(sprintf('%s::%s(): Argument #1 ($locale) must be of type string, %s given, called in %s on line %d', Request::class, $name, get_debug_type($argument), __FILE__, $line), $e->getMessage());
                }
            }
            try {
                $line = __LINE__ + 1;
                $request->$name();
                self::fail('The missing argument must be rejected.');
            } catch (ArgumentCountError $e) {
                self::assertSame(sprintf('Too few arguments to function %s::%s(), 0 passed in %s on line %d and exactly 1 expected', Request::class, $name, __FILE__, $line), $e->getMessage());
            }
            $number = 123;
            call_user_func_array([$request, $name], [&$number, 'extra']);
            self::assertSame(123, $number);
            self::assertSame('123', $request->getLocale());
        }
    }

    public function testAProxyPublishesIntoTheInitializedRequestOnce()
    {
        $target = new Request();
        $calls = 0;
        $proxy = (new ReflectionClass(Request::class))->newLazyProxy(static function () use ($target, &$calls) {
            ++$calls;

            return $target;
        });
        $proxy->setDefaultLocale('pt_BR');
        $proxy->setLocale('de_DE');
        self::assertSame(1, $calls);
        self::assertSame('pt_BR', $target->getDefaultLocale());
        self::assertSame('de_DE', $target->getLocale());
        $this->assertActiveLocale('de_DE');
    }

    private function assertActiveLocale(string $expected): void
    {
        if (null !== $this->saved) {
            self::assertSame($expected, Locale::getDefault());
        }
    }
}
