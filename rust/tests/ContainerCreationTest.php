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
use Symfony\Component\DependencyInjection\Exception\ServiceCircularReferenceException;
use Symfony\Component\DependencyInjection\Exception\ServiceNotFoundException;

final class ContainerCreationTest extends TestCase
{
    public function testAFileWinsAndSeesTheResolvedNumericKey()
    {
        $container = new class extends Container {
            public array $initial;
            public array $during;

            public function __construct()
            {
                parent::__construct();

                $this->aliases['link'] = '17';
                $this->fileMap[17] = 'target.php';
                $this->methodMap[17] = 'unreachable';
                $this->initial = $this->loading = ['outer' => true];
            }

            protected function load(string $file): mixed
            {
                $this->during = $this->loading;

                return (object) ['file' => $file];
            }

            public function append(): array
            {
                $this->loading[] = true;

                return $this->loading;
            }
        };
        self::assertSame('target.php', $container->get('link')->file);
        self::assertSame(['outer' => true], $container->initial);
        self::assertSame(['outer' => true, 17 => true], $container->during);
        self::assertSame(['outer' => true, 18 => true], $container->append());
    }

    public function testAFileFailureClearsBothServiceMapsAndAllowsRetry()
    {
        $container = new class extends Container {
            public int $attempts = 0;

            public function __construct()
            {
                parent::__construct();

                $this->fileMap['id'] = 'entry.php';
            }

            protected function load(string $file): mixed
            {
                if (1 === ++$this->attempts) {
                    $this->services['id'] = $this->privates['id'] = new stdClass();

                    throw new LogicException($file);
                }

                return $this;
            }

            public function maps(): array
            {
                return [$this->loading, $this->services, $this->privates];
            }
        };
        try {
            $container->get('id');
            self::fail('A file failure must propagate.');
        } catch (LogicException $e) {
            self::assertSame('entry.php', $e->getMessage());
        }
        self::assertSame([[], [], []], $container->maps());
        self::assertSame($container, $container->get('id'));
        self::assertSame(2, $container->attempts);
    }

    public function testSuspendedMethodRetainsItsGuardAcrossAnotherContainerLookup()
    {
        $container = new class extends Container {
            public function __construct()
            {
                parent::__construct();

                $this->aliases['alias'] = 'outer';
                $this->methodMap = ['outer' => 'createOuter', 'inner' => 'createInner'];
            }

            protected function createOuter($receiver): object
            {
                Fiber::suspend([$receiver === $this, $this->loading]);

                return $this->get('inner');
            }

            protected function createInner(): object
            {
                return (object) ['path' => array_keys($this->loading)];
            }

            public function loading(): array
            {
                return $this->loading;
            }
        };
        $fiber = new Fiber(static fn () => $container->get('alias'));
        self::assertSame([true, ['outer' => true]], $fiber->start());
        self::assertNull((new Container())->get('missing', Container::NULL_ON_INVALID_REFERENCE));
        try {
            $container->get('outer', Container::IGNORE_ON_UNINITIALIZED_REFERENCE);
            self::fail('The suspended service is still loading.');
        } catch (ServiceCircularReferenceException $e) {
            self::assertSame(['outer', 'outer'], $e->getPath());
        }
        $fiber->resume();
        self::assertSame(['outer', 'inner'], $fiber->getReturn()->path);
        self::assertSame([], $container->loading());
    }

    public function testAReferencedNullIsWrittenBeforeTheMethodAndUnlinkedAfterward()
    {
        $container = new class extends Container {
            public ?bool $flag = null;

            public function __construct()
            {
                parent::__construct();

                $this->loading['id'] = &$this->flag;
                $this->methodMap['id'] = 'createTarget';
            }

            protected function createTarget(): object
            {
                return (object) ['during' => $this->flag];
            }

            public function loading(): array
            {
                return $this->loading;
            }
        };
        self::assertTrue($container->get('id')->during);
        self::assertTrue($container->flag);
        self::assertSame([], $container->loading());
    }

    public function testDynamicMethodNameAndNullFileRemainLive()
    {
        $container = new class extends Container {
            public string $name = 'first';

            public function __construct()
            {
                parent::__construct();

                $this->fileMap['id'] = null;
                $this->methodMap['id'] = &$this->name;
            }

            public function __call(string $name, array $arguments): object
            {
                return (object) ['name' => $name, 'arguments' => $arguments, 'loading' => $this->loading];
            }
        };
        $first = $container->get('id');
        self::assertSame('first', $first->name);
        self::assertSame([$container], $first->arguments);
        self::assertSame(['id' => true], $first->loading);
        $container->name = "second\0name";
        self::assertSame($container->{$container->name}()->name, $container->get('id')->name);
    }

    public function testMissingServiceSuggestionsRunAfterClearingTheGuard()
    {
        $container = new class extends Container {
            public array $observed;

            public function getServiceIds(): array
            {
                $this->observed = $this->loading;

                return ['example'];
            }
        };
        try {
            $container->get('exampel');
            self::fail('A required miss must throw.');
        } catch (ServiceNotFoundException $e) {
            self::assertSame(['example'], $e->getAlternatives());
        }
        self::assertSame([], $container->observed);
    }
}
