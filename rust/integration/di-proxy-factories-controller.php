<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace SymfonyRust\Integration\ProxyFactories;

use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ContainerBuilder;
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
    public static int $loads = 0;

    public function __construct(public int $price)
    {
        ++self::$loads;
    }
}

final class Page
{
    public static int $loads = 0;

    public function __construct(private string $title, private Catalog $catalog)
    {
        ++self::$loads;
    }

    public static function create(string $title, Catalog $catalog): self
    {
        return new self($title, $catalog);
    }

    public function show(string $slug): Response
    {
        return new Response($this->title.' '.$slug.' '.$this->catalog->price);
    }
}

[, $mode, $phase, $file] = $argv;
if (('rust' === $mode) !== \extension_loaded('symfony_rust')) {
    throw new \LogicException('Unexpected proxy factory backend.');
}

$pages = ['list' => 'List', 'detail' => 'Detail'];
if ('compile' === $phase) {
    $builder = new ContainerBuilder();
    $builder->register('catalog', Catalog::class)->setLazy(true)->setArguments([7])->addTag('container.do_not_inline');
    foreach ($pages as $id => $title) {
        $builder->register($id, Page::class)->setPublic(true)->setShared('list' === $id)
            ->setLazy(true)->setFactory([Page::class, 'create'])->setArguments([$title, new Reference('catalog')]);
    }
    $builder->compile();
    $dumper = new PhpDumper($builder);
    $options = ['class' => 'CompiledShop', 'build_time' => 1234567890];
    $files = $dumper->dump($options + ['as_files' => true, 'inline_factories' => false]);
    $single = $dumper->dump($options);
    foreach ([$single, implode('', $files)] as $source) {
        if (1 !== substr_count($source, '->newLazyGhost(') || 2 !== substr_count($source, '->newLazyProxy(')) {
            throw new \LogicException('Missing lazy factory in the container.');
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
$class = new \ReflectionClass(Page::class);
for ($i = 1; $i <= 10; ++$i) {
    foreach ($pages as $id => $title) {
        $page = $app->get($id);
        if (!$class->isUninitializedLazyObject($page) || ('list' === $id) !== ($page === $app->get($id))) {
            throw new \LogicException('The controller initialized early or used the wrong sharing policy.');
        }
        $before = Page::$loads;
        $slug = 'book-'.$i;
        $request = Request::create('/'.$id.'/'.$slug);
        $request->attributes->add(['_controller' => $id.'::show', 'slug' => $slug]);
        $response = $kernel->handle($request);
        if (200 !== $response->getStatusCode() || $title.' '.$slug.' 7' !== $response->getContent()
            || $before + 1 !== Page::$loads || $i !== Catalog::$loads
            || ('detail' === $id) !== $class->isUninitializedLazyObject($page)
        ) {
            throw new \LogicException('Unexpected response or lazy initialization count.');
        }
        $kernel->terminate($request, $response);
    }
    $app->reset();
}
echo "20\n";
