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

foreach ([Container::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

final class LookupContainer extends Container
{
    public object $target;

    public function __construct()
    {
        parent::__construct();

        $this->target = new stdClass();
        $this->services = ['shared' => $this->target, 'overlap' => $this->target, 'empty' => null, 7 => $this->target, "a\0b" => $this->target];
        $this->aliases = ['alias' => 'shared', 'self' => 'service_container', 'lazy' => 'declared', 'new' => 'factory', 'unknown' => 'missing', 'numeric' => '7', 'overlap' => 'self'];
        $this->methodMap = ['declared' => 'makeTarget'];
        $this->factories['factory'] = static fn (self $container): object => $container->target;
    }

    protected function makeTarget(): object
    {
        return $this->target;
    }
}

$container = new LookupContainer();
$empty = new Container();
$cases = [
    'empty' => [$empty, 'missing', null, 2],
    'own' => [$container, 'service_container', $container, 1],
    'shared' => [$container, 'shared', $container->target, 1],
    'overlap' => [$container, 'overlap', $container->target, 1],
    'alias' => [$container, 'alias', $container->target, 1],
    'self' => [$container, 'self', $container, 1],
    'declared' => [$container, 'declared', $container->target, 1],
    'lazy' => [$container, 'lazy', $container->target, 1],
    'skipped' => [$container, 'lazy', null, 4],
    'factory' => [$container, 'factory', $container->target, 1],
    'aliased factory' => [$container, 'new', $container->target, 1],
    'missing' => [$container, 'missing', null, 2],
    'unknown' => [$container, 'unknown', null, 2],
    'numeric' => [$container, 'numeric', $container->target, 1],
    'binary' => [$container, "a\0b", $container->target, 1],
    'null' => [$container, 'empty', null, 2],
];
$results = [];
foreach ($cases as $name => [$instance, $id, $expected, $behavior]) {
    $first = $instance->get($id, $behavior);
    for ($i = -100; $i < $iterations; ++$i) {
        if (0 === $i) {
            $start = hrtime(true);
        }
        $result = $instance->get($id, $behavior);
    }
    $results[$name] = (hrtime(true) - $start) / $iterations;
    if ($result !== $expected || $first !== $expected) {
        throw new RuntimeException('Unexpected result for '.$name);
    }
}
foreach (['alias', 'shared', 'own', 'declared'] as $name) {
    [$instance, $id, $expected] = $cases[$name];
    for ($i = -100; $i < $iterations; ++$i) {
        if (0 === $i) {
            $start = hrtime(true);
        }
        $result = $instance->get($id);
    }
    $results['default '.$name] = (hrtime(true) - $start) / $iterations;
    if ($result !== $expected) {
        throw new RuntimeException('Unexpected default for '.$name);
    }
}

echo json_encode($results, \JSON_THROW_ON_ERROR);
