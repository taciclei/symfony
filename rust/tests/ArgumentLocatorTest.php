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
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\Exception\RuntimeException as ContainerRuntimeException;
use Symfony\Component\DependencyInjection\Exception\ServiceNotFoundException;

final class ArgumentLocatorTest extends TestCase
{
    public function testGeneratedLookupsReadTheCurrentRegistry()
    {
        $host = new ArgumentLocatorHost();
        $host->set('one', $object = new stdClass());
        $locator = $host->locator([
            'shared' => ['services', 'one', 'createValue', false],
            'private' => ['privates', 'cached', 'createValue', false],
            'optional' => ['services', 'later', null, false],
            'self' => [false, 'service_container', null, 'unreachable'],
            'skip' => [false, 'one', null, false],
            'new' => [false, 'one', 'createValue', false],
            'error' => ['services', 'one', 'createValue', 'declared error'],
        ]);

        self::assertSame($host, $locator->get(id: 'self'));
        self::assertSame($object, $locator->get('shared'));
        self::assertNull($locator->get('skip'));
        self::assertNull($locator->get('optional'));
        $host->set('later', $later = new stdClass());
        self::assertSame($later, $locator->get('optional'));
        self::assertSame($locator->get('private'), $locator->get('private'));
        self::assertNotSame($locator->get('new'), $locator->get('new'));
        self::assertSame(3, $host->calls);

        $this->expectException(ContainerRuntimeException::class);
        $this->expectExceptionMessage('declared error');
        $locator->get('error');
    }

    public function testInlineValuesReferencesAndShadowProperties()
    {
        $value = 'old';
        $row = [false];
        $locator = new class(static fn () => throw new LogicException(), ["a\0b" => [&$value], 7 => &$row, 'null' => [null]]) extends ServiceLocator {
            private array $serviceMap = [7 => ['shadow']];
            private array $serviceTypes = [];
        };

        self::assertSame('old', $locator->get("a\0b"));
        self::assertFalse($locator->get('7'));
        self::assertNull($locator->get('null'));
        $row = [$target = new stdClass()];
        $value = 'next';
        self::assertSame(["a\0b" => 'next', 7 => $target, 'null' => null], iterator_to_array($locator));
        self::assertSame(["a\0b" => '?', 7 => '?', 'null' => '?'], $locator->getProvidedServices());
        self::assertNull($locator('unknown'));
    }

    public function testCustomFactoriesKeepUnpackingAndWeakCoercion()
    {
        $tuple = ['services', 'service_container', null, false];
        $custom = new ServiceLocator(static fn (...$args) => $args, ['same' => $tuple]);
        self::assertSame($tuple, $custom->get('same'));

        $sum = new ServiceLocator(static fn (int $a, int $b) => $a - $b, [
            'weak' => ['12', '4'],
            'named' => ['b' => 1, 'a' => 9],
            'sparse' => [2 => 10, 6 => 2],
        ]);
        foreach (['weak', 'named', 'sparse'] as $key) {
            self::assertSame(8, $sum->get($key));
        }

        $value = 3;
        $update = new ServiceLocator(static fn (&$a, $b) => $a += $b, ['byRef' => [&$value, 2]]);
        self::assertSame(5, $update->get('byRef'));
        self::assertSame(5, $value);
    }

    public function testSuspendedCallKeepsItsArgumentsWhenTheLocatorIsReplaced()
    {
        $argument = new stdClass();
        $weak = WeakReference::create($argument);
        $locator = new ServiceLocator(static function ($first, $second) {
            Fiber::suspend($first);

            return $second;
        }, ['call' => ['start', $argument]]);
        $fiber = new Fiber(static fn () => $locator->get('call'));
        self::assertSame('start', $fiber->start());

        $locator->__construct(static fn () => null, ['call' => ['next']]);
        unset($argument);
        gc_collect_cycles();
        self::assertNotNull($weak->get());
        $fiber->resume();
        self::assertSame($weak->get(), $fiber->getReturn());
        self::assertSame('next', $locator->get('call'));
        unset($fiber);
        gc_collect_cycles();
        self::assertNull($weak->get());
    }

    public function testProvidedTypesKeepKeysOrderAndCopies()
    {
        $factory = static fn () => null;
        $empty = new ServiceLocator($factory, ['key' => [null]], []);
        self::assertSame([], $empty->getProvidedServices());
        $keys = [5 => [null], '05' => [false], -2 => ['value'], "a\0b" => [1]];
        foreach ([new ServiceLocator($factory, $keys), new ServiceLocator($factory, $keys)] as $locator) {
            $types = $locator->getProvidedServices();
            $types[] = 'extra';
            self::assertSame([5 => '?', '05' => '?', -2 => '?', "a\0b" => '?', 6 => 'extra'], $types);
            self::assertCount(4, $locator->getProvidedServices());
        }
    }

    public function testLazyLocatorAndMissingServiceContext()
    {
        $locator = (new ReflectionClass(ServiceLocator::class))->newLazyGhost(static function ($locator) {
            $locator->__construct(static fn () => null, ['ready' => [7]]);
        });
        self::assertSame(7, $locator->get('ready'));
        self::assertSame(['ready' => '?'], $locator->getProvidedServices());

        $this->expectException(ServiceNotFoundException::class);
        $this->expectExceptionMessage('"consumer"');
        $locator->withContext('consumer', new Container())->get('missing');
    }
}

final class ArgumentLocatorHost extends Container
{
    public int $calls = 0;

    public function locator(array $map): ServiceLocator
    {
        return new ServiceLocator($this->getService(...), $map);
    }

    protected function createValue(): object
    {
        ++$this->calls;

        return new stdClass();
    }
}
