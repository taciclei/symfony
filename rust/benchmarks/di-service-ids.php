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

$results = [];
foreach ([1, 4, 64, 256] as $size) {
    $builder = new ContainerBuilder();
    $definitions = $removed = [];
    for ($i = 0; $i < $size; ++$i) {
        $id = 'shop.item.'.$i;
        $definition = $builder->register($id, stdClass::class)->setPublic(true);
        if (0 === $i % 3) {
            $definition->setSynthetic(true);
            $removed['.'.$i.'_item~1234abc'] = true;
        }
        if (0 === $i % 2) {
            $builder->register('old.item.'.$i, stdClass::class);
            $removed['old.item.'.$i] = true;
        }
        $definitions[$id] = (new Definition())->setPublic(0 !== $i % 2)->setSynthetic(0 === $i % 3);
    }
    $builder->compile();
    $tables = new class extends ContainerBuilder {
        public ?array $definitionsForDump = null;
        public ?array $removedForDump = null;

        public function getDefinitions(): array
        {
            return $this->definitionsForDump ?? parent::getDefinitions();
        }

        public function getRemovedIds(): array
        {
            return $this->removedForDump ?? parent::getRemovedIds();
        }
    };
    $tables->compile();
    $tables->definitionsForDump = $definitions;
    $tables->removedForDump = $removed;
    $dumper = new PhpDumper($tables);
    (new ReflectionProperty($dumper, 'sortedDefinitions'))->setValue($dumper, $definitions);
    foreach (['synthetic', 'private', 'inline'] as $case) {
        (new ReflectionProperty($dumper, 'asFiles'))->setValue($dumper, 'private' === $case);
        $method = new ReflectionMethod($dumper, 'synthetic' === $case ? 'addSyntheticIds' : 'addRemovedIds');
        $expected = $method->invoke($dumper);
        $valid = match ($case) {
            'synthetic' => str_contains($expected, "'shop.item.0' => true,") && intdiv($size + 2, 3) === substr_count($expected, ' => true,'),
            'private' => str_contains($expected, 'removed-ids.php'),
            'inline' => str_contains($expected, "'shop.item.0' => true,") && str_contains($expected, "'old.item.0' => true,") && !str_contains($expected, '~1234abc'),
        };
        if (!$valid) {
            throw new LogicException('Invalid service ID table for '.$case);
        }

        $count = max(10, intdiv(8 * $iterations, $size));
        $start = hrtime(true);
        for ($i = 0; $i < $count; ++$i) {
            $found = $method->invoke($dumper);
        }
        $results['ids '.$case.' '.$size] = (hrtime(true) - $start) / $count;
        if ($found !== $expected) {
            throw new LogicException('Unstable service ID table for '.$case);
        }
    }

    foreach (['single', 'split'] as $layout) {
        $options = ['build_time' => 1234567890, 'class' => 'CachedShop', 'as_files' => 'split' === $layout, 'inline_factories' => false];
        $expected = (new PhpDumper($builder))->dump($options);
        $code = is_array($expected) ? implode('', $expected) : $expected;
        if (!str_contains($code, "'shop.item.0' => true,") || !str_contains($code, "'old.item.0' => true,")) {
            throw new LogicException('Missing generated service IDs.');
        }

        $count = max(2, intdiv($iterations, max(8, $size)));
        $start = hrtime(true);
        for ($i = 0; $i < $count; ++$i) {
            $found = (new PhpDumper($builder))->dump($options);
        }
        $results['ids '.$layout.' '.$size] = (hrtime(true) - $start) / $count;
        if ($found !== $expected) {
            throw new LogicException('Unstable service IDs for '.$layout);
        }
    }
}
echo json_encode($results, \JSON_THROW_ON_ERROR);
