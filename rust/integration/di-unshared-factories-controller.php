<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace SymfonyRust\Integration\UnsharedFactories;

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

final class Line
{
    public static ?\RuntimeException $failure = null;
    public int $price;

    public function prepare(int $price): void
    {
        $this->price = $price;
        if (self::$failure) {
            throw self::$failure;
        }
    }
}

final class Page
{
    public function __construct(private string $title, public Line $line)
    {
    }

    public function show(string $slug): Response
    {
        return new Response($this->title.' '.$slug.' '.$this->line->price);
    }
}

[, $mode, $phase, $file] = $argv;
if (('rust' === $mode) !== \extension_loaded('symfony_rust')) {
    throw new \LogicException('Unexpected unshared factory backend.');
}

$lines = ['list' => 'Shop\Line', 'detail' => 'shop.detail.line'];
if ('compile' === $phase) {
    $builder = new ContainerBuilder();
    foreach (['list' => 'List', 'detail' => 'Detail'] as $id => $title) {
        $builder->register($lines[$id], Line::class)->setShared(false)
            ->addTag('container.do_not_inline')->addMethodCall('prepare', [7]);
        $builder->register($id, Page::class)->setPublic(true)->setShared(false)
            ->setArguments([$title, new Reference($lines[$id])]);
    }
    $builder->compile();
    $dumper = new PhpDumper($builder);
    $options = ['class' => 'CompiledShop', 'build_time' => 1234567890];
    $files = $dumper->dump($options + ['as_files' => true, 'inline_factories' => false]);
    $single = $dumper->dump($options);
    foreach ([$single, implode('', $files)] as $source) {
        foreach ($lines as $id => $line) {
            foreach (["\$container->factories['$id']", "\$container->factories['service_container'][".var_export($line, true).']'] as $slot) {
                if (!str_contains($source, $slot.' = function ($container) {')
                    || !str_contains($source, '        return '.$slot.'($container);')
                ) {
                    throw new \LogicException('Unexpected unshared factory.');
                }
            }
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
    Line::$failure = new \RuntimeException('Retry this line.');
    try {
        $app->get('list');
        throw new \LogicException('Expected setup to fail.');
    } catch (\RuntimeException $e) {
        if ($e !== Line::$failure) {
            throw $e;
        }
    } finally {
        Line::$failure = null;
    }
    if ($app->initialized('list')) {
        throw new \LogicException('Retained a partial page.');
    }

    foreach (['list' => 'List', 'detail' => 'Detail'] as $id => $title) {
        $page = $app->get($id);
        $page->line->price = 0;
        $next = $app->get($id);
        if ($page === $next || $page->line === $next->line || 7 !== $next->line->price) {
            throw new \LogicException('Reused an unshared instance.');
        }
        $next->line->price = 1;
        $slug = 'book-'.$i;
        $request = Request::create('/'.$id.'/'.$slug);
        $request->attributes->add(['_controller' => $id.'::show', 'slug' => $slug]);
        $response = $kernel->handle($request);
        if (200 !== $response->getStatusCode() || $title.' '.$slug.' 7' !== $response->getContent()) {
            throw new \LogicException('Unexpected controller response.');
        }
        $kernel->terminate($request, $response);
    }
    $app->reset();
}
echo "20\n";
