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

final class ContainerOptionalServiceTest extends TestCase
{
    public function testLiveSourcesAndFactoriesStillRunForOptionalServices()
    {
        $container = new class extends Container {
            public array $trace = [];

            public function __construct()
            {
                parent::__construct();

                $this->aliases['link'] = 'target';
            }

            public function declareMethod()
            {
                $this->methodMap['target'] = 'createTarget';
            }

            public function declareFile()
            {
                $this->fileMap['target'] = 'target.php';
            }

            public function declareFactory()
            {
                $this->factories['target'] = function ($container, $id, $mode) {
                    $this->trace[] = [$id, $mode];

                    return $container;
                };
            }

            protected function createTarget(): object
            {
                $this->trace[] = 'method';

                return $this;
            }

            protected function load(string $file): mixed
            {
                $this->trace[] = $file;

                return $this;
            }
        };
        self::assertNull($container->get('link', Container::NULL_ON_INVALID_REFERENCE));
        $container->declareMethod();
        self::assertNull($container->get('link', Container::IGNORE_ON_UNINITIALIZED_REFERENCE));
        self::assertSame($container, $container->get('link', Container::NULL_ON_INVALID_REFERENCE));
        $container->declareFile();
        self::assertNull($container->get('target', Container::IGNORE_ON_UNINITIALIZED_REFERENCE));
        self::assertSame($container, $container->get('target', Container::IGNORE_ON_INVALID_REFERENCE));
        $container->declareFactory();
        self::assertSame($container, $container->get('link', Container::IGNORE_ON_UNINITIALIZED_REFERENCE));
        self::assertSame(['method', 'target.php', ['target', Container::IGNORE_ON_UNINITIALIZED_REFERENCE]], $container->trace);
    }

    public function testReentrantLookupChecksLoadingBeforeSkippingConstruction()
    {
        $container = new class extends Container {
            public function __construct()
            {
                parent::__construct();

                $this->aliases['link'] = 'target';
                $this->methodMap['target'] = 'createTarget';
            }

            protected function createTarget(): object
            {
                return $this->get('link', self::IGNORE_ON_UNINITIALIZED_REFERENCE);
            }

            public function loading(): array
            {
                return $this->loading;
            }
        };
        self::assertNull($container->get('absent', Container::NULL_ON_INVALID_REFERENCE));
        try {
            $container->get('target', Container::NULL_ON_INVALID_REFERENCE);
            self::fail('The inner lookup must detect the active service.');
        } catch (ServiceCircularReferenceException $e) {
            self::assertSame(['target', 'target'], $e->getPath());
        }
        self::assertSame([], $container->loading());
        self::assertNull($container->get('link', Container::IGNORE_ON_UNINITIALIZED_REFERENCE));
    }

    public function testNumericAliasAndNullEntryPreserveLoadingArrayChanges()
    {
        $container = new class extends Container {
            public function __construct()
            {
                parent::__construct();

                $this->aliases['number'] = '77';
                $this->loading['absent'] = null;
            }

            public function append(): array
            {
                $this->loading[] = true;

                return $this->loading;
            }
        };
        self::assertNull($container->get('prime', Container::NULL_ON_INVALID_REFERENCE));
        self::assertNull($container->get('absent', Container::NULL_ON_INVALID_REFERENCE));
        self::assertNull($container->get('number', Container::IGNORE_ON_UNINITIALIZED_REFERENCE));
        self::assertSame([78 => true], $container->append());
    }

    public function testLoadingPropertyHooksRemainObservable()
    {
        $container = new class extends Container {
            public int $reads = 0;
            protected array $loading {
                &get {
                    ++$this->reads;

                    return $this->loading;
                }
            }

            public function __construct()
            {
                parent::__construct();

                $this->loading = [];
            }
        };
        self::assertNull($container->get('prime', Container::NULL_ON_INVALID_REFERENCE));
        $container->reads = 0;
        self::assertNull($container->get('absent', Container::IGNORE_ON_UNINITIALIZED_REFERENCE));
        self::assertSame(3, $container->reads);
    }

    public function testRequiredLookupsStillReportAnUnknownService()
    {
        $container = new Container();
        self::assertNull($container->get('absent', Container::NULL_ON_INVALID_REFERENCE));
        $this->expectException(ServiceNotFoundException::class);
        $container->get('absent');
    }
}
