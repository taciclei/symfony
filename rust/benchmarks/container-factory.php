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
use Symfony\Component\DependencyInjection\Exception\ServiceCircularReferenceException;
use Symfony\Component\DependencyInjection\Exception\ServiceNotFoundException;
use Symfony\Component\DependencyInjection\ServiceLocator;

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

$target = new stdClass();
$calls = 0;
$service = static fn () => $target;
$factories = [
    'known' => $service,
    'self' => static fn (ServiceLocator $locator): ServiceLocator => $locator,
    'again' => static function () use (&$calls): int {
        return ++$calls;
    },
    'none' => static fn (): ?stdClass => null,
    'nested' => static fn (ServiceLocator $locator) => $locator->get('known'),
    'cycle' => static fn (ServiceLocator $locator) => $locator->get('cycle'),
    'indirect' => static fn (ServiceLocator $locator) => $locator->get('nested'),
    'nullable' => static fn (): string|int|null => null,
    41 => $service,
    "a\0b" => $service,
];
$locator = new ServiceLocator($factories);
$context = $locator->withContext('shop', new Container());
$cases = [
    'object' => [$locator, 'known', $target],
    'context' => [$context, 'known', $target],
    'self' => [$locator, 'self', $locator],
    'null' => [$locator, 'none', null],
    'numeric' => [$locator, '41', $target],
    'binary' => [$locator, "a\0b", $target],
    'nested' => [$locator, 'nested', $target],
    'chain' => [$locator, 'indirect', $target],
];
$results = [];
foreach ($cases as $case => [$owner, $key, $expected]) {
    $first = $owner->get($key);
    for ($i = -100; $i < $iterations; ++$i) {
        if (0 === $i) {
            $start = hrtime(true);
        }
        $value = $owner->get($key);
    }
    $results[$case] = (hrtime(true) - $start) / $iterations;
    if ($first !== $expected || $value !== $expected) {
        throw new LogicException('Unexpected value for '.$case);
    }
}
for ($i = -100; $i < $iterations; ++$i) {
    if (0 === $i) {
        $start = hrtime(true);
    }
    $value = $locator->get('again');
}
$results['fresh'] = (hrtime(true) - $start) / $iterations;
if ($value !== $iterations + 100) {
    throw new LogicException('Factory result was cached.');
}
for ($i = -100; $i < $iterations; ++$i) {
    if (0 === $i) {
        $start = hrtime(true);
    }
    $value = $locator('known');
}
$results['invoke'] = (hrtime(true) - $start) / $iterations;
if ($value !== $target) {
    throw new LogicException('Callable missed the service.');
}
$types = $locator->getProvidedServices();
if (10 !== count($types) || '?stdClass' !== $types['none'] || '?string|int|null' !== $types['nullable'] || 'int' !== $types['again']) {
    throw new LogicException('Invalid types.');
}
for ($i = -100; $i < $iterations; ++$i) {
    if (0 === $i) {
        $start = hrtime(true);
    }
    $value = $locator->getProvidedServices();
}
$results['cached types'] = (hrtime(true) - $start) / $iterations;
if ($value !== $types) {
    throw new LogicException('Changed types.');
}
for ($i = -100; $i < $iterations; ++$i) {
    if (0 === $i) {
        $start = hrtime(true);
    }
    $value = (new ServiceLocator($factories))->getProvidedServices();
}
$results['new types'] = (hrtime(true) - $start) / $iterations;
if ($value !== $types) {
    throw new LogicException('Invalid factory descriptions.');
}
$items = new ServiceLocator(array_fill(0, 10, $service));
for ($i = -100; $i < $iterations; ++$i) {
    if (0 === $i) {
        $start = hrtime(true);
    }
    $value = iterator_to_array($items);
}
$results['iterator'] = (hrtime(true) - $start) / $iterations;
if (array_fill(0, 10, $target) !== $value) {
    throw new LogicException('Iterator mismatch.');
}
foreach (['cycle', 'missing'] as $case) {
    $failures = 0;
    for ($i = -100; $i < $iterations; ++$i) {
        if (0 === $i) {
            $start = hrtime(true);
        }
        try {
            $locator->get($case);
        } catch (ServiceCircularReferenceException|ServiceNotFoundException $e) {
            ++$failures;
        }
    }
    $results[$case] = (hrtime(true) - $start) / $iterations;
    if ($failures !== $iterations + 100 || ($e instanceof ServiceCircularReferenceException ? $e->getServiceId() : $e->getId()) !== $case) {
        throw new LogicException('Exception mismatch.');
    }
}

foreach (['empty miss' => [], '110 numbers' => array_fill(0, 110, $service)] as $case => $entries) {
    $lookup = new ServiceLocator($entries);
    $failures = 0;
    for ($i = -100; $i < $iterations; ++$i) {
        if (0 === $i) {
            $start = hrtime(true);
        }
        try {
            $lookup->get('missing');
        } catch (ServiceNotFoundException $e) {
            ++$failures;
        }
    }
    $results[$case] = (hrtime(true) - $start) / $iterations;
    if ($failures !== $iterations + 100 || !str_ends_with($e->getMessage(), $entries ? '"108" and "109" services.' : 'is empty...')) {
        throw new LogicException('Unexpected missing service diagnostics.');
    }
}

echo json_encode($results, \JSON_THROW_ON_ERROR);
