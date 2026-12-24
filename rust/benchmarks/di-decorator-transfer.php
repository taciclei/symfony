<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Compiler\DecoratorServicePass;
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

foreach ([DecoratorServicePass::class, ContainerBuilder::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

if ('rust' === $mode && !function_exists('symfony_rust_decorator_transfer')) {
    throw new LogicException('Missing native decorator tag transfer.');
}

$defaults = ['proxy', 'container.do_not_inline', 'container.service_locator', 'container.service_subscriber', 'container.service_subscriber.locator'];
$pass = new DecoratorServicePass();
$results = [];
foreach ([1, 6, 32, 128, 1024] as $size) {
    foreach (['default', 'none', 'keep', 'role', 'mix', 'collision', 'numeric', 'binary'] as $kind) {
        $source = $wrapper = $keep = [];
        for ($i = 0; $i < $size; ++$i) {
            $key = match ($kind) {
                'default' => ['proxy', 'container.service_locator', 'kernel.event_listener', 'container.service_subscriber', 'role', 'container.do_not_inline'][$i] ?? 'role.'.$i,
                'numeric' => (string) ($i - 2),
                'binary' => "t.\0\xff".$i,
                default => 't.'.$i,
            };
            if ('none' !== $kind) {
                $source[$key] = [['position' => $i]];
            }
            if ('keep' === $kind || ('role' !== $kind && 'collision' !== $kind && 0 === $i % 2)) {
                $keep[] = $key;
            }
            if ('collision' === $kind || ('mix' === $kind && 0 === $i % 3)) {
                $wrapper[$key] = [['override' => true]];
            }
        }

        $expectedOuter = $source;
        $expectedInner = [];
        foreach ('default' === $kind ? $defaults : $keep as $tag) {
            if (isset($expectedOuter[$tag])) {
                $expectedInner[$tag] = $expectedOuter[$tag];
                unset($expectedOuter[$tag]);
            }
        }
        $expectedOuter = array_merge($expectedOuter, $wrapper);
        $expectedOuter['container.decorator'][] = ['id' => 'source', 'inner' => 'outer.inner'];

        $count = max(24, intdiv($iterations, $size));
        $elapsed = 0;
        for ($round = 0; $round <= $count; ++$round) {
            $builder = new ContainerBuilder();
            if ('default' !== $kind) {
                $builder->setParameter('container.behavior_describing_tags', $keep);
            }
            $inner = $builder->register('source')->setTags($source);
            $outer = $builder->register('outer')->setTags($wrapper)->setDecoratedService('source');
            $start = hrtime(true);
            $pass->process($builder);
            $duration = hrtime(true) - $start;
            if ($round) {
                $elapsed += $duration;
            }
            if ($inner->getTags() !== $expectedInner || $outer->getTags() !== $expectedOuter || $builder->getDefinition('outer.inner') !== $inner) {
                throw new LogicException('Unexpected tag transfer for '.$kind.' '.$size);
            }
        }
        $results[$kind.' '.$size] = $elapsed / $count;
    }
}

echo json_encode($results, \JSON_THROW_ON_ERROR), "\n";
