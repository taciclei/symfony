<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace SymfonyRust\Integration\FactoryMaps;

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
    public function __construct(private string $label)
    {
    }

    public function show(string $slug): Response
    {
        return new Response($this->label.' '.$slug);
    }
}

[, $mode, $phase, $file] = $argv;
if (('rust' === $mode) !== \extension_loaded('symfony_rust')) {
    throw new \LogicException('Unexpected factory backend.');
}

if ('compile' === $phase) {
    $builder = new ContainerBuilder();
    $builder->register('catalog.controller', Catalog::class)->setPublic(true)->setArguments(['Book'])->addTag('fast');
    $builder->register('detail.controller', Catalog::class)->setPublic(true)->setArguments(['Detail']);
    $builder->compile();

    $dumper = new PhpDumper($builder);
    $options = ['class' => 'CompiledShop', 'build_time' => 1234567890, 'hot_path_tag' => 'fast'];
    $files = $dumper->dump($options + ['as_files' => true, 'inline_factories' => false]);
    $files['app.php'] = $dumper->dump($options);
    $hot = "'catalog.controller' => 'getCatalog_ControllerService'";
    $cold = "'detail.controller' => 'getDetail_ControllerService'";
    $split = '';
    foreach ($files as $name => $source) {
        if (str_ends_with($name, '/CompiledShop.php')) {
            $split = $source;
        }
    }
    if (!str_contains($files['app.php'], $hot) || !str_contains($files['app.php'], $cold)
        || !str_contains($split, "methodMap = [\n            ".$hot) || !str_contains($split, "fileMap = [\n            ".$cold)
    ) {
        throw new \LogicException('Unexpected factory partition.');
    }
    foreach ($files as $name => $source) {
        $target = $file.'/'.$name;
        if (!is_dir(\dirname($target))) {
            mkdir(\dirname($target), 0o700, true);
        }
        if (\strlen($source) !== file_put_contents($target, $source)) {
            throw new \LogicException('Incomplete factory cache.');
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
$previous = [];
for ($i = 0; $i < 20; ++$i) {
    [$id, $label] = $i % 2 ? ['detail.controller', 'Detail'] : ['catalog.controller', 'Book'];
    $request = Request::create('/books/'.$i);
    $request->attributes->add(['_controller' => $id.'::show', 'slug' => 'page-'.$i]);
    $response = $kernel->handle($request);
    $controller = $app->get($id);
    if (200 !== $response->getStatusCode() || $label.' page-'.$i !== $response->getContent()
        || ($previous[$id] ?? null) === $controller || $controller !== $app->get($id)
    ) {
        throw new \LogicException('Unexpected controller response or factory lifetime.');
    }
    $kernel->terminate($request, $response);
    $previous[$id] = $controller;
    $app->reset();
}
echo "20\n";
