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
use Symfony\Component\DependencyInjection\LazyProxy\PhpDumper\DumperInterface;
use Symfony\Component\DependencyInjection\LazyProxy\PhpDumper\NullDumper;

final class ProxyCandidatesTest extends TestCase
{
    public function testProxyDumperCanChangeTheFollowingDefinition()
    {
        $dumper = $this->dumper();
        $later = new Definition(stdClass::class);
        $callbacks = new CandidateDumper($later);
        $dumper->setProxyDumper($callbacks);
        $definitions = [
            'eager' => new Definition(stdClass::class),
            'closure' => (new Definition(Closure::class))->setFactory('Closure::fromCallable')->setLazy(true),
            'trigger' => (new Definition(stdClass::class))->setLazy(true),
            'other' => $later,
            'last' => new Definition(stdClass::class),
        ];
        (new ReflectionProperty($dumper, 'sortedDefinitions'))->setValue($dumper, $definitions);
        $generate = new ReflectionMethod($dumper, 'generateProxyClasses');
        self::assertSame([], $generate->invoke($dumper));
        self::assertSame([['trigger', false], ['other', false]], $callbacks->observed);
        self::assertFalse($callbacks->retained);
        $later->setLazy(false);
        $definitions['trigger']->setLazy(false);
        $callbacks->observed = [];
        self::assertSame([], $generate->invoke($dumper));
        self::assertSame([], $callbacks->observed);
    }

    public function testFactoryOrderAndGhostFlag()
    {
        $dumper = $this->dumper();
        $callbacks = new CandidateDumper();
        $dumper->setProxyDumper($callbacks);
        $method = new ReflectionMethod($dumper, 'isProxyCandidate');
        $class = 'Closure';
        $methodName = 'fromCallable';
        $definition = (new Definition(Closure::class))->setLazy(true)->setFactory([&$class, &$methodName]);
        $ghost = true;
        self::assertNull($method->invokeArgs($dumper, [$definition, &$ghost, 'closure']));
        self::assertFalse($ghost);
        $class = 'closure';
        self::assertSame($definition, $method->invokeArgs($dumper, [$definition, &$ghost, 'lower']));
        self::assertTrue($ghost);
        $definition->setFactory([1 => 'fromCallable', 0 => 'Closure']);
        self::assertSame($definition, $method->invokeArgs($dumper, [$definition, &$ghost, 'reversed']));
        self::assertTrue($ghost);
        $dumper->setProxyDumper(new NullDumper());
        self::assertNull($method->invokeArgs($dumper, [$definition, &$ghost, 'disabled']));
        self::assertFalse($ghost);
        self::assertSame([['lower', false], ['reversed', false]], $callbacks->observed);
    }

    public function testCustomFactoryShortCircuitsTheLazyGetter()
    {
        $dumper = $this->dumper();
        $definition = new class extends Definition {
            public array $reads = [];

            public function getFactory(): ?array
            {
                $this->reads[] = 'factory';

                return parent::getFactory();
            }

            public function isLazy(): bool
            {
                $this->reads[] = 'lazy';

                throw new LogicException('getLazy');
            }
        };
        $definition->setFactory('Closure::fromCallable');
        (new ReflectionProperty($dumper, 'sortedDefinitions'))->setValue($dumper, ['custom' => $definition]);
        $generate = new ReflectionMethod($dumper, 'generateProxyClasses');
        self::assertSame([], $generate->invoke($dumper));
        self::assertSame(['factory'], $definition->reads);
        $definition->setFactory(null);
        try {
            $generate->invoke($dumper);
            self::fail('The getter should have thrown.');
        } catch (LogicException $e) {
            self::assertSame('getLazy', $e->getMessage());
        }
        self::assertSame(['factory', 'factory', 'lazy'], $definition->reads);
    }

    private function dumper(): PhpDumper
    {
        $builder = new ContainerBuilder();
        $builder->compile();
        $dumper = new PhpDumper($builder);
        $dumper->dump();

        return $dumper;
    }
}

final class CandidateDumper implements DumperInterface
{
    public array $observed = [];
    public mixed $retained;

    public function __construct(private ?Definition $next = null)
    {
    }

    public function isProxyCandidate(Definition $definition, ?bool &$asGhostObject = null, ?string $id = null): bool
    {
        $this->observed[] = [$id, $asGhostObject];
        $this->retained = &$asGhostObject;
        $asGhostObject = true;
        if ('trigger' === $id) {
            $this->next->setLazy(true);
        }

        return null === $this->next;
    }

    public function getProxyCode(Definition $definition, ?string $id = null): string
    {
        throw new LogicException('Unexpected proxy generation.');
    }

    public function getProxyFactoryCode(Definition $definition, string $id, string $factoryCode): string
    {
        throw new LogicException('Unexpected proxy factory.');
    }
}
