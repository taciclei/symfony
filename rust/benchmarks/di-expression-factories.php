<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Argument\ServiceLocatorArgument;
use Symfony\Component\DependencyInjection\Compiler\MergeExtensionConfigurationPass;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Parameter;
use Symfony\Component\DependencyInjection\ParameterBag\FrozenParameterBag;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\TypedReference;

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

$preloaded = (bool) ini_get('opcache.preload');
if ($preloaded !== class_exists(PassConfig::class, false)) {
    throw new RuntimeException('Unexpected compiler pass configuration preload state.');
}
foreach ([ContainerBuilder::class, MergeExtensionConfigurationPass::class] as $class) {
    if ($preloaded !== class_exists($class, false)) {
        throw new RuntimeException('Unexpected compiler preload state for '.$class);
    }
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

if ('rust' === $mode && !function_exists('symfony_rust_expression_arguments')) {
    throw new LogicException('Missing expression argument support.');
}

$results = [];
foreach (['default', 'frozen'] as $bag) {
    foreach (['empty', 'scalar', 'named', 'typed', 'unused', 'service', 'count', 'many', 'parameter', 'placeholder', 'nested', 'sparse'] as $kind) {
        $builder = new ContainerBuilder('frozen' === $bag ? new FrozenParameterBag(['number' => 17]) : null);
        if ('default' === $bag) {
            $builder->setParameter('number', 17);
        }
        $builder->set('live', $item = new stdClass());
        [$expression, $values, $expected] = match ($kind) {
            'empty' => ['42', [], 42],
            'scalar' => ['arg(0)', [42], 42],
            'named' => ['args.get("foo")', ['foo' => 41], 41],
            'typed' => ['arg(0)', [new TypedReference('live', stdClass::class)], $item],
            'unused' => ['arg(1)', [new Reference('missing'), 43], 43],
            'service' => ['arg(0)', [new Reference('live')], $item],
            'count' => ['args.count()', array_fill(0, 16, new Reference('missing')), 16],
            'many' => ['arg(63)', array_fill(0, 64, new Reference('live')), $item],
            'parameter' => ['parameter("number")', [new Reference('missing')], 17],
            'placeholder' => ['arg(0)', ['%number%'], '%number%'],
            'nested' => ['arg(0)', [new Parameter('number')], 17],
            'sparse' => ['args.get(17)', [5 => new Reference('missing'), 17 => false], false],
        };
        $builder->register('expression', stdClass::class)->setShared(false)->setArguments($values)->setFactory('@='.$expression);
        $builder->register('holder', stdClass::class)->setShared(false)->setProperty('value', new Reference('expression'));
        $first = $builder->get('holder');
        if ($expected !== $first->value) {
            throw new LogicException('Unexpected expression result for '.$kind);
        }
        if ('rust' === $mode && null === symfony_rust_expression_arguments($builder->getParameterBag(), [new ServiceLocatorArgument($values)])) {
            throw new LogicException('Unexpected PHP fallback for '.$kind);
        }

        $start = hrtime(true);
        for ($i = 0; $i < $iterations; ++$i) {
            $holder = $builder->get('holder');
        }
        $results['expression '.$bag.' '.$kind] = (hrtime(true) - $start) / $iterations;
        if ($holder === $first || $expected !== $holder->value) {
            throw new LogicException('Unexpected expression result after repeated construction.');
        }
    }
}

echo json_encode($results, \JSON_THROW_ON_ERROR), "\n";
