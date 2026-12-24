<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Definition;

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

foreach ([Definition::class, ChildDefinition::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

$results = [];
foreach (['empty', 'one', 'short', 'child', 'mixed', 'large', 'false', 'repeated', 'holes'] as $case) {
    $size = match ($case) {
        'empty' => 0,
        'one' => 1,
        'short' => 3,
        'large' => 128,
        default => 16,
    };
    $count = $size > 32 ? max(10, intdiv($iterations, 8)) : $iterations;
    $definition = 'child' === $case ? new ChildDefinition('base') : new Definition();
    $calls = [];
    for ($i = 0; $i < $size; ++$i) {
        $name = 'set'.$i;
        if ('repeated' === $case && 0 === $i % 3) {
            $name = 'set0';
        }
        $calls[] = match ($case) {
            'false' => [$name, [$i], false],
            'mixed' => [$name, [$i], 0 === $i % 2],
            default => [$name, [$i]],
        };
    }
    for ($i = -100; $i < $count; ++$i) {
        if (0 === $i) {
            $start = hrtime(true);
        }
        $definition->setMethodCalls($calls);
    }
    $results['set '.$case] = (hrtime(true) - $start) / $count;
    if (count($definition->getMethodCalls()) !== $size) {
        throw new LogicException('Incorrect tuple count.');
    }
    if ('holes' === $case) {
        $definition->removeMethodCall('set1')->removeMethodCall('set5');
    }

    $targets = ['miss' => 'unknown'];
    if ($size) {
        $targets['first'] = 'set0';
        if ($size > 1) {
            $targets['last'] = 'repeated' === $case ? 'set14' : 'set'.($size - 1);
        }
    }
    foreach ($targets as $position => $name) {
        for ($i = -100; $i < $count; ++$i) {
            if (0 === $i) {
                $start = hrtime(true);
            }
            $found = $definition->hasMethodCall($name);
        }
        $results['has '.$case.' '.$position] = (hrtime(true) - $start) / $count;
        if ($found !== ('miss' !== $position)) {
            throw new LogicException('Incorrect method lookup.');
        }
        for ($i = -100; $i < $count; ++$i) {
            if (0 === $i) {
                $start = hrtime(true);
            }
            $copy = clone $definition;
            $copy->removeMethodCall($name);
        }
        $results['remove '.$case.' '.$position] = (hrtime(true) - $start) / $count;
        if ($copy->hasMethodCall($name) || $found !== $definition->hasMethodCall($name)) {
            throw new LogicException('Incorrect method removal.');
        }
    }
}
echo json_encode($results, \JSON_THROW_ON_ERROR);
