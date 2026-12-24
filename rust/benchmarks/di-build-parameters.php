<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Compiler\RemoveBuildParametersPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;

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

foreach ([RemoveBuildParametersPass::class, ContainerBuilder::class, ParameterBag::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

$results = [];
$cases = [
    'empty' => [],
    'one public' => ['public' => 1],
    'one removed' => ['.private' => 1],
    'one array' => ['.keep' => ['%value%']],
    'pair' => ['public' => 1, '.private' => 2],
    'binary' => ["x\0" => 1, ".\xff\0" => 2, ".\0" => null, "\xff." => 3],
];
foreach (['public', 'prefix', 'suffix', 'mixed', 'arrays', 'remove arrays', 'all removed', 'many public', 'many mixed'] as $case) {
    $size = str_starts_with($case, 'many') ? 256 : 32;
    for ($i = 0; $i < $size; ++$i) {
        $selected = match ($case) {
            'prefix' => 0 === $i,
            'suffix' => $size - 1 === $i,
            'mixed', 'many mixed' => 0 === $i % 8,
            'arrays', 'remove arrays', 'all removed' => true,
            default => false,
        };
        $name = ($selected ? '.' : '').'key.'.$i;
        $cases[$case][$name] = in_array($case, ['arrays', 'remove arrays'], true) ? [$i] : $i;
    }
}

foreach ($cases as $case => $input) {
    $preserve = 'remove arrays' !== $case;
    $expected = $input;
    $removed = [];
    foreach ($input as $name => $value) {
        if ('.' === $name[0] && (!$preserve || !is_array($value))) {
            $removed[$name] = $value;
            unset($expected[$name]);
        }
    }
    $builders = [];
    for ($i = 0; $i < 32; ++$i) {
        $builder = new ContainerBuilder(new ParameterBag());
        $builder->getCompiler();
        $builders[] = $builder;
    }
    $pass = new RemoveBuildParametersPass($preserve);
    $batches = max(2, intdiv($iterations, 32 * max(1, intdiv(count($input), 8))));
    $elapsed = 0;
    for ($n = -1; $n < $batches; ++$n) {
        foreach ($builders as $builder) {
            $builder->getParameterBag()->clear();
            $builder->getParameterBag()->add($input);
        }
        $start = hrtime(true);
        foreach ($builders as $builder) {
            $pass->process($builder);
        }
        $duration = hrtime(true) - $start;
        if ($n >= 0) {
            $elapsed += $duration;
        }
        if ($pass->getRemovedParameters() !== $removed) {
            throw new LogicException('Unexpected removal order for '.$case.'.');
        }
    }
    $results['build '.$case] = $elapsed / (32 * $batches);
    foreach ($builders as $builder) {
        if ($builder->getParameterBag()->all() !== $expected) {
            throw new LogicException('Unexpected remaining parameters for '.$case.'.');
        }
    }
}
echo json_encode($results, \JSON_THROW_ON_ERROR);
