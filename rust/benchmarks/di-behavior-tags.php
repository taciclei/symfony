<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Compiler\AddBehaviorDescribingTagsPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;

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

foreach ([AddBehaviorDescribingTagsPass::class, ContainerBuilder::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

if ('rust' === $mode && !function_exists('symfony_rust_behavior_tags')) {
    throw new LogicException('Missing native behavior tag compiler.');
}

$key = 'container.behavior_describing_tags';
$defaults = ['proxy', 'container.do_not_inline', 'container.service_locator', 'container.service_subscriber', 'container.service_subscriber.locator', 'container.decoration_order'];
$services = ['container.do_not_inline', 'container.service_locator', 'container.service_subscriber', 'kernel.event_subscriber', 'kernel.event_listener', 'kernel.reset'];
$cases = [
    'empty' => [[], []],
    'default' => [null, []],
    'services' => [null, $services],
    'repeated' => [array_unique(array_merge($defaults, $services)), $services],
    'singleton' => [[], ['custom']],
];
foreach ([1, 6, 32, 256, 1024] as $size) {
    foreach (['unique', 'defaults', 'same', 'mixed', 'sparse', 'numeric', 'binary'] as $kind) {
        $left = $right = [];
        for ($i = 0; $i < $size; ++$i) {
            $left[] = 't.'.$i;
            $right['sparse' === $kind ? 4 * $i + 2 : $i] = match ($kind) {
                'defaults' => $defaults[$i % 6],
                'same' => 'repeat',
                'mixed' => 't.'.($i % 16),
                'numeric' => (string) ($i - 12),
                'binary' => "\0".$i."\xff",
                default => 'new.'.$i,
            };
        }
        $cases[$kind.' '.$size] = [$left, $right];
    }
}

$results = [];
foreach ($cases as $label => [$left, $right]) {
    $builder = new ContainerBuilder();
    $pass = new AddBehaviorDescribingTagsPass($right);
    $expected = array_unique(array_merge($left ?? $defaults, $right));
    $rounds = max(24, intdiv($iterations, max(1, count($right))));
    $elapsed = 0;
    for ($round = 0; $round <= $rounds; ++$round) {
        if (null === $left) {
            $builder->getParameterBag()->remove($key);
        } else {
            $builder->setParameter($key, $left);
        }
        $start = hrtime(true);
        $pass->process($builder);
        $duration = hrtime(true) - $start;
        if ($round) {
            $elapsed += $duration;
        }
    }

    if ($builder->getParameter($key) !== $expected) {
        throw new LogicException('Unexpected behavior tags for '.$label);
    }
    $results[$label] = $elapsed / $rounds;
}

echo json_encode($results, \JSON_THROW_ON_ERROR), "\n";
