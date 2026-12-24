<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace SymfonyRust\Integration\LiteralClass;

use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Controller\ContainerControllerResolver;
use Symfony\Component\HttpKernel\HttpKernel;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

final readonly class Page
{
    public function __construct(private string $catalog)
    {
    }

    public function show(string $slug): Response
    {
        return new Response($this->catalog.' '.$slug);
    }
}

final class PageFactory
{
    public static int $calls = 0;

    public static function create(): Page
    {
        return new Page('Factory '.++self::$calls);
    }
}

[, $mode, $phase, $file] = $argv;
if (('rust' === $mode) !== \extension_loaded('symfony_rust')) {
    throw new \LogicException('Unexpected class literal backend.');
}
if ('compile' === $phase) {
    $builder = new ContainerBuilder();
    $builder->register('direct', '\\'.Page::class)->setPublic(true)->setArguments(['Direct']);
    $builder->register('factory', Page::class)->setPublic(true)->setFactory(['\\'.PageFactory::class, 'create']);
    $builder->compile();

    $dumper = new PhpDumper($builder);
    $options = ['class' => 'CompiledShop', 'build_time' => 1234567890];
    $files = $dumper->dump($options + ['as_files' => true, 'inline_factories' => false]);
    $single = $dumper->dump($options);
    foreach ([$single, implode('', $files)] as $source) {
        if (!str_contains($source, 'new \\'.Page::class."('Direct')")
            || !str_contains($source, '= \\'.PageFactory::class.'::create()')
        ) {
            throw new \LogicException('Unexpected generated class name.');
        }
    }
    $files['app.php'] = $single;
    foreach ($files as $name => $source) {
        $target = $file.'/'.$name;
        if (!is_dir(\dirname($target))) {
            mkdir(\dirname($target), 0o700, true);
        }
        if (\strlen($source) !== file_put_contents($target, $source)) {
            throw new \LogicException('Incomplete class name cache.');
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
    foreach (['direct' => 'Direct', 'factory' => 'Factory '.$i] as $id => $title) {
        $slug = 'book-'.$i;
        $request = Request::create('/'.$id.'/'.$slug);
        $request->attributes->add(['_controller' => $id.'::show', 'slug' => $slug]);
        $response = $kernel->handle($request);
        if (200 !== $response->getStatusCode() || $title.' '.$slug !== $response->getContent()) {
            throw new \LogicException('Unexpected controller response.');
        }
        $kernel->terminate($request, $response);
    }

    if ($app->get('direct') === $app->get('factory') || $i !== PageFactory::$calls) {
        throw new \LogicException('Unexpected factory invocation count.');
    }
    $app->reset();
}
echo "20\n";
