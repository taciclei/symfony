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

final class ContainerRecoveryTest extends TestCase
{
    public function testCyclePreservesKeyTypesHolesAndTheResolvedString()
    {
        self::assertTrue(class_exists(ServiceCircularReferenceException::class));
        $container = new class extends Container {
            public function prepare(array $loading, string $id): void
            {
                $this->aliases['link'] = $id;
                $this->loading = $loading;
                unset($this->loading['hole']);
            }

            public function active(): array
            {
                return $this->loading;
            }
        };

        foreach ([
            ['7', ["raw\0\xFF" => null, 'hole' => true, -8 => true, 7 => false]],
            ['1', [false, true, true]],
            ['-1', ['other' => true, -1 => 0]],
            ["x\0y", ['01' => false, "x\0y" => true]],
        ] as [$id, $loading]) {
            $container->prepare($loading, $id);
            unset($loading['hole']);
            try {
                $container->get('link');
                self::fail('A service in progress must report its cycle.');
            } catch (ServiceCircularReferenceException $e) {
                self::assertSame($id, $e->getServiceId());
                self::assertSame([...array_keys($loading), $id], $e->getPath());
            }
            self::assertSame($loading, $container->active());
        }
    }

    public function testRemovingAPublicServiceCanReplaceThePrivateMap()
    {
        $container = new class extends Container {
            public array $trace = [];
            public array $replacement = [];
            private bool $retry = false;

            public function __construct()
            {
                parent::__construct();

                $this->aliases['link'] = '7';
                $this->methodMap[7] = 'build';
            }

            protected function build(): object
            {
                if ($this->retry) {
                    return $this;
                }

                $this->retry = true;
                $this->services[7] = new class($this) {
                    public function __construct(private object $container)
                    {
                    }

                    public function __destruct()
                    {
                        $this->container->replaceMap(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS, 2)[1]['function']);
                    }
                };

                throw new LogicException('incomplete');
            }

            public function replaceMap(string $caller): void
            {
                $this->trace = [$caller, $this->services, $this->loading];
                $this->replacement = [7 => $this, 'keep' => true];
                $this->privates = &$this->replacement;
            }
        };

        try {
            $container->get('link');
            self::fail('A failed construction must propagate.');
        } catch (LogicException $e) {
            self::assertSame('incomplete', $e->getMessage());
        }

        self::assertSame(['make', [], [7 => true]], $container->trace);
        self::assertSame(['keep' => true], $container->replacement);
        self::assertSame($container, $container->get('link'));
    }

    public function testPrivateNullEntryIsRemovedWithoutChangingASnapshot()
    {
        $container = new class extends Container {
            public array $snapshot;
            private mixed $value = null;

            public function __construct()
            {
                parent::__construct();

                $this->methodMap['failed'] = 'build';
            }

            protected function build(): never
            {
                $this->privates['failed'] = &$this->value;
                $this->privates['keep'] = $this;
                $this->snapshot = $this->privates;

                throw new LogicException('private');
            }

            public function remaining(): array
            {
                $this->value = 42;

                return [$this->loading, $this->privates];
            }
        };

        try {
            $container->get('failed');
            self::fail('The failed service must be discarded.');
        } catch (LogicException $e) {
            self::assertSame('private', $e->getMessage());
        }

        self::assertSame([[], ['keep' => $container]], $container->remaining());
        self::assertSame(['failed' => 42, 'keep' => $container], $container->snapshot);
    }

    public function testDestructorFailureInterruptsCleanupButReleasesTheGuard()
    {
        $container = new class extends Container {
            public function __construct()
            {
                parent::__construct();

                $this->methodMap['broken'] = 'build';
            }

            protected function build(): never
            {
                $this->privates['broken'] = $this;
                $this->services['broken'] = new class {
                    public function __destruct()
                    {
                        throw new DomainException('destructor');
                    }
                };

                throw new LogicException('factory');
            }

            public function state(): array
            {
                return [$this->services, $this->privates, $this->loading];
            }
        };

        try {
            $container->get('broken');
            self::fail('The destructor must run during cleanup.');
        } catch (DomainException $e) {
            self::assertSame('destructor', $e->getMessage());
        }
        self::assertSame([[], ['broken' => $container], []], $container->state());
    }

    public function testPrivateMapHooksRunInContainerScope()
    {
        $container = new class extends Container {
            public int $reads = 0;
            protected array $privates = [] {
                &get {
                    ++$this->reads;

                    return $this->privates;
                }
            }

            public function __construct()
            {
                parent::__construct();

                $this->methodMap['hook'] = 'build';
            }

            protected function build(): never
            {
                $this->privates['hook'] = $this;

                throw new LogicException('hook');
            }

            public function entries(): array
            {
                return $this->privates;
            }
        };

        try {
            $container->get('hook');
            self::fail('A hooked map still requires cleanup.');
        } catch (LogicException $e) {
            self::assertSame('hook', $e->getMessage());
        }

        self::assertSame(2, $container->reads);
        self::assertSame([], $container->entries());
    }
}
