<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Exception\BadRequestException;
use Symfony\Component\HttpFoundation\ParameterBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Controller\ContainerControllerResolver;
use Symfony\Component\HttpKernel\Controller\ControllerResolver;

final class KernelControllerSelectionTest extends TestCase
{
    #[DataProvider('provideEmptyAttributes')]
    public function testMissingControllerLogsExactlyOnce(array $attributes)
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')->with('Unable to look for the controller as the "_controller" parameter is missing.');
        $resolver = new ControllerResolver($logger);
        $request = new Request(attributes: $attributes);
        self::assertFalse($resolver->getController($request));

        $request->attributes->set('_controller', $action = static fn () => 1);
        self::assertSame($action, $resolver->getController($request));
    }

    public static function provideEmptyAttributes(): iterable
    {
        yield 'missing' => [[]];
        yield 'null' => [['_controller' => null]];
        yield 'empty array' => [['_controller' => []]];
        yield 'false string' => [['_controller' => '0']];
    }

    public function testReferencesStayLiveWithoutWritingTheResultBack()
    {
        $action = [SelectedController::class, 'view'];
        $flag = false;
        $request = new Request(attributes: ['_controller' => &$action, '_check_controller_is_allowed' => &$flag]);
        $resolver = new ControllerResolver();
        self::assertSame('view', $resolver->getController($request)());
        self::assertSame([SelectedController::class, 'view'], $action);
        $action = new SelectedController();
        self::assertSame($action, $resolver->getController($request));
        $flag = '1';
        $this->expectException(BadRequestException::class);
        $resolver->getController($request);
    }

    public function testContainerIsConsultedBeforeReadingTheFlag()
    {
        $request = new Request(attributes: ['_controller' => 'catalog::view', '_check_controller_is_allowed' => true]);
        $service = new SelectedController();
        $container = $this->createMock(ContainerInterface::class);
        $container->expects($this->once())->method('has')->with('catalog')->willReturn(true);
        $container->expects($this->once())->method('get')->with('catalog')->willReturnCallback(static function () use ($request, $service) {
            $request->initialize(attributes: ['_controller' => 'strlen']);

            return $service;
        });
        $resolver = new ContainerControllerResolver($container);
        self::assertSame([$service, 'view'], $resolver->getController($request));
        self::assertSame('strlen', $resolver->getController($request));
    }

    public function testFactoryCanEnableChecksDuringResolution()
    {
        $request = new Request(attributes: ['_controller' => SelectedController::class]);
        $resolver = new class($request) extends ControllerResolver {
            public function __construct(private Request $request)
            {
                parent::__construct();
            }

            protected function instantiateController(string $class): object
            {
                $this->request->attributes->set('_check_controller_is_allowed', true);

                return parent::instantiateController($class);
            }
        };

        $this->expectException(BadRequestException::class);
        $this->expectExceptionMessage('SelectedController::__invoke()');
        $resolver->getController($request);
    }

    public function testOverriddenGetKeepsItsArgumentsAndCallOrder()
    {
        $request = new Request();
        $bag = new class extends ParameterBag {
            public array $reads = [];

            public function get(string $key, mixed $default = null): mixed
            {
                $this->reads[] = func_get_args();

                return '_controller' === $key ? 'strlen' : $default;
            }
        };
        (new ReflectionProperty(Request::class, 'attributes'))->setRawValue($request, $bag);
        self::assertSame('strlen', (new ControllerResolver())->getController($request));
        self::assertSame([['_controller'], ['_check_controller_is_allowed', false]], $bag->reads);
    }

    public function testLazyRequestInitializesOnlyOnce()
    {
        $count = 0;
        $service = new SelectedController();
        $request = (new ReflectionClass(Request::class))->newLazyGhost(static function (Request $request) use (&$count, $service) {
            ++$count;
            $request->__construct(attributes: ['_controller' => $service, '_check_controller_is_allowed' => true]);
        });
        $resolver = new ControllerResolver();
        $resolver->allowControllers([SelectedController::class]);
        self::assertSame($service, $resolver->getController($request));
        self::assertSame($service, $resolver->getController($request));
        self::assertSame(1, $count);
    }

    public function testResolverDoesNotRetainTheControllerOrRequest()
    {
        $request = new Request();
        $ref = WeakReference::create($request);
        $request->attributes->set('_controller', static fn () => $request);
        $resolver = new ControllerResolver();
        self::assertSame($request, $resolver->getController($request)());
        unset($request);
        gc_collect_cycles();
        self::assertNull($ref->get());
    }
}

final class SelectedController
{
    public function __invoke(): string
    {
        return 'index';
    }

    public function view(): string
    {
        return 'view';
    }
}
