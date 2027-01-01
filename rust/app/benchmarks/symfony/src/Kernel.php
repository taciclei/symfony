<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Shop;

use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

final class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new SecurityBundle();
    }

    public function getProjectDir(): string
    {
        return \dirname(__DIR__);
    }

    public function getCacheDir(): string
    {
        return getenv('CACHE');
    }

    public function getLogDir(): string
    {
        return $this->getCacheDir();
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', [
            'secret' => 'benchmark',
            'http_method_override' => false,
            'handle_all_throwables' => true,
            'php_errors' => ['log' => false],
            'router' => ['utf8' => true],
            'serializer' => ['enabled' => true],
            'validation' => ['enabled' => true],
            'property_info' => ['enabled' => true],
        ]);
        $container->extension('security', [
            'providers' => ['users' => ['memory' => ['users' => ['ada' => ['roles' => ['ROLE_API']]]]]],
            'firewalls' => ['api' => [
                'pattern' => '^/api',
                'stateless' => true,
                'provider' => 'users',
                'access_token' => ['token_handler' => TokenHandler::class],
            ]],
            'access_control' => [['path' => '^/api', 'roles' => 'ROLE_API']],
        ]);

        $services = $container->services()->defaults()->autowire()->autoconfigure();
        $services->set(TokenHandler::class);
        $services->set(Products::class, str_starts_with(getenv('SHOP_DATABASE'), 'mysql:') ? MysqlProducts::class : Products::class);
        $services->set(Api::class)->tag('controller.service_arguments')->public();
        $services->set('logger', NullLogger::class);
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->import(Api::class, 'attribute');
    }
}
