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
use Symfony\Component\DependencyInjection\Argument\IteratorArgument;
use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\TypedReference;

final class IteratorDumpsTest extends TestCase
{
    public function testSparseAndBinaryKeysPreserveOrderAndLiteralTypes()
    {
        [$dumper] = $this->dumper();
        $values = [0 => true, \PHP_INT_MIN => \PHP_INT_MIN, '01' => 7, "a'\\\xff" => 'raw', -4 => false, 'last' => null];
        unset($values[0]);
        $code = $this->render($dumper, $values);
        self::assertStringContainsString('yield -9223372036854775807-1 => -9223372036854775807-1;', $code);
        self::assertStringContainsString("yield '01' => 7;\n            yield ".var_export("a'\\\xff", true)." => 'raw';", $code);
        self::assertStringContainsString("yield -4 => false;\n            yield 'last' => NULL;", $code);
        self::assertStringEndsWith('}, 5)', $code);
        self::assertSame($code, $this->render($dumper, $values));
    }

    public function testRewindingReusesSharedServicesAndRecreatesPrototypes()
    {
        $builder = new ContainerBuilder();
        $builder->register('first', stdClass::class)->setPublic(true)->addTag('app.handler', ['key' => 'alpha', 'priority' => 10]);
        $builder->register('second', stdClass::class)->setPublic(true)->setShared(false)->addTag('app.handler', ['key' => 'beta']);
        $builder->register('controller', stdClass::class)->setPublic(true)->setProperty('handlers', new TaggedIteratorArgument('app.handler', 'key'));
        $builder->compile();

        $class = 'IteratorContainer'.bin2hex(random_bytes(8));
        $file = tempnam(sys_get_temp_dir(), 'iterator');
        try {
            file_put_contents($file, (new PhpDumper($builder))->dump(['class' => $class, 'debug' => false]));
            require $file;
            $container = new $class();
            $handlers = $container->get('controller')->handlers;
            self::assertCount(2, $handlers);
            self::assertFalse($container->initialized('first'));
            $first = iterator_to_array($handlers);
            $next = iterator_to_array($handlers);
            self::assertSame(['alpha', 'beta'], array_keys($first));
            self::assertSame($container->get('first'), $first['alpha']);
            self::assertSame($first['alpha'], $next['alpha']);
            self::assertNotSame($first['beta'], $next['beta']);
        } finally {
            unlink($file);
        }
    }

    public function testAliasesAndPrototypesShareTheClassExport()
    {
        [$dumper] = $this->dumper();
        $values = ['a' => new TypedReference('alias', 'App\Item'), 'b' => new Reference('fresh')];
        $code = $this->render($dumper, $values);
        self::assertStringContainsString(<<<'PHP'
            yield 'a' => ($container->services['leaf'] ??= new \stdClass());
            PHP, $code);
        self::assertStringContainsString("yield 'b' => (new \\stdClass());", $code);
        self::assertSame(['a', 'stdClass', 'b'], array_keys($this->state($dumper)));
        self::assertSame($code, $this->render($dumper, $values));
    }

    public function testGuardsAreRepeatedInCountAndDeduplicatedWithinEachNestedValue()
    {
        [$dumper] = $this->dumper();
        $has = new Reference('leaf', ContainerInterface::IGNORE_ON_INVALID_REFERENCE);
        $ready = new Reference('leaf', ContainerInterface::IGNORE_ON_UNINITIALIZED_REFERENCE);
        $values = [9, [$has, $ready, $has], new Reference('missing', ContainerInterface::IGNORE_ON_UNINITIALIZED_REFERENCE)];
        $code = $this->render($dumper, $values);
        $condition = "isset(\$container->services['leaf']) && \$container->has('leaf')";
        self::assertSame(2, substr_count($code, $condition));
        self::assertStringContainsString("if (false) {\n                yield 2 => null;", $code);
        self::assertStringEndsWith('}, fn () => 1 + (int) ('.$condition.') + (int) (false))', $code);
        self::assertSame($code, $this->render($dumper, $values));
    }

    public function testAvailabilityAndStorageFollowTheCurrentDefinition()
    {
        [$dumper, $builder] = $this->dumper();
        $values = [new Reference('leaf', ContainerInterface::IGNORE_ON_INVALID_REFERENCE)];
        self::assertStringContainsString("if (\$container->has('leaf'))", $this->render($dumper, $values));
        $builder->getDefinition('leaf')->setPublic(false);
        $code = $this->render($dumper, $values);
        self::assertStringContainsString("\$container->privates['leaf']", $code);
        self::assertStringEndsWith('}, 1)', $code);
    }

    public function testGetterIsCalledOnceEvenWhenAReferenceThrows()
    {
        [$dumper] = $this->dumper();
        $scope = new SplObjectStorage();
        $property = new ReflectionProperty($dumper, 'definitionVariables');
        $property->setValue($dumper, $scope);
        $bad = new class('leaf') extends Reference {
            public int $calls = 0;

            public function __toString(): string
            {
                ++$this->calls;

                throw new LogicException('stop');
            }
        };
        $argument = new class(['before' => 1, 'bad' => $bad, 'after' => 2]) extends IteratorArgument {
            public int $calls = 0;

            public function getValues(): array
            {
                ++$this->calls;

                return parent::getValues();
            }
        };
        try {
            Closure::bind(static fn () => $dumper->dumpValue($argument), null, PhpDumper::class)();
            self::fail('A custom reference must run in PHP.');
        } catch (LogicException $e) {
            self::assertSame('stop', $e->getMessage());
        }
        self::assertSame(1, $argument->calls);
        self::assertSame(1, $bad->calls);
        self::assertSame($scope, $property->getValue($dumper));
        self::assertSame(['before', 'bad'], array_keys($this->state($dumper)));
    }

    public function testInterpolationAndMultilineValuesUseTheOriginalDumper()
    {
        [$dumper] = $this->dumper();
        $code = $this->render($dumper, ['number' => '%answer%', 'percent' => '100%%', 'multiline' => "a\nb"]);
        self::assertStringContainsString("'number' => 42;", $code);
        self::assertStringContainsString("'percent' => '100%';", $code);
        self::assertStringContainsString(<<<'PHP'
            'multiline' => 'a'."\n".'b';
            PHP, $code);
    }

    public function testEmptyIteratorHasNoGeneratorClosureOrExports()
    {
        [$dumper] = $this->dumper();
        self::assertSame('new RewindableGenerator(fn () => new \EmptyIterator(), 0)', $this->render($dumper, []));
        self::assertSame([], $this->state($dumper));
    }

    private function dumper(): array
    {
        $builder = new ContainerBuilder();
        $builder->setParameter('answer', 42);
        $builder->register('leaf', stdClass::class)->setPublic(true);
        $builder->register('fresh', stdClass::class)->setPublic(true)->setShared(false);
        $builder->setAlias('alias', 'leaf')->setPublic(true);
        $builder->compile();
        $dumper = new PhpDumper($builder);
        $dumper->dump(['debug' => false]);

        return [$dumper, $builder];
    }

    private function render(PhpDumper $dumper, array $values): string
    {
        return Closure::bind(static fn () => $dumper->dumpValue(new IteratorArgument($values)), null, PhpDumper::class)();
    }

    private function state(PhpDumper $dumper): array
    {
        return Closure::bind(static fn () => $dumper->exportedVariables, null, PhpDumper::class)();
    }
}
