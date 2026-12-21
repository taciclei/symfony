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

final class ContainerAvailabilityTest extends TestCase
{
    public function testTheFirstAliasWinsAndLookupDoesNotFollowASecondOne()
    {
        $container = new class extends Container {
            public function __construct()
            {
                parent::__construct();

                $this->services = ['original' => new stdClass(), 'third' => new stdClass(), 'service_container' => new stdClass()];
                $this->aliases = ['original' => 'second', 'second' => 'third', 'own' => 'service_container', 'cycle' => 'cycle'];
            }
        };
        self::assertFalse($container->has('original'));
        self::assertFalse($container->initialized('original'));
        self::assertTrue($container->has(id: 'second'));
        self::assertTrue($container->initialized(id: 'second'));
        self::assertTrue($container->has('own'));
        self::assertFalse($container->initialized('own'));
        self::assertFalse($container->has('cycle'));
        self::assertFalse($container->initialized('cycle'));
        $container->set('original', new stdClass());
        self::assertTrue($container->has('original'));
        self::assertTrue($container->initialized('original'));
    }

    public function testLookupDoesNotCreateServicesOrInitializeALazyObject()
    {
        $container = new class extends Container {
            public int $calls = 0;

            public function __construct()
            {
                parent::__construct();

                $this->methodMap = ['shared' => 'createShared'];
                $this->aliases = ['lookup' => 'shared'];
                $this->fileMap = ['file' => 'unused.php'];
                $this->factories['factory'] = static fn () => throw new LogicException('factory called');
                $this->privates['private'] = new stdClass();
            }

            protected function createShared(): object
            {
                ++$this->calls;

                return $this->services['shared'] = new stdClass();
            }
        };
        self::assertTrue($container->has('file'));
        self::assertFalse($container->initialized('file'));
        self::assertFalse($container->has('factory'));
        self::assertFalse($container->has('private'));
        self::assertTrue($container->has('lookup'));
        self::assertFalse($container->initialized('lookup'));
        self::assertSame(0, $container->calls);
        self::assertSame($container->get('lookup'), $container->get('shared'));
        self::assertSame(1, $container->calls);
        self::assertTrue($container->initialized('lookup'));
        $container->reset();
        self::assertTrue($container->has('lookup'));
        self::assertFalse($container->initialized('lookup'));
        self::assertSame(1, $container->calls);

        $reflection = new ReflectionClass(Container::class);
        $lazy = $reflection->newLazyGhost(static fn () => throw new LogicException('unexpected initialization'));
        $container->set('lazy', $lazy);
        self::assertTrue($container->has('lazy'));
        self::assertTrue($container->initialized('lazy'));
        self::assertTrue($reflection->isUninitializedLazyObject($lazy));
    }

    public function testServiceAndAliasReferencesAreReadEveryTime()
    {
        $target = '0007';
        $service = new stdClass();
        $container = new class($target, $service) extends Container {
            public function __construct(mixed &$target, ?object &$service)
            {
                parent::__construct();

                $this->aliases['alias'] = &$target;
                $this->services[7] = &$service;
                $this->services["a\0\xff"] = new stdClass();
                $this->methodMap['missing'] = null;
            }
        };
        self::assertFalse($container->has('alias'));
        self::assertFalse($container->has('missing'));
        $target = '7';
        self::assertTrue($container->initialized('alias'));
        $target = 7;
        self::assertTrue($container->has('alias'));
        $service = null;
        self::assertFalse($container->initialized('alias'));
        $target = "a\0\xff";
        self::assertTrue($container->has('alias'));
        self::assertTrue($container->initialized('alias'));
        $target = null;
        self::assertFalse($container->has('alias'));
    }

    public function testAPropertyHookCanChangeTheSecondRead()
    {
        $container = new class extends Container {
            public int $reads = 0;
            protected array $aliases {
                get => ['alias' => 1 === ++$this->reads ? 'missing' : 'active'];
            }
        };
        $container->set('active', new stdClass());
        $container->reads = 0;
        self::assertTrue($container->has('alias'));
        self::assertSame(2, $container->reads);
        $container->reads = 0;
        self::assertTrue($container->initialized('alias'));
        self::assertSame(2, $container->reads);
    }

    public function testFailedConstructionLeavesTheDeclarationAvailable()
    {
        $container = new class extends Container {
            public bool $fail = true;

            public function __construct()
            {
                parent::__construct();

                $this->methodMap['loop'] = 'createLoop';
            }

            protected function createLoop(): object
            {
                return $this->services['loop'] = $this->fail ? $this->get('loop') : new stdClass();
            }
        };
        try {
            $container->get('loop');
            self::fail('Expected the circular reference to be reported.');
        } catch (ServiceCircularReferenceException $e) {
            self::assertSame(['loop', 'loop'], $e->getPath());
        }
        self::assertTrue($container->has('loop'));
        self::assertFalse($container->initialized('loop'));
        $container->fail = false;
        self::assertInstanceOf(stdClass::class, $container->get('loop'));
        self::assertTrue($container->initialized('loop'));
    }

    public function testMethodsAllowParentCallsAndRetainTheOriginalSignature()
    {
        $container = new class extends Container {
            public array $calls = [];

            public function has(string $id): bool
            {
                $this->calls[] = $id;

                return parent::has($id);
            }
        };
        self::assertTrue($container->has('service_container', 1));
        self::assertFalse($container->initialized('service_container', 1));
        self::assertSame(['service_container'], $container->calls);
        foreach (['has', 'initialized'] as $name) {
            $method = new ReflectionMethod(Container::class, $name);
            self::assertSame(Container::class, $method->getDeclaringClass()->name);
            self::assertTrue($method->isPublic());
            self::assertFalse($method->isFinal());
            self::assertSame('bool', (string) $method->getReturnType());
            self::assertSame(1, $method->getNumberOfRequiredParameters());
            self::assertSame('id', $method->getParameters()[0]->name);
            self::assertSame('string', (string) $method->getParameters()[0]->getType());
        }
    }
}
