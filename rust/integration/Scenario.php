<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace SymfonyRustIntegration;

use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Kernel\AbstractBundle;
use Symfony\Component\DependencyInjection\Kernel\ServicesBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\EventDispatcher\CompiledEventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver;
use Symfony\Component\HttpKernel\Controller\ControllerResolver;
use Symfony\Component\HttpKernel\Debug\TraceableEventDispatcher;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\HttpKernel;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Stopwatch\Stopwatch;
use Symfony\Contracts\Service\ShutdownInterface;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

final class LifecycleKernel extends Kernel
{
    public function __construct(private string $directory, bool $debug)
    {
        parent::__construct('life_'.substr(hash('sha256', $directory), 0, 12), $debug);
    }

    public function registerBundles(): iterable
    {
        yield new ServicesBundle();
        yield new LifecycleBundle();
    }

    public function registerContainerConfiguration(LoaderInterface $loader): void
    {
    }

    public function getProjectDir(): string
    {
        return \dirname(__DIR__, 2);
    }

    public function getCacheDir(): string
    {
        return $this->directory.'/cache';
    }

    public function getLogDir(): string
    {
        return $this->directory.'/log';
    }
}

final class LifecycleBundle extends AbstractBundle
{
    public function loadExtension(array $config, ContainerConfigurator $configurator, ContainerBuilder $container): void
    {
        $container->register('request_stack', RequestStack::class)->setPublic(true);
        $container->register('controller_resolver', ControllerResolver::class);
        $container->register('argument_resolver', ArgumentResolver::class);
        $container->register('http_kernel', HttpKernel::class)
            ->setArguments([new Reference('event_dispatcher'), new Reference('controller_resolver'), new Reference('request_stack'), new Reference('argument_resolver')])
            ->setPublic(true);
        $container->register(LifecycleListener::class)->setAutoconfigured(true)->setPublic(true);
        if ($container->getParameter('kernel.debug')) {
            $container->register('stopwatch', Stopwatch::class)->setPublic(true);
            $container->register('traceable', TraceableEventDispatcher::class)
                ->setDecoratedService('event_dispatcher')
                ->setArguments([new Reference('traceable.inner'), new Reference('stopwatch'), null, new Reference('request_stack')])
                ->addTag('kernel.reset', ['method' => 'reset']);
        }
    }
}

final class LifecycleListener implements ShutdownInterface
{
    public static int $constructed = 0;
    public static array $resets = [];
    public static array $frames = [];
    public int $requests = 0;
    public int $terminations = 0;

    public function __construct()
    {
        ++self::$constructed;
    }

    #[AsEventListener(KernelEvents::REQUEST, priority: 100)]
    public function onRequest(RequestEvent $event): void
    {
        ++$this->requests;
        self::$frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');
        if ('/early' === $event->getRequest()->getPathInfo()) {
            $event->setResponse(new Response('early'));
        }
    }

    #[AsEventListener(KernelEvents::EXCEPTION)]
    public function onException(ExceptionEvent $event): void
    {
        $event->setResponse(new Response('handled:'.$event->getThrowable()->getMessage(), 500));
    }

    #[AsEventListener(KernelEvents::TERMINATE)]
    public function onTerminate(TerminateEvent $event): void
    {
        ++$this->terminations;
    }

    public function reset(bool $shutdown = false): void
    {
        self::$resets[] = $shutdown;
        $this->requests = $this->terminations = 0;
    }
}

final class Scenario
{
    public static function run(string $directory, bool $debug, int $iterations = 30): array
    {
        LifecycleListener::$constructed = 0;
        LifecycleListener::$resets = LifecycleListener::$frames = [];
        $kernel = new LifecycleKernel($directory, $debug);
        $kernel->boot();
        $container = $kernel->getContainer();
        $dispatcher = $container->get('event_dispatcher');
        self::check($dispatcher instanceof ($debug ? TraceableEventDispatcher::class : CompiledEventDispatcher::class), 'Unexpected dispatcher class.');
        self::check(0 === LifecycleListener::$constructed, 'Boot instantiated a listener.');
        $stack = $container->get('request_stack');
        $twig = new Environment(new ArrayLoader(['response' => '{{ value }}']), ['autoescape' => 'html']);
        $listener = null;
        $weakRequests = [];
        $sample = [];
        for ($i = 0; $i < $iterations; ++$i) {
            $request = Request::create('/main');
            $request->attributes->set('_controller', static function () use ($kernel, $twig): Response {
                $child = Request::create('/child');
                $child->attributes->set('_controller', static fn () => new Response('child'));
                $response = $kernel->handle($child, HttpKernelInterface::SUB_REQUEST);

                return new Response($twig->render('response', ['value' => '<'.$response->getContent().'>']));
            });
            $response = $kernel->handle($request);
            $kernel->terminate($request, $response);
            $listener ??= $container->get(LifecycleListener::class);
            self::check('&lt;child&gt;' === $response->getContent(), 'Nested controller or Twig output changed.');
            self::check(2 === $listener->requests && 1 === $listener->terminations, 'Services were reset during a subrequest or not reset before the next main request.');
            self::check(null === $stack->getCurrentRequest(), 'A request remained on the stack.');
            if ($debug) {
                self::check(1 === \count($dispatcher->getCalledListeners($request)) && 3 === \count($dispatcher->getCalledListeners()), 'Debug reports leaked across requests.');
            }
            $weakRequests[] = \WeakReference::create($request);
            unset($request, $response);
            gc_collect_cycles();
            if ($i >= 5) {
                $sample[] = memory_get_usage();
            }
        }
        self::check(1 === LifecycleListener::$constructed, 'A shared listener was recreated between requests.');
        $native = \in_array($debug ? 'symfony_rust_call_listeners' : 'symfony_rust_compiled_dispatch', LifecycleListener::$frames, true);
        self::check(\extension_loaded('symfony_rust') === $native, 'The selected event backend was not used.');
        $request = Request::create('/error');
        $request->attributes->set('_controller', static fn () => throw new \RuntimeException(message: 'expected'));
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);
        self::check(500 === $response->getStatusCode() && 'handled:expected' === $response->getContent(), 'Exception dispatch changed.');
        self::check(null === $stack->getCurrentRequest(), 'The exception left a request on the stack.');
        $early = Request::create('/early');
        $early->attributes->set('_controller', static fn () => throw new \LogicException('A stopped request reached its controller.'));
        $response = $kernel->handle($early);
        $kernel->terminate($early, $response);
        self::check('early' === $response->getContent(), 'Early response propagation changed.');
        $weakListener = \WeakReference::create($listener);
        unset($listener, $request, $early, $response);
        $kernel->shutdown();
        self::check(true === end(LifecycleListener::$resets), 'Shutdown did not reach the listener.');
        if (!$debug) {
            self::check(null === $weakListener->get(), 'The compiled dispatcher retained its service cache after shutdown.');
        }
        unset($container, $dispatcher, $stack);
        gc_collect_cycles();
        self::check(null === $weakListener->get(), 'Shutdown retained a listener.');
        foreach ($weakRequests as $weak) {
            self::check(null === $weak->get(), 'Shutdown retained a request.');
        }
        self::check(!$sample || max($sample) - min($sample) < 1024 * 1024, 'Memory grew beyond the lifecycle smoke-test budget.');

        return ['iterations' => $iterations, 'nested' => true, 'exception' => true, 'early_response' => true, 'shutdown' => true, 'collected' => true, 'native' => $native];
    }

    public static function check(bool $condition, string $message): void
    {
        if (!$condition) {
            throw new \RuntimeException($message);
        }
    }
}
