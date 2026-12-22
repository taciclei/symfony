<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace SymfonyRust\Integration\InlineGraph;

use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Controller\ContainerControllerResolver;
use Symfony\Component\HttpKernel\HttpKernel;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

final class Catalog
{
    public static int $count = 0;
    public readonly int $generation;

    public function __construct()
    {
        $this->generation = ++self::$count;
    }
}

final readonly class Product
{
    public function __construct(public Catalog $catalog, public string $name)
    {
    }
}

final class Page
{
    public Catalog $active;

    public function __construct(public Product $product)
    {
    }

    public function show(string $slug): Response
    {
        return new Response($this->product->name.' '.$this->product->catalog->generation.' '.$slug);
    }
}

[, $mode, $phase, $file] = $argv;
if (('rust' === $mode) !== \extension_loaded('symfony_rust')) {
    throw new \LogicException('Unexpected inline definition backend.');
}
if ('compile' === $phase) {
    $builder = new ContainerBuilder();
    $builder->register('catalog', Catalog::class)->setPublic(true);
    foreach (['list' => 'List', 'detail' => 'Detail'] as $id => $name) {
        $product = new Definition(Product::class, [new Reference('catalog'), $name]);
        $page = $builder->register($id, Page::class)->setPublic(true)->setArguments([$product]);
        if ('detail' === $id) {
            $page->setProperty('active', new Reference('catalog'));
        }
    }
    $builder->compile();

    $dumper = new PhpDumper($builder);
    $options = ['class' => 'CompiledShop', 'build_time' => 1234567890];
    $files = $dumper->dump($options + ['as_files' => true, 'inline_factories' => false]);
    $single = $dumper->dump($options);
    foreach ([$single, implode('', $files)] as $source) {
        if (2 !== substr_count($source, 'new \\'.Product::class.'(')
            || !str_contains($source, 'new \\'.Product::class.'(($container->services[')
            || !str_contains($source, '->active = $a;')
        ) {
            throw new \LogicException('Unexpected inline graph.');
        }
    }
    $files['app.php'] = $single;
    foreach ($files as $name => $source) {
        $target = $file.'/'.$name;
        if (!is_dir(\dirname($target))) {
            mkdir(\dirname($target), 0o700, true);
        }
        if (\strlen($source) !== file_put_contents($target, $source)) {
            throw new \LogicException('Incomplete controller cache.');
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
for ($i = 1; $i <= 10; ++$i) {
    foreach (['list' => 'List', 'detail' => 'Detail'] as $id => $title) {
        $slug = 'book-'.$i;
        $request = Request::create('/'.$id.'/'.$slug);
        $request->attributes->add(['_controller' => $id.'::show', 'slug' => $slug]);
        $response = $kernel->handle($request);
        if (200 !== $response->getStatusCode() || $title.' '.$i.' '.$slug !== $response->getContent()) {
            throw new \LogicException('Unexpected controller response.');
        }
        $kernel->terminate($request, $response);
    }

    if ($app->get('list')->product->catalog !== $app->get('detail')->active || $i !== Catalog::$count) {
        throw new \LogicException('Unexpected catalog lifetime.');
    }
    $app->reset();
}
echo "20\n";
