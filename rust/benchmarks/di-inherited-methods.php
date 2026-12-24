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
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;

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

foreach ([Container::class, ContainerBuilder::class, PhpDumper::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

class BenchmarkParent
{
    private function getHiddenService()
    {
    }

    protected function getBookService()
    {
    }
}

final class BenchmarkChild extends BenchmarkParent
{
    private function getOwnService()
    {
    }
}

class StorefrontBase extends Container
{
    protected function getItem0Service()
    {
    }
}

$results = [];
$builder = new ContainerBuilder();
$builder->compile();
$dumper = new PhpDumper($builder);
$init = new ReflectionMethod($dumper, 'initializeMethodNamesMap');
$used = new ReflectionProperty($dumper, 'usedMethodNames');
foreach (['empty' => stdClass::class, 'child' => BenchmarkChild::class, 'internal' => ArrayObject::class, 'container' => Container::class, 'builder' => ContainerBuilder::class] as $case => $base) {
    $expected = [];
    foreach ((new ReflectionClass($base))->getMethods() as $method) {
        $expected[strtolower($method->getName())] = true;
    }
    $init->invoke($dumper, $base);
    if ($expected !== $used->getValue($dumper)) {
        throw new LogicException('Unexpected reserved names for '.$base);
    }
    $start = hrtime(true);
    for ($i = 0; $i < $iterations; ++$i) {
        $init->invoke($dumper, $base);
    }
    $results['inherited '.$case] = (hrtime(true) - $start) / $iterations;
    if ($expected !== $used->getValue($dumper)) {
        throw new LogicException('Unstable method table for '.$base);
    }
}

foreach ([4, 64] as $size) {
    $builder = new ContainerBuilder();
    for ($i = 0; $i < $size; ++$i) {
        $builder->register('Shop\\Group'.$i.'\\Item'.($i % 8), stdClass::class)->setPublic(true);
    }
    $builder->compile();
    foreach (['single', 'split'] as $case) {
        $options = ['class' => 'CachedShop', 'base_class' => StorefrontBase::class, 'build_time' => 1234567890, 'as_files' => 'split' === $case, 'inline_factories' => false];
        $expected = (new PhpDumper($builder))->dump($options);
        if (is_array($expected) ? !in_array('getItem02Service.php', array_map('basename', array_keys($expected)), true) : !str_contains($expected, 'function getItem02Service(')) {
            throw new LogicException('Inherited factory name collision.');
        }
        $count = max(1, (int) ($iterations / (4 === $size ? 8 : 64)));
        $start = hrtime(true);
        for ($i = 0; $i < $count; ++$i) {
            $found = (new PhpDumper($builder))->dump($options);
        }
        $results['inherited '.$case.' '.$size] = (hrtime(true) - $start) / $count;
        if ($found !== $expected) {
            throw new LogicException('Unstable output for '.$case.'.');
        }
    }
}
echo json_encode($results, \JSON_THROW_ON_ERROR);
