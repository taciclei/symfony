<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace SymfonyRust\Integration\TrivialInstance;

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

final class Stock
{
    public int $sold = 0;
}

final readonly class Price
{
    public function __construct(public int $base, public array $fees)
    {
    }
}

final class Currency
{
    public string $unit;

    public function configure(string $unit): void
    {
        $this->unit = $unit;
    }
}

final readonly class Catalog
{
    public function __construct(public Stock $stock, public Price $price, public Currency $currency)
    {
    }

    public function show(string $slug): Response
    {
        return new Response($slug.' '.++$this->stock->sold.' '.($this->price->base + array_sum($this->price->fees)).' '.$this->currency->unit);
    }
}

[, $mode, $phase, $file] = $argv;
if (('rust' === $mode) !== \extension_loaded('symfony_rust')) {
    throw new \LogicException('Unexpected private service backend.');
}
if ('compile' === $phase) {
    $builder = new ContainerBuilder();
    $builder->register('stock', Stock::class);
    $builder->register('price', Price::class)->setArguments([20, [2, 3]]);
    $builder->register('currency', Currency::class)->addMethodCall('configure', ['EUR']);
    foreach (['books', 'games'] as $name) {
        $builder->register($name, Catalog::class)->setPublic(true)->setArguments([new Reference('stock'), new Reference('price'), new Reference('currency')]);
    }
    $builder->compile();

    $dumper = new PhpDumper($builder);
    $options = ['class' => 'CompiledShop', 'build_time' => 1234567890];
    $files = $dumper->dump($options + ['as_files' => true, 'inline_factories' => false]);
    $single = $dumper->dump($options);
    foreach ([$single, implode('', $files)] as $source) {
        if (2 !== substr_count($source, 'new \\'.Stock::class.'()')
            || 2 !== substr_count($source, 'new \\'.Price::class.'(20, [2, 3])')
            || !str_contains($source, 'getCurrencyService')
        ) {
            throw new \LogicException('Unexpected private service construction.');
        }
    }
    $files['app.php'] = $single;
    foreach ($files as $name => $source) {
        $target = $file.'/'.$name;
        if (!is_dir(\dirname($target))) {
            mkdir(\dirname($target), 0o700, true);
        }
        if (\strlen($source) !== file_put_contents($target, $source)) {
            throw new \LogicException('Incomplete private service cache.');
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
for ($i = 0; $i < 10; ++$i) {
    foreach (['books', 'games'] as $offset => $name) {
        $slug = $name.'-'.$i;
        $request = Request::create('/'.$slug);
        $request->attributes->add(['_controller' => $name.'::show', 'slug' => $slug]);
        $response = $kernel->handle($request);
        if (200 !== $response->getStatusCode() || $slug.' '.($offset + 1).' 25 EUR' !== $response->getContent()) {
            throw new \LogicException('Unexpected stock count or price.');
        }
        $kernel->terminate($request, $response);
    }

    $books = $app->get('books');
    $games = $app->get('games');
    if ($books === $games || $books->stock !== $games->stock || $books->price !== $games->price || $books->currency !== $games->currency) {
        throw new \LogicException('Private services were not shared across controllers.');
    }
    $stock = \WeakReference::create($books->stock);
    unset($books, $games, $request, $response);
    $app->reset();
    if (null !== $stock->get()) {
        throw new \LogicException('Stock survived a reset.');
    }
}
echo "20\n";
