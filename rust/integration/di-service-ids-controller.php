<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace SymfonyRust\Integration\ServiceIds;

use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;
use Symfony\Component\DependencyInjection\Exception\ServiceNotFoundException;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Controller\ContainerControllerResolver;
use Symfony\Component\HttpKernel\HttpKernel;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

final readonly class Context
{
    public function __construct(public string $shop)
    {
    }
}

final readonly class Catalog
{
    public function __construct(private Context $context)
    {
    }

    public function show(string $slug): Response
    {
        return new Response($this->context->shop.' '.$slug);
    }
}

[, $mode, $phase, $file] = $argv;
if (('rust' === $mode) !== \extension_loaded('symfony_rust')) {
    throw new \LogicException('Unexpected service ID backend.');
}
if ('compile' === $phase) {
    $builder = new ContainerBuilder();
    $builder->register('catalog.context', Context::class)->setSynthetic(true);
    $builder->register('old.catalog', \stdClass::class);
    $builder->register('catalog.controller', Catalog::class)->setPublic(true)->setArguments([new Reference('catalog.context')]);
    $builder->compile();

    $dumper = new PhpDumper($builder);
    $options = ['class' => 'CompiledShop', 'build_time' => 1234567890];
    $files = $dumper->dump($options + ['as_files' => true, 'inline_factories' => false]);
    $files['app.php'] = $dumper->dump($options);
    $split = $removed = '';
    foreach ($files as $name => $source) {
        if (str_ends_with($name, '/CompiledShop.php')) {
            $split = $source;
        } elseif (str_ends_with($name, '/removed-ids.php')) {
            $removed = $source;
        }
    }
    foreach ([$split, $files['app.php']] as $source) {
        if (!str_contains($source, "syntheticIds = [\n            'catalog.context' => true,\n        ];")) {
            throw new \LogicException('Unexpected synthetic service IDs.');
        }
    }
    if (!str_contains($files['app.php'], "'old.catalog' => true,") || !str_contains($removed, "'old.catalog' => true,")) {
        throw new \LogicException('Missing removed service ID.');
    }
    foreach ($files as $name => $source) {
        $target = $file.'/'.$name;
        if (!is_dir(\dirname($target))) {
            mkdir(\dirname($target), 0o700, true);
        }
        if (\strlen($source) !== file_put_contents($target, $source)) {
            throw new \LogicException('Incomplete service ID cache.');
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
try {
    $app->set('old.catalog', new \stdClass());
    throw new \LogicException('A removed service was replaced.');
} catch (InvalidArgumentException $e) {
    if (!str_contains($e->getMessage(), 'private')) {
        throw $e;
    }
}
$kernel = new HttpKernel(new EventDispatcher(), new ContainerControllerResolver($app));
for ($i = 0; $i < 20; ++$i) {
    try {
        $app->get('catalog.context');
        throw new \LogicException('The previous context survived a reset.');
    } catch (ServiceNotFoundException $e) {
        if (!str_contains($e->getMessage(), 'synthetic')) {
            throw $e;
        }
    }
    $context = new Context('Shop '.$i);
    $app->set('catalog.context', $context);
    $request = Request::create('/books/'.$i);
    $request->attributes->add(['_controller' => 'catalog.controller::show', 'slug' => 'book-'.$i]);
    $response = $kernel->handle($request);
    if (200 !== $response->getStatusCode() || 'Shop '.$i.' book-'.$i !== $response->getContent() || $app->get('catalog.context') !== $context) {
        throw new \LogicException('Unexpected controller context.');
    }
    $kernel->terminate($request, $response);
    $app->reset();
}
echo "20\n";
