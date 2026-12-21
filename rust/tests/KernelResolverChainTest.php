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
use Psr\Container\ContainerInterface;
use Symfony\Component\HttpFoundation\ParameterBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\ValueResolver;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver\RequestAttributeValueResolver;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver\RequestValueResolver;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver\TraceableValueResolver;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadataFactory;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadataFactoryInterface;
use Symfony\Component\HttpKernel\Exception\NearMissValueResolverException;
use Symfony\Component\Stopwatch\Stopwatch;

final class KernelResolverChainTest extends TestCase
{
    public function testTheRequestUsesTheSecondResolverOnlyWhenTheAttributeIsMissing()
    {
        $request = new Request(attributes: ['id' => '003', 'active' => 'yes']);
        $controller = static fn (int $id, ?Request $current, bool $active) => null;
        $resolver = new ArgumentResolver();
        self::assertSame([3, $request, true], $resolver->getArguments($request, $controller));
        $request->attributes->set('current', null);
        self::assertSame([3, null, true], $resolver->getArguments($request, $controller));
        $request->attributes->set('current', $other = new Request());
        self::assertSame([3, $other, true], $resolver->getArguments($request, $controller));
        $request->attributes->remove('current');
        $custom = new ResolverChainSource();
        $resolver = new ArgumentResolver(null, [new RequestAttributeValueResolver(), $custom, new RequestValueResolver()]);
        self::assertSame([3, 'custom', true], $resolver->getArguments($request, $controller));
        self::assertSame(['current'], $custom->calls);
    }

    public function testOnlyTheFirstMissSkipsTheAttributeResolver()
    {
        $request = new Request(attributes: ['id' => '07', 'name' => 'old']);
        $source = new class implements ValueResolverInterface {
            public array $calls = [];

            public function resolve(Request $request, ArgumentMetadata $argument): iterable
            {
                $this->calls[] = $argument->getName();
                $request->attributes->set('name', 'new');
                yield 'custom';
            }
        };
        $resolver = new ArgumentResolver(null, [new RequestAttributeValueResolver(), $source]);
        $controller = static fn (int $id, $missing, $name, $other) => null;
        foreach ([1, 2] as $i) {
            $request->attributes->set('name', 'old');
            self::assertSame([7, 'custom', 'new', 'custom'], $resolver->getArguments($request, $controller));
        }
        self::assertSame(['missing', 'other', 'missing', 'other'], $source->calls);
    }

    public function testAConversionCanChangeTheFollowingArgument()
    {
        $request = new Request(attributes: ['id' => '13', 'name' => 'old']);
        $request->attributes->set('label', new class($request) implements Stringable {
            public int $calls = 0;

            public function __construct(private Request $request)
            {
            }

            public function __toString(): string
            {
                $this->request->attributes->set('name', 'after'.++$this->calls);

                return 'title';
            }
        });
        $resolver = new ArgumentResolver();
        $controller = static fn (int $id, string $label, $name) => null;
        self::assertSame([13, 'title', 'after1'], $resolver->getArguments($request, $controller));
        self::assertSame([13, 'title', 'after2'], $resolver->getArguments($request, $controller));
    }

    public function testFactoryAndVirtualMethodsStayObservable()
    {
        $request = new Request();
        $meta = new class('value', null, false, false, null) extends ArgumentMetadata {
            public array $calls = [];

            public function isVariadic(): bool
            {
                $this->calls[] = 'isVariadic';

                return false;
            }

            public function getName(): string
            {
                $this->calls[] = 'name';

                return 'number';
            }

            public function getType(): ?string
            {
                $this->calls[] = 'type';

                return 'int';
            }
        };
        $factory = new class($request, $meta) implements ArgumentMetadataFactoryInterface {
            public array $calls = [];

            public function __construct(private Request $request, private ArgumentMetadata $meta)
            {
            }

            public function createArgumentMetadata(string|object|array $controller, ?ReflectionFunctionAbstract $reflector = null): array
            {
                $this->calls[] = [$controller, $reflector];
                $this->request->attributes->set('number', '04');

                return [new ArgumentMetadata('number', null, false, false, null), $this->meta];
            }
        };
        $resolver = new ArgumentResolver($factory);
        $controller = static fn () => null;
        $reflection = new ReflectionFunction($controller);
        self::assertSame(['04', 4], $resolver->getArguments($request, $controller, $reflection));
        self::assertSame([[$controller, $reflection]], $factory->calls);
        self::assertSame(['isVariadic', 'name', 'type'], $meta->calls);
    }

    public function testDecoratedAndNamedResolversKeepTheirPriority()
    {
        $request = new Request(attributes: ['id' => 'attribute']);
        $source = new ResolverChainSource();
        $decorated = new TraceableValueResolver($source, new Stopwatch());
        $controller = static fn ($id) => null;
        foreach ([[$decorated, new RequestAttributeValueResolver()], ['first' => $source], new ArrayIterator([$source])] as $chain) {
            self::assertSame(['custom'], (new ArgumentResolver(null, $chain))->getArguments($request, $controller));
        }

        $named = new class($source) implements ContainerInterface {
            public function __construct(private ValueResolverInterface $source)
            {
            }

            public function has(string $id): bool
            {
                return 'source' === $id;
            }

            public function get(string $id): ValueResolverInterface
            {
                return $this->source;
            }
        };
        $resolver = new ArgumentResolver(null, [new RequestAttributeValueResolver(), $source], $named);
        self::assertSame(['custom'], $resolver->getArguments($request, static fn (#[ValueResolver('source')] $id) => null));
        self::assertSame(['custom'], $resolver->getArguments($request, static fn (#[ValueResolver(RequestAttributeValueResolver::class, disabled: true)] $id) => null));
        self::assertSame(array_fill(0, 5, 'id'), $source->calls);
    }

    public function testNearMissAndGeneratorCleanupAfterPartialResolution()
    {
        $request = new Request(attributes: ['id' => 5]);
        $source = new class implements ValueResolverInterface {
            public array $calls = [];

            public function resolve(Request $request, ArgumentMetadata $argument): iterable
            {
                try {
                    $this->calls[] = $argument->getName();
                    if ('missing' === $argument->getName()) {
                        throw new NearMissValueResolverException('no match');
                    }
                    yield 'first';
                    yield 'second';
                } finally {
                    $this->calls[] = 'finally';
                }
            }
        };
        $resolver = new ArgumentResolver(null, [new RequestAttributeValueResolver(), $source, new ResolverChainSource()]);
        self::assertSame([5, 'custom', 'first', 'second'], $resolver->getArguments($request, static fn ($id, $missing, ...$rest) => null));
        self::assertSame(['missing', 'finally', 'rest', 'finally'], $source->calls);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('must yield at most one value');
        $resolver->getArguments($request, static fn ($id, $extra) => null);
    }

    public function testCustomBagsAndReferencesKeepPhpReadSemantics()
    {
        $request = new Request();
        $request->attributes = new class extends ParameterBag {
            public array $lookups = [];

            public function has(string $key): bool
            {
                $this->lookups[] = $key;

                return true;
            }

            public function get(string $key, mixed $default = null): mixed
            {
                return $key;
            }
        };
        $controller = static fn ($left, $right) => null;
        $resolver = new ArgumentResolver();
        self::assertSame(['left', 'right'], $resolver->getArguments($request, $controller));
        self::assertSame(['left', 'right'], $request->attributes->lookups);
        $value = 12;
        $request->attributes = new ParameterBag(['left' => &$value, 'right' => &$value]);
        $first = $resolver->getArguments($request, $controller);
        $value = 27;
        self::assertSame([12, 12], $first);
        self::assertNull(ReflectionReference::fromArrayElement($first, 0));
        self::assertSame([27, 27], $resolver->getArguments($request, $controller));
    }

    public function testAnonymousMetadataKeepsNamesAndFreshDefaults()
    {
        $factory = new ArgumentMetadataFactory();
        $controller = static fn (&$a, $b): mixed => null;
        $first = $factory->createArgumentMetadata($controller);
        $again = $factory->createArgumentMetadata($controller);
        self::assertNotSame($first[0], $again[0]);
        foreach (['a', 'b'] as $i => $name) {
            self::assertSame($name, $first[$i]->getName());
            self::assertNull($first[$i]->getType());
            self::assertTrue($first[$i]->isNullable());
            self::assertFalse($first[$i]->hasDefaultValue());
            self::assertFalse($first[$i]->isVariadic());
            self::assertSame((new ReflectionFunction($controller))->name, $first[$i]->getControllerName());
        }
        $resolver = new ArgumentResolver($factory);
        $request = new Request(attributes: ['a' => 1, 'tail' => [3, 5]]);
        $optional = static fn ($a, $b = new stdClass(), ...$tail) => null;
        $result = $resolver->getArguments($request, $optional);
        self::assertSame([1, $result[1], 3, 5], $result);
        self::assertInstanceOf(stdClass::class, $result[1]);
        self::assertNotSame($result[1], $resolver->getArguments($request, $optional)[1]);
    }

    public function testResolvedObjectsRemainCollectible()
    {
        $resolver = new ArgumentResolver();
        $request = new Request();
        $request->attributes->set('root', $request);
        $controller = static fn ($root, Request $current) => null;
        $weak = WeakReference::create($request);
        $args = $resolver->getArguments($request, $controller);
        self::assertSame([$request, $request], $args);
        unset($args, $request);
        gc_collect_cycles();
        self::assertNull($weak->get());
    }
}

final class ResolverChainSource implements ValueResolverInterface
{
    public array $calls = [];

    public function resolve(Request $request, ArgumentMetadata $argument): iterable
    {
        $this->calls[] = $argument->getName();
        yield 'custom';
    }
}
