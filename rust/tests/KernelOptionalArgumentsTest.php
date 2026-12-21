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
use Symfony\Component\HttpFoundation\ParameterBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver\DefaultValueResolver;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver\SessionValueResolver;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;

final class KernelOptionalArgumentsTest extends TestCase
{
    #[DataProvider('provideDefaults')]
    public function testFallbacks(?string $type, bool $variadic, bool $declared, mixed $value, bool $nullable, array $expected)
    {
        $argument = new ArgumentMetadata('item', $type, $variadic, $declared, $value, $nullable);
        self::assertSame($expected, (new DefaultValueResolver())->resolve(new Request(), $argument));
    }

    public static function provideDefaults(): iterable
    {
        yield 'untyped without a default' => [null, false, false, null, true, []];
        yield 'a required value' => ['string', false, false, 'unused', false, []];
        yield 'typed nullable' => ['int', false, false, null, true, [null]];
        yield 'nullable variadic' => ['int', true, false, null, true, []];
        yield 'explicit false' => ['bool', false, true, false, false, [false]];
        yield 'explicit null' => [null, false, true, null, false, [null]];
        yield 'declared takes precedence' => ['int', true, true, 0, true, [0]];
        yield 'binary' => ['string', false, true, "\0\xff", true, ["\0\xff"]];
    }

    public function testDefaultArrayKeepsNestedReferences()
    {
        $value = new stdClass();
        $argument = new ArgumentMetadata('item', 'array', false, true, ['key' => &$value, 42 => 0]);
        $resolver = new DefaultValueResolver();
        $request = new Request();
        $result = $resolver->resolve($request, $argument);
        self::assertSame($value, $result[0]['key']);
        $result[0]['key'] = 'updated';
        unset($result[0][42]);
        self::assertSame('updated', $value);
        self::assertSame([['key' => 'updated', 42 => 0]], $resolver->resolve($request, $argument));
    }

    public function testVirtualMetadataStopsAfterTheDeclaredValue()
    {
        $argument = new class('item', null, false, false, null) extends ArgumentMetadata {
            public array $calls = [];

            public function hasDefaultValue(): bool
            {
                $this->calls[] = __FUNCTION__;

                return true;
            }

            public function getDefaultValue(): mixed
            {
                $this->calls[] = __FUNCTION__;

                return $this;
            }

            public function getType(): ?string
            {
                throw new LogicException('Unexpected type lookup.');
            }
        };
        self::assertSame([$argument], (new DefaultValueResolver())->resolve(new Request(), $argument));
        self::assertSame(['hasDefaultValue', 'getDefaultValue'], $argument->calls);
    }

    public function testLazyMetadataAndObjectLifetime()
    {
        $object = new stdClass();
        $ref = WeakReference::create($object);
        $metadata = (new ReflectionClass(ArgumentMetadata::class))->newLazyGhost(static function (ArgumentMetadata $value) use ($object) {
            $value->__construct('item', 'object', false, true, $object);
        });
        $resolver = new DefaultValueResolver();
        $result = $resolver->resolve(new Request(), $metadata);
        self::assertSame([$object], $result);
        unset($metadata, $object, $result);
        gc_collect_cycles();
        self::assertNull($ref->get());
    }

    public function testAttributeShadowsADeferredFactoryEvenWhenNull()
    {
        $count = 0;
        $session = new Session(new MockArraySessionStorage());
        $request = new Request(attributes: ['item' => null]);
        $request->setSessionFactory(static function () use (&$count, $session) {
            ++$count;

            return $session;
        });
        $argument = new ArgumentMetadata('item', SessionInterface::class, false, false, null);
        $resolver = new SessionValueResolver();
        self::assertSame([], $resolver->resolve($request, $argument));
        self::assertSame(0, $count);
        $request->attributes->remove('item');
        self::assertSame([$session], $resolver->resolve($request, $argument));
        self::assertSame([$session], $resolver->resolve($request, $argument));
        self::assertSame(1, $count);
    }

    public function testVirtualSessionReadsAreSeparate()
    {
        $first = new Session(new MockArraySessionStorage());
        $second = new Session(new MockArraySessionStorage());
        $request = new class extends Request {
            public array $sessions = [];

            public function getSession(): SessionInterface
            {
                return array_shift($this->sessions);
            }
        };
        $request->setSession($first);
        $request->sessions = [$first, $second];
        $argument = new ArgumentMetadata('item', Session::class, false, false, null);
        self::assertSame([$second], (new SessionValueResolver())->resolve($request, $argument));
        self::assertSame([], $request->sessions);
    }

    public function testAttributeLookupCanReplaceTheSession()
    {
        $request = new Request();
        $request->setSession(new Session(new MockArraySessionStorage()));
        $replacement = new Session(new MockArraySessionStorage());
        $bag = new class($request, $replacement) extends ParameterBag {
            public function __construct(private Request $request, private SessionInterface $session)
            {
                parent::__construct();
            }

            public function has(string $key): bool
            {
                $this->request->setSession($this->session);

                return false;
            }
        };
        (new ReflectionProperty(Request::class, 'attributes'))->setRawValue($request, $bag);
        $argument = new ArgumentMetadata('item', SessionInterface::class, false, false, null);
        self::assertSame([$replacement], (new SessionValueResolver())->resolve($request, $argument));
    }

    public function testAutoloadHappensBeforeAttributeLookup()
    {
        $request = new Request();
        $request->setSession(new Session(new MockArraySessionStorage()));
        $alias = __CLASS__.'AutoloadedSession';
        $autoload = static function (string $class) use ($request, $alias) {
            if ($class === $alias) {
                $request->attributes->set('item', null);
                class_alias(Session::class, $alias);
            }
        };
        spl_autoload_register($autoload);
        try {
            $argument = new ArgumentMetadata('item', $alias, false, false, null);
            $resolver = new SessionValueResolver();
            self::assertSame([], $resolver->resolve($request, $argument));
            self::assertTrue($request->attributes->has('item'));
            $request->attributes->remove('item');
            self::assertSame([$request->getSession()], $resolver->resolve($request, $argument));
        } finally {
            spl_autoload_unregister($autoload);
        }
    }
}
