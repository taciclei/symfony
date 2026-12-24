<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace SymfonyRust\Integration\ServiceAccessors;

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
    public static ?\RuntimeException $failure = null;
    public self $other;

    public function attach(self $other): void
    {
        $this->other = $other;
        if (null !== self::$failure) {
            throw self::$failure;
        }
    }
}

final class Page
{
    public function __construct(private string $title, public Catalog $catalog, public Catalog $related)
    {
        if ($catalog->other !== $related || $related->other !== $catalog) {
            throw new \LogicException('Partially initialized catalog.');
        }
    }

    public function show(string $slug): Response
    {
        return new Response($this->title.' '.$slug);
    }
}

[, $mode, $phase, $file] = $argv;
if (('rust' === $mode) !== \extension_loaded('symfony_rust')) {
    throw new \LogicException('Unexpected service accessor backend.');
}
$first = 'Shop\Editors';
$second = 'shop.related';
if ('compile' === $phase) {
    $builder = new ContainerBuilder();
    foreach ([$first => $second, $second => $first] as $id => $other) {
        $builder->register($id, Catalog::class)->setPublic(false)
            ->addMethodCall('attach', [new Reference($other)]);
    }
    foreach (['list' => 'List', 'detail' => 'Detail'] as $id => $title) {
        $builder->register($id, Page::class)->setPublic(true)
            ->setArguments([$title, new Reference($first), new Reference($second)]);
    }
    $builder->compile();
    $dumper = new PhpDumper($builder);
    $options = ['class' => 'CompiledShop', 'build_time' => 1234567890];
    $files = $dumper->dump($options + ['as_files' => true, 'inline_factories' => false]);
    $single = $dumper->dump($options);
    foreach ([$single, implode('', $files)] as $source) {
        foreach ([$first, $second] as $id) {
            $slot = '$container->privates['.var_export($id, true).']';
            if (1 !== substr_count($source, "\n            unset($slot);\n\n            throw \$e;\n")
                || !str_contains($source, $slot.' = $instance;')
            ) {
                throw new \LogicException('Unexpected service accessor.');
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
$slots = new \ReflectionProperty(Container::class, 'privates');
for ($i = 1; $i <= 10; ++$i) {
    Catalog::$failure = new \RuntimeException('Retry this catalog.');
    try {
        $app->get('list');
        throw new \LogicException('Expected setup to fail.');
    } catch (\RuntimeException $e) {
        if ($e !== Catalog::$failure) {
            throw $e;
        }
    } finally {
        Catalog::$failure = null;
    }
    $private = $slots->getValue($app);
    if (isset($private[$first]) || isset($private[$second]) || $app->initialized('list')) {
        throw new \LogicException('Retained a partial catalog.');
    }

    foreach (['list' => 'List', 'detail' => 'Detail'] as $id => $title) {
        $slug = 'book-'.$i;
        $request = Request::create('/'.$id.'/'.$slug);
        $request->attributes->add(['_controller' => $id.'::show', 'slug' => $slug]);
        $response = $kernel->handle($request);
        if (200 !== $response->getStatusCode() || $title.' '.$slug !== $response->getContent()) {
            throw new \LogicException('Unexpected controller response.');
        }
        $page = $app->get($id);
        $private = $slots->getValue($app);
        if ($page->catalog !== $private[$first] || $page->related !== $private[$second]) {
            throw new \LogicException('Recreated catalog mismatch.');
        }
        $kernel->terminate($request, $response);
    }
    $app->reset();
}
echo "20\n";
