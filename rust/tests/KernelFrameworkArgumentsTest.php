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
use Symfony\Component\DependencyInjection\Argument\RewindableGenerator;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\ValueResolver;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver\BackedEnumValueResolver;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver\DateTimeValueResolver;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver\DefaultValueResolver;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver\RequestAttributeValueResolver;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver\RequestValueResolver;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver\SessionValueResolver;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver\UidValueResolver;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * FrameworkBundle passes a lazy list of resolvers and a locator of named ones.
 */
final class KernelFrameworkArgumentsTest extends TestCase
{
    public function testRouteParametersAndTheRequest()
    {
        $resolver = $this->resolver($passes);
        $request = new Request(attributes: ['id' => '007', 'name' => 'a', 'flag' => 'yes', 'any' => [1]]);
        $controller = static fn (int $id, Request $current, string $name, bool $flag, $any) => null;
        for ($i = 0; $i < 3; ++$i) {
            self::assertSame([7, $request, 'a', true, [1]], $resolver->getArguments($request, $controller));
        }
        // The first two calls inspect the chain and the types in PHP.
        $before = $passes;
        $resolver->getArguments($request, $controller);
        self::assertSame(\defined('SYMFONY_RUST_ABI_1'), $before === $passes);
        $request->attributes->set('current', $other = new Request());
        self::assertSame($other, $resolver->getArguments($request, $controller)[1]);
    }

    public function testUnresolvedParametersVisitTheWholeChain()
    {
        $resolver = $this->resolver();
        $request = new Request(attributes: ['id' => '3', 'suit' => 'h', 'last' => '4']);
        $controller = static fn (int $id, FrameworkSuit $suit, int $page = 9, int $last = 0) => null;
        for ($i = 0; $i < 3; ++$i) {
            self::assertSame([3, FrameworkSuit::Hearts, 9, 4], $resolver->getArguments($request, $controller));
        }
    }

    public function testNamedAndDisabledResolversStillApply()
    {
        $resolver = $this->resolver();
        $request = new Request(attributes: ['id' => '3', 'page' => '4']);
        $controller = static fn (int $id, #[ValueResolver('pinned')] int $page, #[ValueResolver(RequestAttributeValueResolver::class, disabled: true)] int $last = 5) => null;
        $request->attributes->set('last', 6);
        for ($i = 0; $i < 3; ++$i) {
            self::assertSame([3, 'pinned', 5], $resolver->getArguments($request, $controller));
        }
    }

    #[DataProvider('positions')]
    public function testAnApplicationResolverKeepsItsPriority(int $position, bool $first)
    {
        $custom = new class implements ValueResolverInterface {
            public function resolve(Request $request, ArgumentMetadata $argument): iterable
            {
                return ['custom'];
            }
        };
        $resolver = $this->resolver($passes, [$position, $custom]);
        $request = new Request(attributes: ['id' => '3']);
        for ($i = 0; $i < 3; ++$i) {
            self::assertSame([$first ? 'custom' : 3, 'custom'], $resolver->getArguments($request, static fn (int $id, int $other) => null));
        }
    }

    public static function positions(): iterable
    {
        yield 'before every resolver' => [0, true];
        yield 'just before the attributes' => [5, true];
        yield 'after the attributes' => [6, false];
    }

    public function testInvalidValuesKeepTheirException()
    {
        $resolver = $this->resolver();
        $controller = static fn (int $id) => null;
        self::assertSame([1], $resolver->getArguments(new Request(attributes: ['id' => '1']), $controller));
        $this->expectException(NotFoundHttpException::class);
        $this->expectExceptionMessage('The value for the "id" route parameter is invalid.');
        $resolver->getArguments(new Request(attributes: ['id' => 'abc']), $controller);
    }

    public function testResolversAreCreatedOnlyWhenTheChainReachesThem()
    {
        $created = [];
        $chain = static function () use (&$created) {
            foreach ([RequestValueResolver::class, SessionValueResolver::class, RequestAttributeValueResolver::class, DefaultValueResolver::class] as $class) {
                $created[] = $class;
                yield new $class();
            }
        };
        $resolver = new ArgumentResolver(null, new RewindableGenerator($chain, 4), new ServiceLocator([]));
        $request = new Request(attributes: ['id' => '7']);
        for ($i = 0; $i < 3; ++$i) {
            self::assertSame([$request], $resolver->getArguments($request, static fn (Request $request) => null));
        }
        self::assertSame([RequestValueResolver::class], array_values(array_unique($created)));
        self::assertSame([$request, 7], $resolver->getArguments($request, static fn (Request $request, int $id) => null));
        self::assertNotContains(DefaultValueResolver::class, $created);
    }

    public function testAnIteratorFailureIsNotHidden()
    {
        $resolver = new ArgumentResolver(null, new RewindableGenerator(static function () {
            yield new RequestValueResolver();
            throw new DomainException('service');
        }, 2), new ServiceLocator([]));
        for ($i = 0; $i < 2; ++$i) {
            try {
                $resolver->getArguments(new Request(attributes: ['id' => 1]), static fn (int $id) => null);
                self::fail('The exception was lost.');
            } catch (DomainException $e) {
                self::assertSame('service', $e->getMessage());
            }
        }
    }

    private function resolver(?int &$passes = null, ?array $extra = null): ArgumentResolver
    {
        $passes = 0;
        $chain = [new RequestValueResolver(), new SessionValueResolver(), new UidValueResolver(), new BackedEnumValueResolver(), new DateTimeValueResolver(), new RequestAttributeValueResolver(), new DefaultValueResolver()];
        if ($extra) {
            array_splice($chain, $extra[0], 0, [$extra[1]]);
        }
        $pinned = new class implements ValueResolverInterface {
            public function resolve(Request $request, ArgumentMetadata $argument): iterable
            {
                return ['pinned'];
            }
        };
        $list = new RewindableGenerator(static function () use ($chain, &$passes) {
            ++$passes;
            yield from $chain;
        }, count($chain));

        return new ArgumentResolver(null, $list, new ServiceLocator(['pinned' => static fn () => $pinned]));
    }
}

enum FrameworkSuit: string
{
    case Hearts = 'h';
}
