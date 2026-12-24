<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace SymfonyRust\Integration\ObjectFactories;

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
    public static int $count = 0;
    public readonly int $generation;
    public string $currency;

    public function __construct()
    {
        $this->generation = ++self::$count;
    }
}

final class Setup
{
    public static function finish(Page $page): void
    {
        $page->finish();
    }
}

final class PageFactory
{
    public array $created = [];

    public function create(string $title, Catalog $catalog, \stdClass $tenant, \stdClass $line, int $quantity, bool $active): Page
    {
        $this->created[] = __FUNCTION__;

        return new Page($title, $catalog, $tenant, $line, $quantity, $active);
    }

    public function __invoke(string $title, Catalog $catalog, \stdClass $tenant, \stdClass $line, int $quantity, bool $active): Page
    {
        $this->created[] = __FUNCTION__;

        return new Page($title, $catalog, $tenant, $line, $quantity, $active);
    }
}

final class Page
{
    public int $scale;
    private int $limit;

    public function __construct(private string $title, public Catalog $catalog, public \stdClass $tenant, public \stdClass $line, private int $quantity, private bool $active)
    {
    }

    public function configure(int $limit, bool $enabled): void
    {
        $this->limit = $enabled && $this->active ? $limit * $this->quantity : 0;
    }

    public function attach(\stdClass $tenant): void
    {
        if ($this->tenant !== $tenant) {
            throw new \LogicException('Stale tenant.');
        }
        ++$this->limit;
    }

    public function finish(): void
    {
        $this->limit *= $this->scale;
    }

    public function show(string $slug): Response
    {
        return new Response(implode(' ', [$this->title, $this->catalog->generation, $this->catalog->currency, $this->tenant->name, $this->limit, $slug]));
    }
}

[, $mode, $phase, $file] = $argv;
if (('rust' === $mode) !== \extension_loaded('symfony_rust')) {
    throw new \LogicException('Unexpected object factory backend.');
}
if ('compile' === $phase) {
    $builder = new ContainerBuilder();
    $builder->register('maker', PageFactory::class)->setPublic(true);
    $builder->register('catalog', Catalog::class)->setPublic(true)->setProperty('currency', 'EUR');
    $builder->register('tenant', \stdClass::class)->setPublic(true)->setSynthetic(true);
    $builder->register('line', \stdClass::class)->setPublic(true)->setShared(false)->setProperty('quantity', 1);
    foreach (['list' => 'List', 'detail' => 'Detail'] as $id => $title) {
        $definition = $builder->register($id, Page::class)->setPublic(true)->setArguments([$title, new Reference('catalog'), new Reference('tenant'), new Reference('line'), 3, true])
            ->setProperty('scale', 2)
            ->addMethodCall('configure', [4, true])
            ->addMethodCall('attach', [new Reference('tenant', Container::IGNORE_ON_UNINITIALIZED_REFERENCE)])
            ->setConfigurator([Setup::class, 'finish']);
        $maker = new Reference('maker');
        $definition->setFactory('list' === $id ? [$maker, 'create'] : $maker);
    }
    $builder->compile();

    $dumper = new PhpDumper($builder);
    $options = ['class' => 'CompiledShop', 'build_time' => 1234567890];
    $files = $dumper->dump($options + ['as_files' => true, 'inline_factories' => false]);
    $single = $dumper->dump($options);
    foreach ([$single, implode('', $files)] as $source) {
        if (2 !== substr_count($source, "(\$container->services['tenant'] ?? \$container->get('tenant'))")
            || 1 !== substr_count($source, '->create(')
            || 1 !== substr_count($source, '->__invoke(')
            || 3 !== substr_count($source, ' = new \stdClass();')
            || 2 !== substr_count($source, ', 3, true)')
            || 2 !== substr_count($source, "if (isset(\$container->services['tenant']))")
            || 2 !== substr_count($source, '->attach(')
            || 2 !== substr_count($source, '->scale = 2;')
            || 2 !== substr_count($source, '\\'.Setup::class.'::finish($instance);')
            || 2 !== substr_count($source, '->configure(4, true);')
        ) {
            throw new \LogicException('Unexpected object factory.');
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
        $slug = 'book-'.$i;
        $request = Request::create('/'.$id.'/'.$slug);
        $request->attributes->add(['_controller' => $id.'::show', 'slug' => $slug]);
        $response = $kernel->handle($request);
        if (200 !== $response->getStatusCode() || $title.' '.$i.' EUR shop-'.$i.' 26 '.$slug !== $response->getContent()) {
            throw new \LogicException('Unexpected controller response.');
        }
        $kernel->terminate($request, $response);
    }

    $list = $app->get('list');
    $detail = $app->get('detail');
    if ($list->tenant !== $tenant || $detail->tenant !== $tenant || $list->catalog !== $detail->catalog
        || $list->line === $detail->line || 1 !== $detail->line->quantity || $i !== Catalog::$count
        || ['create', '__invoke'] !== $app->get('maker')->created
    ) {
        throw new \LogicException('Unexpected controller dependencies.');
    }
    $app->reset();
}
echo "20\n";
