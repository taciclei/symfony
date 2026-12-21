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

final class AvailabilityContainer extends Container
{
    public function __construct()
    {
        parent::__construct();

        $this->services = ['shared' => new stdClass(), 7 => new stdClass(), "a\0b" => new stdClass()];
        $this->aliases = ['alias' => 'shared', 'self' => 'service_container', 'lazy' => 'declared', 'unknown' => 'missing', 'numeric' => '7'];
        $this->fileMap = ['separate' => 'file.php'];
        $this->methodMap = ['declared' => 'make'];
        $this->factories = ['factory' => static fn () => new stdClass()];
    }
}

$container = new AvailabilityContainer();
$empty = new Container();
$cases = [
    'empty' => [$empty, 'missing', false, false],
    'own' => [$container, 'service_container', true, false],
    'shared' => [$container, 'shared', true, true],
    'alias' => [$container, 'alias', true, true],
    'self' => [$container, 'self', true, false],
    'lazy' => [$container, 'lazy', true, false],
    'file' => [$container, 'separate', true, false],
    'method' => [$container, 'declared', true, false],
    'factory' => [$container, 'factory', false, false],
    'missing' => [$container, 'missing', false, false],
    'unknown' => [$container, 'unknown', false, false],
    'numeric' => [$container, 'numeric', true, true],
    'binary' => [$container, "a\0b", true, true],
];
$results = [];
foreach ($cases as $name => [$instance, $id, $available, $initialized]) {
    $first = $instance->has($id);
    for ($i = -100; $i < $iterations; ++$i) {
        if (0 === $i) {
            $start = hrtime(true);
        }
        $result = $instance->has($id);
    }
    $results['has '.$name] = (hrtime(true) - $start) / $iterations;
    if ($result !== $available || $first !== $available) {
        throw new RuntimeException('Unexpected declaration for '.$name);
    }
    $first = $instance->initialized($id);
    for ($i = -100; $i < $iterations; ++$i) {
        if (0 === $i) {
            $start = hrtime(true);
        }
        $result = $instance->initialized($id);
    }
    $results['init '.$name] = (hrtime(true) - $start) / $iterations;
    if ($result !== $initialized || $first !== $initialized) {
        throw new RuntimeException('Unexpected service state for '.$name);
    }
}

echo json_encode($results, \JSON_THROW_ON_ERROR);
