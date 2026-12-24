<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace SymfonyRust\Integration\DumperNames;

use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Controller\ContainerControllerResolver;
use Symfony\Component\HttpKernel\HttpKernel;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

class Storefront extends Container
{
    protected function getPageService()
    {
        throw new \LogicException('The generated container reused an inherited method.');
    }
}

final class Label
{
    public function __construct(public string $text)
    {
    }
}

final class Catalog
{
    public function __construct(private Label $shop, private Label $cart)
    {
    }

    public function show(string $slug): Response
    {
        return new Response($this->shop->text.' '.$slug.' '.$this->cart->text);
    }
}

[, $mode, $phase, $file] = $argv;
if (('rust' === $mode) !== \extension_loaded('symfony_rust')) {
    throw new \LogicException('Unexpected dumper backend.');
}

if ('compile' === $phase) {
    $builder = new ContainerBuilder();
    $builder->register('Shop\Page', Label::class)->setPublic(true)->addArgument('Books');
    $builder->register('Cart\Page', Label::class)->setPublic(true)->addArgument('Checkout');
    $builder->register('catalog.page', Catalog::class)
        ->setPublic(true)
        ->setArguments([new Reference('Shop\Page'), new Reference('Cart\Page')]);
    $builder->register('events', EventDispatcher::class);
    $builder->register('resolver', ContainerControllerResolver::class)
        ->addArgument(new Reference('service_container'));
    $builder->register('kernel', HttpKernel::class)
        ->setPublic(true)
        ->setArguments([new Reference('events'), new Reference('resolver')]);
    $builder->compile();
    $dumper = new PhpDumper($builder);
    $options = ['class' => 'CompiledShop', 'base_class' => Storefront::class, 'build_time' => 1234567890];
    $code = $dumper->dump($options);
    $files = $dumper->dump($options + ['as_files' => true, 'inline_factories' => false]);
    foreach (['getPage2Service', 'getPage3Service', 'getCatalog_PageService'] as $method) {
        if (!str_contains($code, 'function '.$method.'(') || !\in_array($method.'.php', array_map('basename', array_keys($files)), true)) {
            throw new \LogicException('Unexpected generated factory name.');
        }
    }
    $files['app.php'] = $code;
    foreach ($files as $name => $source) {
        $target = $file.'/'.$name;
        if (!is_dir(\dirname($target))) {
            mkdir(\dirname($target), 0o700, true);
        }
        if (\strlen($source) !== file_put_contents($target, $source)) {
            throw new \LogicException('Incomplete application cache.');
        }
    }

    return;
}

if ('run' !== $phase) {
    throw new \LogicException('Unexpected application operation.');
}
$container = require $file;
if (!$container instanceof Storefront) {
    $container = new \CompiledShop();
}
$routes = new RouteCollection();
$routes->add('show', new Route('/items/{slug}', ['_controller' => 'catalog.page::show']));
$matcher = new UrlMatcher($routes, new RequestContext());
$previous = null;
for ($i = 0; $i < 20; ++$i) {
    $kernel = $container->get('kernel');
    $request = Request::create('/items/book-'.$i);
    $request->attributes->add($matcher->matchRequest($request));
    $response = $kernel->handle($request);
    if (200 !== $response->getStatusCode() || 'Books book-'.$i.' Checkout' !== $response->getContent()
        || $previous === $kernel || $kernel !== $container->get('kernel')
    ) {
        throw new \LogicException('Unexpected controller response or kernel lifetime.');
    }
    $kernel->terminate($request, $response);
    $previous = $kernel;
    $container->reset();
}
echo "20\n";
