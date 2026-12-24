<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace SymfonyRust\Integration\ContainerMaps;

use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Controller\ContainerControllerResolver;
use Symfony\Component\HttpKernel\HttpKernel;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

final class Catalog
{
    public function show(string $slug): Response
    {
        return new Response('Book '.$slug);
    }
}

[, $mode, $phase, $file] = $argv;
if (('rust' === $mode) !== \extension_loaded('symfony_rust')) {
    throw new \LogicException('Unexpected alias backend.');
}

if ('compile' === $phase) {
    $builder = new ContainerBuilder();
    $builder->register('catalog.controller', Catalog::class)->setPublic(true);
    $builder->setAlias('route.book', 'shop.controller')->setPublic(true);
    $builder->setAlias('shop.controller', 'catalog.controller')->setPublic(true);
    $builder->compile();

    $dumper = new PhpDumper($builder);
    $options = ['class' => 'CompiledShop', 'build_time' => 1234567890];
    $files = $dumper->dump($options + ['as_files' => true, 'inline_factories' => false]);
    $files['app.php'] = $dumper->dump($options);
    foreach (['route.book', 'shop.controller'] as $name) {
        if (!str_contains($files['app.php'], "'".$name."' => 'catalog.controller'")) {
            throw new \LogicException('Unexpected generated alias target.');
        }
    }
    foreach ($files as $name => $source) {
        $target = $file.'/'.$name;
        if (!is_dir(\dirname($target))) {
            mkdir(\dirname($target), 0o700, true);
        }
        if (\strlen($source) !== file_put_contents($target, $source)) {
            throw new \LogicException('Incomplete alias cache.');
        }
    }

    return;
}

if ('run' !== $phase) {
    throw new \LogicException('Unexpected cache operation.');
}
$app = require $file;
if (!$app instanceof Container) {
    $app = new \CompiledShop();
}
$kernel = new HttpKernel(new EventDispatcher(), new ContainerControllerResolver($app));
$previous = null;
for ($i = 0; $i < 20; ++$i) {
    $request = Request::create('/books/'.$i);
    $request->attributes->add(['_controller' => 'route.book::show', 'slug' => 'page-'.$i]);
    $response = $kernel->handle($request);
    $controller = $app->get('route.book');
    if (200 !== $response->getStatusCode() || 'Book page-'.$i !== $response->getContent()
        || $previous === $controller || $controller !== $app->get('shop.controller') || $controller !== $app->get('catalog.controller')
    ) {
        throw new \LogicException('Unexpected controller response or alias lifetime.');
    }
    $kernel->terminate($request, $response);
    $previous = $controller;
    $app->reset();
}
echo "20\n";
