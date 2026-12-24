<?php

// A kernel with a container, where kernel.terminate can have listeners.
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Controller\ControllerResolver;
use Symfony\Component\HttpKernel\HttpKernel;
use Symfony\Component\HttpKernel\Kernel;

require dirname(__DIR__, 2).'/test-runtime/vendor/autoload.php';

return new class('server', false) extends Kernel {
    private int $count = 0;

    public function registerBundles(): iterable
    {
        return [];
    }

    public function registerContainerConfiguration(LoaderInterface $loader): void
    {
        $loader->load(static function (ContainerBuilder $container): void {
            $container->register('event_dispatcher', EventDispatcher::class)->setPublic(true);
            $container->register('resolver', ControllerResolver::class);
            $container->register('stack', RequestStack::class);
            $container->register('http_kernel', HttpKernel::class)->setPublic(true)
                ->setArguments([new Reference('event_dispatcher'), new Reference('resolver'), new Reference('stack')]);
        });
    }

    public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = true): Response
    {
        $request->attributes->set('_controller', fn () => new Response(getmypid().' '.++$this->count));
        if ($file = $request->query->get('listen')) {
            $this->container->get('event_dispatcher')->addListener('kernel.terminate', static function () use ($file) {
                usleep(400_000);
                file_put_contents($file, 'done', \FILE_APPEND);
            });
        }

        return parent::handle($request, $type, $catch);
    }

    public function getProjectDir(): string
    {
        return __DIR__;
    }

    public function getCacheDir(): string
    {
        return getenv('KERNEL_CACHE');
    }

    public function getLogDir(): string
    {
        return $this->getCacheDir();
    }
};
