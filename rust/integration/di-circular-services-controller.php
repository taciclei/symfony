<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace SymfonyRust\Integration\CircularServices;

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

final class Link
{
    public static bool $fail = false;
    public Page $page;

    public function attach(Page $page): void
    {
        $this->page = $page;
        if (self::$fail) {
            self::$fail = false;
            throw new \RuntimeException('Retry this graph.');
        }
    }
}

final class Page
{
    public Link $link;
    private int $revision = 0;

    public function __construct(private string $title, private \stdClass $tenant)
    {
    }

    public function withRevision(int $revision): self
    {
        $copy = clone $this;
        $copy->revision = $revision;

        return $copy;
    }

    public function connect(Link $link): void
    {
        if ($this !== $link->page) {
            throw new \LogicException('Wrong service was published.');
        }
        $this->link = $link;
    }

    public function show(string $slug): Response
    {
        return new Response(implode(' ', [$this->title, $this->tenant->name, $this->revision, $slug]));
    }
}

[, $mode, $phase, $file] = $argv;
if (('rust' === $mode) !== \extension_loaded('symfony_rust')) {
    throw new \LogicException('Unexpected circular service backend.');
}
if ('compile' === $phase) {
    $builder = new ContainerBuilder();
    $builder->register('tenant', \stdClass::class)->setPublic(true)->setSynthetic(true);
    foreach (['list' => 'List', 'detail' => 'Detail'] as $id => $title) {
        $builder->register($id, Page::class)->setPublic(true)->setArguments([$title, new Reference('tenant')])
            ->addMethodCall('withRevision', [1], true)
            ->addMethodCall('withRevision', [2], true)
            ->addMethodCall('connect', [new Reference($id.'.link')]);
        $builder->register($id.'.link', Link::class)->setPublic(true)
            ->addMethodCall('attach', [new Reference($id)]);
    }
    $builder->compile();

    $dumper = new PhpDumper($builder);
    $options = ['class' => 'CompiledShop', 'build_time' => 1234567890];
    $files = $dumper->dump($options + ['as_files' => true, 'inline_factories' => false]);
    $single = $dumper->dump($options);
    foreach ([$single, implode('', $files)] as $source) {
        foreach (['list', 'detail'] as $id) {
            if (1 !== substr_count($source, "\$container->services['$id'] = \$instance = \$instance->withRevision(2);")
                || str_contains($source, "\$container->services['$id'] = \$instance = \$instance->withRevision(1);")
                || !str_contains($source, "unset(\$container->services['$id']);")
                || !str_contains($source, "unset(\$container->services['$id.link']);")
            ) {
                throw new \LogicException('Unexpected circular service.');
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
    $app->set('tenant', $tenant = (object) ['name' => 'shop-'.$i]);
    foreach (['list' => 'List', 'detail' => 'Detail'] as $id => $title) {
        Link::$fail = true;
        try {
            $app->get($id);
            throw new \LogicException('Expected setup to fail.');
        } catch (\RuntimeException $e) {
            if ('Retry this graph.' !== $e->getMessage()) {
                throw $e;
            }
        }
        if ($app->initialized($id) || $app->initialized($id.'.link')) {
            throw new \LogicException('Retained a partial graph.');
        }

        $slug = 'book-'.$i;
        $request = Request::create('/'.$id.'/'.$slug);
        $request->attributes->add(['_controller' => $id.'::show', 'slug' => $slug]);
        $response = $kernel->handle($request);
        if (200 !== $response->getStatusCode() || $title.' shop-'.$i.' 2 '.$slug !== $response->getContent()) {
            throw new \LogicException('Unexpected controller response.');
        }
        $page = $app->get($id);
        if ($page !== $page->link->page || $app->get($id.'.link') !== $page->link) {
            throw new \LogicException('Recreated link mismatch.');
        }
        $kernel->terminate($request, $response);
    }
    $app->reset();
}
echo "20\n";
