<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Compiler\AutoAliasServicePass;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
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

$preloaded = (bool) ini_get('opcache.preload');
if ($preloaded !== class_exists(PassConfig::class, false)) {
    throw new RuntimeException('Unexpected compiler pass configuration preload state.');
}
foreach ([AutoAliasServicePass::class, ContainerBuilder::class] as $class) {
    if ($preloaded !== class_exists($class, false)) {
        throw new RuntimeException('Unexpected compiler preload state for '.$class);
    }
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

if ('rust' === $mode && !function_exists('symfony_rust_auto_alias')) {
    throw new LogicException('Missing automatic alias support.');
}

$pass = new AutoAliasServicePass();
$results = [];
foreach (['plain', 'literal', 'alias', 'absent', 'whole', 'embedded', 'multi', 'nested', 'missing', 'fallback'] as $kind) {
    $format = match ($kind) {
        'alias' => 'reader',
        'absent' => 'absent',
        'whole' => '%connection%',
        'embedded' => '%db%.read',
        'multi' => '%db%.%role%',
        'nested' => '%nested%',
        'missing' => '%db%.absent',
        default => 'mysql.read',
    };
    $matches = !in_array($kind, ['plain', 'absent', 'missing'], true);
    $expected = 'alias' === $kind ? 'reader' : 'mysql.read';
    foreach ([1, 8, 64] as $size) {
        $count = max(8, intdiv($iterations, $size));
        $elapsed = 0;
        for ($round = 0; $round < $count; ++$round) {
            $container = new ContainerBuilder();
            $container->setParameter('db', 'mysql');
            $container->setParameter('role', 'read');
            $container->setParameter('connection', 'mysql.read');
            $container->setParameter('nested', '%db%.%role%');
            $container->register('mysql.read');
            $container->setAlias('reader', 'mysql.read');
            $sources = [];
            for ($i = 0; $i < $size; ++$i) {
                $id = 'service.'.$i;
                $source = $sources[$id] = $container->register($id)->setPublic(0 === $i % 2);
                if ('fallback' === $kind) {
                    $source->addTag('auto_alias', ['format' => '%db%.absent']);
                }
                if ('plain' !== $kind) {
                    $source->addTag('auto_alias', ['format' => $format]);
                }
            }

            $start = hrtime(true);
            $pass->process($container);
            $elapsed += hrtime(true) - $start;

            if (1 + ($matches ? $size : 0) !== count($container->getAliases())) {
                throw new LogicException('Incorrect alias count.');
            }
            foreach ($sources as $id => $source) {
                if (!$matches) {
                    if ($container->getDefinition($id) !== $source) {
                        throw new LogicException('Unexpected replacement.');
                    }
                    continue;
                }
                $target = $container->getAlias($id);
                if ($container->hasDefinition($id) || (string) $target !== $expected || $source->isPublic() !== $target->isPublic()) {
                    throw new LogicException('Incorrect automatic alias.');
                }
            }
        }
        if ('rust' === $mode && 'plain' !== $kind && ($matches ? $expected : false) !== symfony_rust_auto_alias($container, $format)) {
            throw new LogicException('Missing native target lookup.');
        }
        $results['auto alias '.$kind.' '.$size] = $elapsed / $count;
    }
}

echo json_encode($results, \JSON_THROW_ON_ERROR), "\n";
