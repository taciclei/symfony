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
use Symfony\Component\DependencyInjection\LazyProxy\PhpDumper\DumperInterface;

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

final class CandidateProbe implements DumperInterface
{
    public int $calls = 0;

    public function isProxyCandidate(Definition $definition, ?bool &$asGhostObject = null, ?string $id = null): bool
    {
        ++$this->calls;

        return $asGhostObject = true;
    }

    public function getProxyCode(Definition $definition, ?string $id = null): string
    {
        return '';
    }

    public function getProxyFactoryCode(Definition $definition, string $id, string $factoryCode): string
    {
        throw new LogicException('Unexpected factory generation.');
    }
}

class CandidateItem
{
}

if ('rust' === $mode && !function_exists('symfony_rust_proxy_candidates')) {
    throw new LogicException('Missing proxy candidate selection.');
}

$builder = new ContainerBuilder();
$builder->setResourceTracking(false);
$builder->compile();
$dumper = new PhpDumper($builder);
$proxy = new CandidateProbe();
$dumper->setProxyDumper($proxy);
$dumper->dump();

// Time the real private methods without ReflectionMethod dispatch per call.
$select = (function (Definition $definition, int $count, bool $expected): float {
    $ghost = true;
    $start = hrtime(true);
    for ($i = 0; $i < $count; ++$i) {
        $selected = $this->isProxyCandidate($definition, $ghost, 'item');
    }
    $elapsed = hrtime(true) - $start;
    if (($expected ? $definition : null) !== $selected || $expected !== $ghost) {
        throw new LogicException('Unexpected proxy selection.');
    }

    return $elapsed / $count;
})->bindTo($dumper, PhpDumper::class);
$scan = (function (array $definitions, int $count): float {
    $this->sortedDefinitions = $definitions;
    $start = hrtime(true);
    for ($i = 0; $i < $count; ++$i) {
        $generated = $this->generateProxyClasses();
    }
    $elapsed = hrtime(true) - $start;
    if ($generated) {
        throw new LogicException('Unexpected generated proxy.');
    }

    return $elapsed / $count;
})->bindTo($dumper, PhpDumper::class);

$results = [];
foreach (['plain' => null, 'factory' => ['Item', 'create'], 'closure' => ['Closure', 'fromCallable'], 'lazy' => null, 'near' => ['closure', 'fromCallable']] as $kind => $factory) {
    $definition = (new Definition(stdClass::class))->setFactory($factory)->setLazy(!in_array($kind, ['plain', 'factory'], true));
    $results['candidate '.$kind] = $select($definition, $iterations * 8, in_array($kind, ['lazy', 'near'], true));
}

foreach ([1, 4, 64, 256] as $size) {
    $definitions = [];
    for ($i = 0; $i < $size; ++$i) {
        $definitions['service.'.$i] = new Definition(stdClass::class);
    }
    $last = $definitions['service.'.($size - 1)];
    foreach (['eager', 'closure', 'late', 'early'] as $kind) {
        $definitions['service.0']->setLazy(false);
        $last->setLazy(false)->setFactory(null);
        if ('closure' === $kind) {
            $last->setLazy(true)->setFactory('Closure::fromCallable');
        } elseif ('late' === $kind) {
            $last->setLazy(true);
        } elseif ('early' === $kind) {
            $definitions['service.0']->setLazy(true);
        }

        $count = max(64, intdiv(4 * $iterations, $size));
        $proxy->calls = 0;
        $results['scan '.$kind.' '.$size] = $scan($definitions, $count);
        if ((in_array($kind, ['early', 'late'], true) ? $count : 0) !== $proxy->calls) {
            throw new LogicException('Unexpected proxy callback count.');
        }
    }
}

foreach ([4, 64, 256] as $size) {
    $builder = new ContainerBuilder();
    for ($i = 0; $i < $size; ++$i) {
        $builder->register('item.'.$i, CandidateItem::class)->setPublic(true)->setLazy(3 === $i % 8);
    }
    $builder->compile();
    foreach (['single', 'split'] as $layout) {
        $options = ['class' => 'CandidateCache', 'build_time' => 1234567890, 'file' => __FILE__, 'as_files' => 'split' === $layout, 'inline_factories' => false];
        $expected = (new PhpDumper($builder))->dump($options);
        $count = max(3, intdiv($iterations, 4 * $size));
        $start = hrtime(true);
        for ($i = 0; $i < $count; ++$i) {
            $actual = (new PhpDumper($builder))->dump($options);
        }
        $results['proxy dump '.$layout.' '.$size] = (hrtime(true) - $start) / $count;
        if ($expected !== $actual || !str_contains(serialize($actual), 'newLazyGhost')) {
            throw new LogicException('Unexpected lazy service output.');
        }
    }
}

echo json_encode($results, \JSON_THROW_ON_ERROR), "\n";
