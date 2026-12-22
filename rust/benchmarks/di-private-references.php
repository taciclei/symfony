<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Compiler\AliasDeprecatedPublicServicesPass;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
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
foreach ([AliasDeprecatedPublicServicesPass::class, ContainerBuilder::class] as $class) {
    if ($preloaded !== class_exists($class, false)) {
        throw new RuntimeException('Unexpected compiler preload state for '.$class);
    }
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

if ('rust' === $mode && !function_exists('symfony_rust_private_references')) {
    throw new LogicException('Missing private reference support.');
}

$results = [];
$privateId = '.container.private.legacy';
$behavior = ContainerInterface::IGNORE_ON_INVALID_REFERENCE;
foreach (['plain', 'untagged', 'private', 'absent', 'argument', 'property', 'method', 'mixed', 'nested', 'typed'] as $kind) {
    $tagged = !in_array($kind, ['plain', 'untagged'], true);
    $moved = $tagged && 'private' !== $kind;
    $target = 'absent' === $kind ? 'other' : 'legacy';
    $expected = $moved && 'legacy' === $target ? $privateId : $target;
    foreach ([1, 8, 64] as $size) {
        $count = max(8, intdiv($iterations, $size));
        $elapsed = 0;
        for ($round = 0; $round < $count; ++$round) {
            $container = new ContainerBuilder();
            $source = $container->register('legacy')->setPublic('private' !== $kind);
            if ($tagged) {
                $source->addTag('container.private', ['package' => 'app/test', 'version' => '1.0']);
            }
            $reference = 'typed' === $kind ? new TypedReference($target, stdClass::class, $behavior) : new Reference($target, $behavior);
            $consumers = [];
            for ($i = 0; $i < $size; ++$i) {
                $consumer = $consumers[] = $container->register('consumer.'.$i);
                if ('plain' === $kind) {
                    continue;
                }
                if ('property' === $kind || 'mixed' === $kind) {
                    $consumer->setProperty('reader', $reference);
                }
                if ('method' === $kind || 'mixed' === $kind) {
                    $consumer->addMethodCall('setReader', [$reference]);
                }
                if ('property' !== $kind && 'method' !== $kind) {
                    $consumer->addArgument('nested' === $kind ? [[$reference]] : $reference);
                }
            }
            $pass = new AliasDeprecatedPublicServicesPass();

            $start = hrtime(true);
            $pass->process($container);
            $elapsed += hrtime(true) - $start;

            if ($container->hasAlias('legacy') !== $moved || $container->getDefinition($moved ? $privateId : 'legacy') !== $source
                || ($moved && (!$container->getAlias('legacy')->isDeprecated() || (string) $container->getAlias('legacy') !== $privateId))
            ) {
                throw new LogicException('Incorrect service placement.');
            }
            foreach ($consumers as $consumer) {
                $refs = match ($kind) {
                    'plain' => [],
                    'property' => [$consumer->getProperties()['reader']],
                    'method' => [$consumer->getMethodCalls()[0][1][0]],
                    'mixed' => [$consumer->getArgument(0), $consumer->getProperties()['reader'], $consumer->getMethodCalls()[0][1][0]],
                    'nested' => [$consumer->getArgument(0)[0][0]],
                    default => [$consumer->getArgument(0)],
                };
                foreach ($refs as $ref) {
                    if ((string) $ref !== $expected || $ref->getInvalidBehavior() !== $behavior || ($target === $expected) !== ($ref === $reference)) {
                        throw new LogicException('Incorrect reference replacement.');
                    }
                }
            }
        }
        if ('rust' === $mode && true !== symfony_rust_private_references($source, $moved ? ['legacy' => $privateId] : [])) {
            throw new LogicException('Missing native reference check.');
        }
        $results['private reference '.$kind.' '.$size] = $elapsed / $count;
    }
}

echo json_encode($results, \JSON_THROW_ON_ERROR), "\n";
