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
use Symfony\Component\DependencyInjection\Argument\ServiceLocator;
use Symfony\Component\DependencyInjection\Argument\ServiceLocatorArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Exception\ServiceNotFoundException;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\TypedReference;

final class RuntimeLocatorsTest extends TestCase
{
    public function testLiveServicesAndCapturedTypes()
    {
        $builder = new ContainerBuilder();
        $builder->set('service', $first = new stdClass());
        $argument = new ServiceLocatorArgument(['typed' => new TypedReference('service', stdClass::class), 'other' => new Reference('service')]);
        $locator = $builder->resolveServices($argument);
        $argument->setValues([]);
        self::assertInstanceOf(ServiceLocator::class, $locator);
        self::assertSame(['typed' => stdClass::class, 'other' => '?'], $locator->getProvidedServices());
        self::assertSame($first, $locator->get('typed'));
        $builder->set('service', $second = new stdClass());
        self::assertSame($second, $locator->get('typed'));
        self::assertSame($second, $locator->get('other'));
        self::assertSame([], $builder->resolveServices($argument)->getProvidedServices());
    }

    public function testUnsharedAndOptionalLookupsStayDeferred()
    {
        $builder = new ContainerBuilder();
        $builder->register('fresh', stdClass::class)->setShared(false);
        $locator = $builder->resolveServices(new ServiceLocatorArgument([
            'missing' => new TypedReference('absent', 'Optional', ContainerInterface::NULL_ON_INVALID_REFERENCE),
            'new' => new Reference('fresh'),
            'required' => new Reference('absent'),
        ]));
        self::assertTrue($locator->has('missing'));
        self::assertNull($locator->get('missing'));
        self::assertNotSame($locator->get('new'), $locator->get('new'));
        try {
            $locator->get('required');
            self::fail('A missing service cannot resolve.');
        } catch (ServiceNotFoundException $e) {
            self::assertSame('absent', $e->getId());
        }
        $builder->set('absent', $item = new stdClass());
        self::assertSame($item, $locator->get('required'));
    }

    public function testSparseAndBinaryKeysKeepTheirInsertionOrder()
    {
        $values = [2 => 2, 4 => 'removed', 5 => 5, "a\0\xff" => new TypedReference('live', 'T'), -7 => null, '04' => false, 1 => 'end'];
        unset($values[4]);
        $locator = (new ContainerBuilder())->resolveServices(new ServiceLocatorArgument($values));
        self::assertSame([2 => '?', 5 => '?', "a\0\xff" => 'T', -7 => '?', '04' => '?', 1 => '?'], $locator->getProvidedServices());
        self::assertCount(6, $locator);
        self::assertFalse($locator->has('4'));
        self::assertFalse($locator->get('04'));
        self::assertSame('end', $locator->get('1'));
        self::assertNull($locator->get('-7'));
    }

    public function testOnlyTheOuterReferenceIsBroken()
    {
        $builder = new ContainerBuilder();
        $builder->set('before', $item = new stdClass());
        $ref = new TypedReference('before', 'Before');
        $nested = 1;
        $locator = $builder->resolveServices(new ServiceLocatorArgument(['one' => &$ref, 'nested' => [&$nested]]));
        $ref = new TypedReference('after', 'After');
        $nested = 2;
        self::assertSame(['one' => 'Before', 'nested' => '?'], $locator->getProvidedServices());
        self::assertSame($item, $locator->get('one'));
        self::assertSame([2], $locator->get('nested'));
    }

    public function testTypeCallbackCanChangeALaterReference()
    {
        $builder = new ContainerBuilder();
        $builder->set('new', $item = new stdClass());
        $first = new class('first', 'Original') extends TypedReference {
            public int $calls = 0;
            public Reference $later;

            public function getType(): string
            {
                ++$this->calls;
                $this->later = new TypedReference('new', 'Replaced');

                return 'Custom';
            }
        };
        $first->later = new Reference('old');
        $argument = new class(['start' => new Reference('first'), 'custom' => $first, 'later' => &$first->later]) extends ServiceLocatorArgument {
            public int $calls = 0;

            public function getValues(): array
            {
                ++$this->calls;

                return parent::getValues();
            }
        };
        $locator = $builder->resolveServices($argument);
        self::assertSame(1, $argument->calls);
        self::assertSame(1, $first->calls);
        self::assertSame(['start' => '?', 'custom' => 'Custom', 'later' => 'Replaced'], $locator->getProvidedServices());
        self::assertSame($item, $locator->get('later'));
    }

    public function testThrowingGetterDiscardsPartialRows()
    {
        $builder = new ContainerBuilder();
        $ref = new class('item', 'Recovered') extends TypedReference {
            public int $calls = 0;

            public function getType(): string
            {
                if (1 === ++$this->calls) {
                    throw new LogicException('not yet');
                }

                return parent::getType();
            }
        };
        $argument = new ServiceLocatorArgument([new Reference('earlier'), $ref]);
        try {
            $builder->resolveServices($argument);
            self::fail('The getter must run.');
        } catch (LogicException $e) {
            self::assertSame('not yet', $e->getMessage());
        }
        self::assertSame(['?', 'Recovered'], $builder->resolveServices($argument)->getProvidedServices());
        self::assertSame(2, $ref->calls);
    }

    public function testLazyReferenceIsInitializedByItsGetter()
    {
        $initialized = 0;
        $ref = (new ReflectionClass(TypedReference::class))->newLazyGhost(static function (TypedReference $reference) use (&$initialized) {
            ++$initialized;
            $reference->__construct('service', 'Lazy');
        });
        $locator = (new ContainerBuilder())->resolveServices(new ServiceLocatorArgument(['ref' => $ref]));
        self::assertSame(1, $initialized);
        self::assertSame(['ref' => 'Lazy'], $locator->getProvidedServices());
    }

    public function testUninitializedTypeStillRaisesAnError()
    {
        $ref = (new ReflectionClass(TypedReference::class))->newInstanceWithoutConstructor();
        $this->expectException(Error::class);
        $this->expectExceptionMessage('::$type must not be accessed before initialization');
        (new ContainerBuilder())->resolveServices(new ServiceLocatorArgument([$ref]));
    }

    public function testResolverOverrideSeesEachInvocationIncludingLiterals()
    {
        $builder = new class extends ContainerBuilder {
            public array $seen = [];

            public function resolveServices(mixed $value): mixed
            {
                if ($value instanceof ServiceLocatorArgument) {
                    return parent::resolveServices($value);
                }
                $this->seen[] = $value;

                return count($this->seen);
            }
        };
        $locator = $builder->resolveServices(new ServiceLocatorArgument(['answer' => 42]));
        self::assertSame([], $builder->seen);
        self::assertSame(1, $locator->get('answer'));
        self::assertSame(2, $locator->get('answer'));
        self::assertSame([42, 42], $builder->seen);
    }

    public function testLocatorAndBuilderCycleCanBeCollected()
    {
        $builder = new ContainerBuilder();
        $ref = new TypedReference('item', 'Captured');
        $weak = WeakReference::create($ref);
        $locator = $builder->resolveServices(new ServiceLocatorArgument([$ref]));
        $builder->set('locator', $locator);
        unset($ref);
        self::assertNotNull($weak->get());
        unset($locator, $builder);
        gc_collect_cycles();
        self::assertNull($weak->get());
    }
}
