<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\LazyProxy\PhpDumper\LazyServiceDumper;

require dirname(__DIR__).'/test-runtime/vendor/autoload.php';

[, $mode, $directory, $iterations] = $argv;
$iterations = (int) $iterations;
if (('rust' === $mode) !== extension_loaded('symfony_rust') || !(opcache_get_status(false)['opcache_enabled'] ?? false)) {
    throw new RuntimeException('Unexpected extension or OPcache state.');
}

if ('php' === $mode) {
    spl_autoload_register(static function (string $class) use ($directory): void {
        $prefix = 'Symfony\\Component\\';
        if (str_starts_with($class, $prefix)) {
            $file = $directory.'/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
            if (is_file($file)) {
                require $file;
            }
        }
    }, true, true);
}

foreach ([Container::class, ContainerBuilder::class, PhpDumper::class, LazyServiceDumper::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

class ProxyCatalog implements ProxyItem
{
    public function __construct(public int $price)
    {
    }

    public function show(): string
    {
        return (string) $this->price;
    }

    public static function create(int $price): self
    {
        return new self($price);
    }
}

interface ProxyItem
{
    public function show(): string;
}

abstract class ProxyAbstract
{
}

class ProxyClock extends DateTimeImmutable
{
}

class_alias(ProxyCatalog::class, 'CatalogAlias');
$results = [];
$dumper = new LazyServiceDumper('shop');
foreach ([
    'ghost' => ProxyCatalog::class,
    'proxy' => '\\'.ProxyCatalog::class,
    'alias' => 'CatalogAlias',
    'case' => 'proxycatalog',
    'interface' => ProxyItem::class,
    'abstract' => ProxyAbstract::class,
    'internal' => stdClass::class,
    'tag' => ProxyCatalog::class,
    'ancestor' => ProxyClock::class,
    'object' => 'object',
] as $case => $class) {
    $ghost = 'ghost' === $case;
    $factory = $ghost ? 'self::do($container, $proxy)' : 'self::do($container, false)';
    $id = "shop.'\\page";
    foreach ([true, false] as $shared) {
        $definition = (new Definition($class))->setLazy(true)->setShared($shared)->setPublic(0 === count($results) % 4);
        if ('tag' === $case) {
            $definition->addTag('proxy', ['interface' => ProxyItem::class]);
        }
        $name = $dumper->getProxyClass($definition, $ghost);
        $expected = $dumper->getProxyFactoryCode($definition, $id, $factory);
        $slot = '$container->'.($definition->isPublic() ? 'services' : 'privates').'['.var_export($id, true).']';
        $kind = $ghost ? '->newLazyGhost(' : (ltrim($class, '\\') === $name ? '->newLazyProxy(' : '::createLazyProxy(');
        if (!str_contains($expected, "'$name'") || !str_contains($expected, $kind)
            || $shared !== str_contains($expected, $slot) || !str_contains($expected, $factory)
        ) {
            throw new LogicException('Unexpected lazy factory for '.$case);
        }
        $count = max(256, $iterations);
        $start = hrtime(true);
        for ($i = 0; $i < $count; ++$i) {
            $found = $dumper->getProxyFactoryCode($definition, $id, $factory);
        }
        $results['proxy '.$case.($shared ? ' shared' : ' fresh')] = (hrtime(true) - $start) / $count;
        if ($found !== $expected) {
            throw new LogicException('Unstable proxy factory for '.$case);
        }
    }
}

foreach ([1, 4, 64, 256] as $size) {
    $builder = new ContainerBuilder();
    for ($i = 0; $i < $size; ++$i) {
        $definition = $builder->register('shop.page.'.$i, ProxyCatalog::class)
            ->setArguments([$i])->setPublic(true)->setShared($i % 4 < 2)->setLazy(true);
        if ($i % 2) {
            $definition->setFactory([ProxyCatalog::class, 'create']);
        }
    }
    $builder->compile();
    foreach (['single', 'split'] as $layout) {
        $options = ['class' => 'CachedShop', 'as_files' => 'split' === $layout, 'inline_factories' => false, 'build_time' => 1234567890];
        $expected = (new PhpDumper($builder))->dump($options);
        $code = is_array($expected) ? implode('', $expected) : $expected;
        if (intdiv($size + 1, 2) !== substr_count($code, '->newLazyGhost(')
            || intdiv($size, 2) !== substr_count($code, '->newLazyProxy(')
        ) {
            throw new LogicException('Unexpected lazy service count.');
        }
        $count = max(3, intdiv($iterations, 4 * $size));
        $start = hrtime(true);
        for ($i = 0; $i < $count; ++$i) {
            $found = (new PhpDumper($builder))->dump($options);
        }
        $results['proxy '.$layout.' '.$size] = (hrtime(true) - $start) / $count;
        if ($found !== $expected) {
            throw new LogicException('Unstable proxy dump for '.$layout);
        }
    }
}

echo json_encode($results, \JSON_THROW_ON_ERROR), "\n";
