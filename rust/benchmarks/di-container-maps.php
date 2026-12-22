<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Alias;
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

$builder = new class extends ContainerBuilder {
    public array $provided = [];

    public function getAliases(): array
    {
        return $this->provided;
    }
};
$builder->compile();
$dumper = new PhpDumper($builder);
$add = new ReflectionMethod($dumper, 'addAliases');
$results = [];
foreach (['empty' => 0, 'one' => 1, 'small' => 4, 'medium' => 64, 'large' => 512, 'chained' => 96, 'deprecated' => 64, 'qualified' => 128] as $case => $size) {
    $aliases = $rows = [];
    for ($i = $size; $i > 0; --$i) {
        $id = 'qualified' === $case ? 'App\\Storage\\Item'.$i : 'entry'.$i;
        $target = match ($case) {
            'qualified' => 'App\\Contracts\\Catalogue\\Item'.$i,
            'chained' => 'entry'.($i + 1),
            default => 'store.item.'.$i,
        };
        $aliases[$id] = new Alias($target);
        if ('deprecated' === $case && $i % 2) {
            $aliases[$id]->setDeprecated('app', '1', '');
        } else {
            $rows[$id] = '            '.var_export($id, true).' => '.var_export('chained' === $case ? 'entry'.($size + 1) : $target, true).",\n";
        }
    }
    ksort($rows);
    $expected = $size ? "        \$this->aliases = [\n".implode('', $rows)."        ];\n" : "\n        \$this->aliases = [];\n";
    $builder->provided = $aliases;
    if ($expected !== $add->invoke($dumper)) {
        throw new LogicException('Unexpected alias map for '.$case);
    }
    $count = max(1, (int) ($iterations * 16 / max(1, $size)));
    $start = hrtime(true);
    for ($i = 0; $i < $count; ++$i) {
        $found = $add->invoke($dumper);
    }
    $results['aliases '.$case] = (hrtime(true) - $start) / $count;
    if ($expected !== $found) {
        throw new LogicException('Unstable alias output for '.$case);
    }
}

foreach ([4, 64] as $size) {
    $builder = new ContainerBuilder();
    for ($i = 0; $i < $size; ++$i) {
        $builder->register('store.item.'.$i, stdClass::class)->setPublic(true);
        $builder->setAlias('app.item.'.$i, 'store.item.'.$i)->setPublic(true);
    }
    $builder->compile();
    foreach (['single', 'split'] as $case) {
        $options = ['class' => 'CachedShop', 'build_time' => 1234567890, 'as_files' => 'split' === $case, 'inline_factories' => false];
        $expected = (new PhpDumper($builder))->dump($options);
        $code = is_array($expected) ? implode('', $expected) : $expected;
        if (!str_contains($code, "'app.item.0' => 'store.item.0'")) {
            throw new LogicException('Missing alias in the generated container.');
        }
        $count = max(1, (int) ($iterations / (4 === $size ? 8 : 64)));
        $start = hrtime(true);
        for ($i = 0; $i < $count; ++$i) {
            $found = (new PhpDumper($builder))->dump($options);
        }
        $results['aliases '.$case.' '.$size] = (hrtime(true) - $start) / $count;
        if ($found !== $expected) {
            throw new LogicException('Unstable output for '.$case.'.');
        }
    }
}
echo json_encode($results, \JSON_THROW_ON_ERROR);
