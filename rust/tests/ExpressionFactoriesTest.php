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
use Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument;
use Symfony\Component\DependencyInjection\Argument\ServiceLocatorArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\ServiceNotFoundException;
use Symfony\Component\DependencyInjection\Parameter;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\TypedReference;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\ExpressionLanguage\ExpressionFunction;
use Symfony\Component\ExpressionLanguage\ExpressionFunctionProviderInterface;
use Symfony\Component\ExpressionLanguage\SyntaxError;

final class ExpressionFactoriesTest extends TestCase
{
    public function testAnUnusedServiceIsNeverCreated()
    {
        $builder = new ContainerBuilder();
        $builder->register('unused', stdClass::class)->addError('This service is unavailable.');
        $this->register($builder, 'arg(3) + args.count()', [new Reference('unused'), 3 => 40]);

        self::assertSame(42, $builder->get('consumer')->value);
        self::assertFalse($builder->initialized('unused'));
    }

    public function testValuesRemainOpaqueUntilRequested()
    {
        $builder = new ContainerBuilder();
        $builder->setParameter('answer', 42);
        $this->register($builder, '[arg(0), arg(1), arg(2), arg(3), arg(4)]', [
            '%missing%', '%%answer%%', new Parameter('answer'), new Expression('parameter("answer") + 1'), ['%other%'],
        ]);

        self::assertSame(['%missing%', '%%answer%%', 42, 43, ['%other%']], $builder->get('consumer')->value);
    }

    public function testNamedAndNumericKeysKeepTheirTypes()
    {
        $builder = new ContainerBuilder();
        $builder->set('live', $object = new stdClass());
        $this->register($builder, '[args.getProvidedServices(), arg("01"), arg(1)]', [
            '01' => new TypedReference('live', stdClass::class),
            1 => 7,
            'data' => new Reference('missing'),
        ]);

        self::assertSame([['01' => stdClass::class, 1 => '?', 'data' => '?'], $object, 7], $builder->get('consumer')->value);
    }

    public function testCompiledBuilderResolvesFreshInstancesOnEachRead()
    {
        $builder = new ContainerBuilder();
        $builder->register('fresh', stdClass::class)->setShared(false)->setPublic(true);
        $this->register($builder, '[arg(0), arg(0)]', [new Reference('fresh')]);
        $builder->compile();
        [$a, $b] = $builder->get('consumer')->value;

        self::assertInstanceOf(stdClass::class, $a);
        self::assertNotSame($a, $b);
    }

    public function testFactoryCanReturnADeferredLocator()
    {
        $builder = new ContainerBuilder();
        $builder->set('source', $original = new stdClass());
        $this->register($builder, 'args', [
            'live' => new Reference('source'),
            'nested' => new ServiceLocatorArgument(['live' => new Reference('source')]),
            'closure' => new ServiceClosureArgument(new Reference('source')),
            'inline' => new Definition(stdClass::class),
        ]);
        $locator = $builder->get('consumer')->value;
        self::assertSame($original, $locator->get('live'));
        $closure = $locator->get('closure');
        $builder->set('source', $next = new stdClass());
        self::assertSame($next, $locator->get('live'));
        self::assertSame($next, $closure());
        self::assertSame($next, $locator->get('nested')->get('live'));
        self::assertInstanceOf(stdClass::class, $locator->get('inline'));
    }

    public function testAProviderCanReplaceTheArgumentFunction()
    {
        $builder = new ContainerBuilder();
        $provider = new class implements ExpressionFunctionProviderInterface {
            public int $calls = 0;

            public function getFunctions(): array
            {
                return [new ExpressionFunction('arg', static fn () => 'null', function (array $variables, int $key): int {
                    ++$this->calls;

                    return $variables['args']->get($key + 1);
                })];
            }
        };
        $builder->addExpressionLanguageProvider($provider);
        $this->register($builder, 'arg(0) + arg(0)', [new Reference('missing'), 21]);

        self::assertSame(42, $builder->get('consumer')->value);
        self::assertSame(2, $provider->calls);
    }

    public function testParameterBagCanReplaceTheWrapper()
    {
        $bag = new class extends ParameterBag {
            public array $events = [];

            public function resolveValue(mixed $value, array $resolving = []): mixed
            {
                if ($value instanceof ServiceLocatorArgument) {
                    $this->events[] = 'resolve';

                    return new ServiceLocatorArgument([40]);
                }

                return parent::resolveValue($value, $resolving);
            }

            public function unescapeValue(mixed $value): mixed
            {
                if ($value instanceof ServiceLocatorArgument) {
                    $this->events[] = 'unescape';

                    return new ServiceLocatorArgument([$value->getValues()[0] + 2]);
                }

                return parent::unescapeValue($value);
            }
        };
        $builder = new ContainerBuilder($bag);
        $this->register($builder, 'arg(0)', [new Reference('missing')]);

        self::assertSame(42, $builder->get('consumer')->value);
        self::assertSame(['resolve', 'unescape'], $bag->events);
    }

    public function testThrowingTypeGetterCanBeRetried()
    {
        $builder = new ContainerBuilder();
        $reference = new class('item', 'Custom') extends TypedReference {
            public int $reads = 0;

            public function getType(): string
            {
                if (1 === ++$this->reads) {
                    throw new LogicException('retry');
                }

                return parent::getType();
            }
        };
        $this->register($builder, 'args.getProvidedServices()', [$reference]);
        try {
            $builder->get('consumer');
            self::fail('A type must be read before evaluating the expression.');
        } catch (LogicException $e) {
            self::assertSame('retry', $e->getMessage());
        }
        self::assertSame(['Custom'], $builder->get('consumer')->value);
        self::assertSame(2, $reference->reads);
    }

    public function testAnExceptionDoesNotKeepAPartialService()
    {
        $builder = new ContainerBuilder();
        $this->register($builder, 'arg(0)', [new Reference('late')]);
        try {
            $builder->get('consumer');
            self::fail('Missing dependency.');
        } catch (ServiceNotFoundException $e) {
            self::assertSame('late', $e->getId());
        }
        $builder->set('late', $item = new stdClass());
        self::assertSame($item, $builder->get('consumer')->value);
    }

    public function testSyntaxErrorsAreReportedByTheExpressionLanguage()
    {
        $builder = new ContainerBuilder();
        $this->register($builder, 'arg(', [new Reference('missing')]);
        $this->expectException(SyntaxError::class);
        $builder->get('consumer');
    }

    private function register(ContainerBuilder $builder, string $expression, array $arguments): void
    {
        $builder->register('result', stdClass::class)->setFactory('@='.$expression)->setArguments($arguments)->setShared(false);
        $builder->register('consumer', stdClass::class)->setPublic(true)->setShared(false)->setProperty('value', new Reference('result'));
    }
}
