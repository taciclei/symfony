<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\ClosureLoader;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Routing\Router;

require dirname(__DIR__, 2).'/test-runtime/vendor/autoload.php';

final class HiddenRoutes
{
    public static function router(): Router
    {
        return new Router(new ClosureLoader(), static function (): RouteCollection {
            $routes = new RouteCollection();
            foreach ([
                // Hidden by GET /native/{id}
                'same' => new Route('/native/{number}', [], ['number' => '\d+']),
                'static' => new Route('/native/list', methods: ['GET']),
                'optional' => new Route('/native/{a}/{b}', ['b' => 1]),
                'part' => new Route('/native/x-{a}.{_format}', [], ['_format' => 'json|xml']),
                'slashes' => new Route('/{path}', [], ['path' => '.+'], host: 'example.org'),
                'unusual' => new Route('/native/{code}', [], ['code' => 'Q{7}']),
                // Not hidden
                'post' => new Route('/native/{a}', methods: ['POST']),
                'longer' => new Route('/native/{a}/edit'),
                'other' => new Route('/natives/{a}'),
                'locale' => new Route('/{_locale}/{a}', [], ['_locale' => 'en|fr']),
                // Hidden by POST /native
                'create' => new Route('/native', methods: ['POST', 'PUT'], condition: 'true'),
            ] as $name => $route) {
                $routes->add($name, $route);
            }

            return $routes;
        });
    }
}

return new class('routes', false) extends Kernel {
    public function registerBundles(): iterable
    {
        return [];
    }

    public function registerContainerConfiguration(LoaderInterface $loader): void
    {
        $loader->load(static function (ContainerBuilder $container): void {
            $container->register('router', Router::class)->setPublic(true)->setFactory([HiddenRoutes::class, 'router']);
        });
    }

    public function getProjectDir(): string
    {
        return __DIR__;
    }

    public function getCacheDir(): string
    {
        return getenv('KERNEL_CACHE').'-routes';
    }

    public function getLogDir(): string
    {
        return $this->getCacheDir();
    }
};
