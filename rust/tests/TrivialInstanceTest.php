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
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\Parameter;
use Symfony\Component\DependencyInjection\Reference;

final class TrivialInstanceTest extends TestCase
{
    public function testErrorsShortCircuitEvenOnALazySyntheticDefinition()
    {
        $service = (new Definition())->setSynthetic(true)->setLazy(true)->addError(static function (): string {
            throw new LogicException('Errors must stay unresolved.');
        });
        self::assertTrue($this->trivial($service));
    }

    public function testNonTrivialConstruction()
    {
        $plain = new Definition(stdClass::class);
        self::assertTrue($this->trivial($plain));
        foreach ([
            (clone $plain)->setSynthetic(true),
            (clone $plain)->setFile('boot.php'),
            (clone $plain)->addMethodCall('init'),
            (clone $plain)->setProperty('mode', 0),
            (clone $plain)->setConfigurator('start'),
            (clone $plain)->setDeprecated('app', '1', ''),
            (clone $plain)->setLazy(true),
            (clone $plain)->setFactory(['App', 'build']),
        ] as $service) {
            self::assertFalse($this->trivial($service));
        }
        self::assertTrue($this->trivial($plain->setFile('0')));
    }

    public function testConstructorArgumentLimitAndLaterChanges()
    {
        $service = new Definition('Item', [true, -2, 0.5]);
        self::assertTrue($this->trivial($service));
        $service->addArgument(null);
        self::assertFalse($this->trivial($service));
        $service->setArguments(['name' => 12, 'limit' => 0]);
        self::assertTrue($this->trivial($service));
        $service->setLazy(true);
        self::assertFalse($this->trivial($service));
        $service->setLazy(false);
        self::assertTrue($this->trivial($service));
    }

    public function testFalseValuesAndParametersAreSkipped()
    {
        self::assertTrue($this->trivial(new Definition('Cart', [false, '', []])));
        self::assertTrue($this->trivial(new Definition('Cart', ['0', -0.0, null])));
        self::assertTrue($this->trivial(new Definition('Cart', [new Parameter('missing'), 0, [new Parameter('other')]])));
    }

    public function testSmallArrayKeysAndValues()
    {
        self::assertTrue($this->trivial(new Definition('List', [[0, 1, true], [-8 => 2.5]])));
        self::assertFalse($this->trivial(new Definition('List', [[0, 0, 0, 0]])));
        self::assertFalse($this->trivial(new Definition('List', [[[1]]])));
        self::assertTrue($this->trivial(new Definition('List', [[[], false, '0']])));
        self::assertFalse($this->trivial(new Definition('List', [['%title%' => null]])));
        self::assertFalse($this->trivial(new Definition('List', [['label' => '%title%']])));
    }

    public function testStringsUseParameterInterpolation()
    {
        self::assertTrue($this->trivial(new Definition('Cart', ['item', '100%'])));
        self::assertFalse($this->trivial(new Definition('Cart', ['item-%title%'])));
        self::assertFalse($this->trivial(new Definition('Cart', ['100%%'])));
    }

    public function testReferenceCanOnlyTargetASyntheticService()
    {
        self::assertTrue($this->trivial(new Definition('Item', [new Reference('external')])));
        self::assertTrue($this->trivial(new Definition('Item', [[new Reference('context')]])));
        self::assertFalse($this->trivial(new Definition('Item', [new Reference('regular')])));
        self::assertFalse($this->trivial(new Definition('Item', [new Reference('unknown')])));
        self::assertFalse($this->trivial(new Definition('Item', [new stdClass()])));
    }

    public function testReferenceResolutionIsSkippedAfterAnEarlierRejection()
    {
        $ref = new class('context') extends Reference {
            public function __toString(): string
            {
                throw new LogicException('Reference visited too early.');
            }
        };
        self::assertFalse($this->trivial(new Definition('Item', [[1, 2, 3, 4], $ref])));
        self::assertFalse($this->trivial((new Definition('Item', [$ref]))->setLazy(true)));
    }

    public function testCustomGetterCanChangeTheSecondRead()
    {
        $service = new class extends Definition {
            public int $reads = 0;

            public function getArguments(): array
            {
                return 1 === ++$this->reads ? [] : [new stdClass()];
            }
        };
        self::assertFalse($this->trivial($service));
        self::assertSame(2, $service->reads);
    }

    public function testCustomGetterExceptionPropagates()
    {
        $service = new class extends Definition {
            public function getMethodCalls(): array
            {
                throw new LogicException('Application method calls.');
            }
        };
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Application method calls.');
        $this->trivial($service);
    }

    public function testArgumentReferencesFollowCallerChanges()
    {
        $value = 99;
        $service = new Definition('Item', [&$value]);
        self::assertTrue($this->trivial($service));
        $value = new Reference('regular');
        self::assertFalse($this->trivial($service));
    }

    public function testLazyDefinitionInitializesAtFirstRead()
    {
        $calls = 0;
        $service = (new ReflectionClass(Definition::class))->newLazyGhost(static function (Definition $definition) use (&$calls): void {
            ++$calls;
            $definition->setConfigurator('setup');
        });
        self::assertFalse($this->trivial($service));
        self::assertSame(1, $calls);
    }

    private function trivial(Definition $definition): bool
    {
        $builder = new ContainerBuilder();
        $builder->setParameter('title', 'Shop');
        $builder->register('context', stdClass::class)->setSynthetic(true);
        $builder->setAlias('external', 'context')->setPublic(true);
        $builder->register('regular', stdClass::class)->setPublic(true);
        $builder->compile();
        $dumper = new PhpDumper($builder);

        return (new ReflectionMethod($dumper, 'isTrivialInstance'))->invoke($dumper, $definition);
    }
}
