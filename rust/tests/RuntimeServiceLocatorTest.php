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
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\Exception\RuntimeException as ContainerRuntimeException;
use Symfony\Component\DependencyInjection\Exception\ServiceCircularReferenceException;
use Symfony\Component\DependencyInjection\Exception\ServiceNotFoundException;
use Symfony\Component\DependencyInjection\ServiceLocator;

final class RuntimeServiceLocatorTest extends TestCase
{
    public function testReferencesAreLiveAndOnlyTheTypeMapIsCached()
    {
        $calls = 0;
        $factory = static function () use (&$calls): int {
            return ++$calls;
        };
        $locator = new ServiceLocator(["key\0" => &$factory]);

        self::assertTrue($locator->has("key\0"));
        self::assertSame(["key\0" => 'int'], $locator->getProvidedServices());
        self::assertSame(0, $calls);
        self::assertSame(1, $locator->get(id: "key\0"));
        self::assertSame(2, $locator("key\0"));
        $factory = static fn (ServiceLocator $self): ServiceLocator => $self;
        self::assertSame($locator, $locator->get("key\0"));
        self::assertSame(["key\0" => 'int'], $locator->getProvidedServices());
        $factory = null;
        self::assertFalse($locator->has("key\0"));
        self::assertNull($locator("key\0"));
    }

    public function testNullableUnionsAndIterableAliasesKeepReflectionSpelling()
    {
        $locator = new ServiceLocator([
            static fn () => false,
            static fn (): ?stdClass => null,
            static fn (): mixed => 1,
            static fn (): null => null,
            static fn (): ?iterable => null,
            static fn (): iterable => [],
            static fn (): Traversable|array|null => null,
            static fn (): int|string|null => null,
            static fn (): (Iterator&Countable)|null => null,
        ]);

        self::assertSame(['?', '?stdClass', '?mixed', '?null', '?iterable', 'iterable', '?Traversable|array|null', '?string|int|null', '?(Iterator&Countable)|null'], $locator->getProvidedServices());
        self::assertCount(9, $locator);
    }

    public function testInvokableFactoryKeepsPartialTypeInformationAfterReflectionFailure()
    {
        $object = new class {
            public function __invoke(ServiceLocator $owner): ServiceLocator
            {
                return $owner;
            }
        };
        $locator = new ServiceLocator(['one' => static fn (): int => 1, 'object' => $object]);
        self::assertSame($locator, $locator->get('object'));

        try {
            $locator->getProvidedServices();
            self::fail('An invokable object is not a ReflectionFunction argument.');
        } catch (TypeError) {
            self::assertSame(['one' => 'int'], $locator->getProvidedServices());
        }
    }

    public function testCycleKeepsLooseSearchAndRenumbersOnlyIntegerKeys()
    {
        $locator = new ServiceLocator([
            '01' => static fn ($l) => $l->get('1'),
            1 => static fn ($l) => $l->get('end'),
            'end' => static fn ($l) => $l->get('1'),
        ]);
        for ($i = 0; $i < 3; ++$i) {
            try {
                $locator->get('01');
                self::fail('Expected a cycle.');
            } catch (ServiceCircularReferenceException $e) {
                self::assertSame('1', $e->getServiceId());
                self::assertSame(['01' => '01', '1', 'end' => 'end', '1'], $e->getPath());
            }
        }
    }

    public function testExceptionsRetainIdentityAndAllowRetryInContext()
    {
        $error = new ContainerRuntimeException('Broken service ".service_locator.hidden".');
        $calls = 0;
        $locator = (new ServiceLocator([
            'target' => static function ($owner) use ($error, &$calls) {
                if (1 === ++$calls) {
                    throw $error;
                }

                return $owner;
            },
        ]))->withContext('cart', new Container());
        try {
            $locator->get('target');
            self::fail('Expected the original exception.');
        } catch (ContainerRuntimeException $e) {
            self::assertSame($error, $e);
            self::assertSame('Broken service "target" required by "cart".', $e->getMessage());
        }

        self::assertSame($locator, $locator->get('target'));
    }

    public function testTheActiveServiceSurvivesSuspensionAndCloneSeparation()
    {
        $calls = 0;
        $locator = new ServiceLocator(['pause' => static function () use (&$calls) {
            if (1 === ++$calls) {
                Fiber::suspend('waiting');
            }

            return $calls;
        }]);
        $fiber = new Fiber(static fn () => $locator->get('pause'));
        self::assertSame('waiting', $fiber->start());
        $clone = clone $locator;
        $fiber->resume();
        self::assertSame(1, $fiber->getReturn());
        self::assertSame(2, $locator->get('pause'));

        $this->expectException(ServiceCircularReferenceException::class);
        $clone->get('pause');
    }

    public function testFactoryDestructionObservesTheGuardWhenItReplacesItself()
    {
        $owner = new ServiceLocator([]);
        $state = new stdClass();
        $probe = new class(WeakReference::create($owner), $state) {
            public function __construct(private WeakReference $owner, private stdClass $state, public string $value = 'old')
            {
            }

            public function __destruct()
            {
                try {
                    $this->owner->get()->get('a');
                } catch (ServiceCircularReferenceException $e) {
                    $this->state->path = $e->getPath();
                }
            }
        };
        $owner->__construct(['a' => static function ($locator) use ($probe) {
            $locator->__construct(['a' => static fn () => 'new']);

            return $probe->value;
        }]);
        unset($probe);

        self::assertSame('old', $owner->get('a'));
        self::assertSame(['a' => 'a', 'a'], $state->path);
        self::assertSame('new', $owner->get('a'));
    }

    public function testLiveAlternativesIncludeBinaryAndNumericNames()
    {
        $factory = static fn ($l) => $l->get('missing');
        $locator = new ServiceLocator(['outer' => $factory, "a\0b" => $factory, -4 => $factory]);
        for ($i = 0; $i < 3; ++$i) {
            try {
                $locator->get('outer');
                self::fail('Expected a missing dependency.');
            } catch (ServiceNotFoundException $e) {
                self::assertSame('outer', $e->getSourceId());
                self::assertStringEndsWith("only knows about the \"outer\", \"a\0b\" and \"-4\" services.", $e->getMessage());
            }
        }
    }

    public function testMissingServiceFromCallerPreservesRawNames()
    {
        $locator = new ServiceLocator([\PHP_INT_MIN => static fn () => null, "a\0b" => static fn () => null]);
        for ($i = 0; $i < 3; ++$i) {
            try {
                $locator->get('missing %s');
                self::fail('Expected a missing service.');
            } catch (ServiceNotFoundException $e) {
                self::assertSame('Service "missing %s" not found: the container inside "'.self::class.'" is a smaller service locator that only knows about the "'.\PHP_INT_MIN.'" and "a'."\0".'b" services.', $e->getMessage());
            }
        }
    }

    public function testLazyChildKeepsItsOwnPrivateFields()
    {
        $reflection = new ReflectionClass(FactoryLocatorChild::class);
        $lazy = $reflection->newLazyGhost(static function (FactoryLocatorChild $l) {
            $l->__construct(['actual' => static fn (): int => 42]);
        });
        self::assertTrue($reflection->isUninitializedLazyObject($lazy));
        self::assertSame(42, $lazy->get('actual'));
        self::assertSame(['actual' => 'int'], $lazy->getProvidedServices());
        self::assertSame(['actual' => 42], iterator_to_array($lazy));
        self::assertSame([[], ['actual' => false]], $lazy->privateState());
    }
}

final class FactoryLocatorChild extends ServiceLocator
{
    private array $factories = [];
    private array $loading = ['actual' => false];

    public function privateState(): array
    {
        return [$this->factories, $this->loading];
    }
}
