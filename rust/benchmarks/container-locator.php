<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Argument\ServiceLocator;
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

foreach ([Container::class, ServiceLocator::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

final class LocatorContainer extends Container
{
    public object $target;

    public function __construct()
    {
        parent::__construct();

        $this->target = new stdClass();
        $this->services['ready'] = $this->privates['p'] = $this->target;
    }

    public function locator(): ServiceLocator
    {
        return new ServiceLocator($this->getService(...), [
            'constant' => [42],
            'inline' => [$this->target],
            'null' => [null],
            '7' => ['services', 'ready', 'getReady', false],
            "a\0b" => [$this->target],
            'shared' => ['services', 'ready', 'getReady', false],
            'private' => ['privates', 'p', 'getP', true],
            'optional' => ['services', 'no', null, false],
            'skipped' => [false, 'no', null, true],
            'self' => ['services', 'service_container', null, false],
            'method' => [false, 'dynamic', 'makeValue', false],
            'file' => [false, 'dynamic', 'makeValue.php', true],
        ]);
    }

    protected function makeValue(): object
    {
        return $this->target;
    }

    protected function load(string $file): mixed
    {
        return $this->target;
    }
}

$host = new LocatorContainer();
$locator = $host->locator();
$custom = new ServiceLocator(static fn ($a, $b) => $a + $b, ['two' => [3, 4]]);
$cases = [
    'constant' => [$locator, 'constant', 42],
    'object' => [$locator, 'inline', $host->target],
    'null' => [$locator, 'null', null],
    'numeric' => [$locator, '7', $host->target],
    'binary' => [$locator, "a\0b", $host->target],
    'public' => [$locator, 'shared', $host->target],
    'private' => [$locator, 'private', $host->target],
    'optional' => [$locator, 'optional', null],
    'skipped' => [$locator, 'skipped', null],
    'container' => [$locator, 'self', $host],
    'method' => [$locator, 'method', $host->target],
    'file' => [$locator, 'file', $host->target],
    'custom' => [$custom, 'two', 7],
];
$results = [];
foreach ($cases as $case => [$entry, $id, $expected]) {
    $first = $entry->get($id);
    for ($i = -100; $i < $iterations; ++$i) {
        if (0 === $i) {
            $start = hrtime(true);
        }
        $value = $entry->get($id);
    }
    $results[$case] = (hrtime(true) - $start) / $iterations;
    if ($first !== $expected || $value !== $expected) {
        throw new LogicException('Unexpected result for '.$case);
    }
}

$types = $locator->getProvidedServices();
for ($i = -100; $i < $iterations; ++$i) {
    if (0 === $i) {
        $start = hrtime(true);
    }
    $value = $locator->getProvidedServices();
}
$results['cached types'] = (hrtime(true) - $start) / $iterations;
if ($types !== $value || 12 !== count($types) || ['constant' => '?'] !== array_unique($types)) {
    throw new LogicException('Unexpected cached types.');
}
$keys = array_fill_keys(array_keys($types), [null]);
$factory = static fn () => null;
for ($i = -100; $i < $iterations; ++$i) {
    if (0 === $i) {
        $start = hrtime(true);
    }
    $value = (new ServiceLocator($factory, $keys))->getProvidedServices();
}
$results['new types'] = (hrtime(true) - $start) / $iterations;
if ($value !== $types) {
    throw new LogicException('Unexpected generated types.');
}

echo json_encode($results, \JSON_THROW_ON_ERROR);
