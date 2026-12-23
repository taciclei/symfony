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

foreach ([ChildDefinition::class, ContainerBuilder::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

if ('rust' === $mode && !function_exists('symfony_rust_service_tag_names')) {
    throw new LogicException('Missing native tag enumeration.');
}

$results = [];
foreach ([0, 1, 4, 64, 256, 1024] as $size) {
    $cases = $size ? ['none', 'rare', 'same', 'unique', 'numeric', 'mixed', 'wide', 'queried', 'sparse'] : ['empty'];
    foreach ($cases as $kind) {
        $builder = new ContainerBuilder();
        for ($i = 0; $i < $size; ++$i) {
            $id = 's.'.$i;
            $definition = 'mixed' === $kind && 2 === $i % 3 ? $builder->setDefinition($id, new ChildDefinition('parent')) : $builder->register($id, stdClass::class);
            if ('none' === $kind || ('rare' === $kind && $i % 32)) {
                continue;
            }
            $tag = match ($kind) {
                'rare', 'same' => 'tag',
                'numeric' => (string) ($i - 5),
                'wide', 'mixed', 'queried' => 'query.'.($i % 11),
                default => 'tag.'.$i,
            };
            $definition->addTag($tag, ['key' => $i]);
            if ('wide' === $kind || 'mixed' === $kind) {
                $definition->addTag('tag.'.$i)->addTag('shared')->addTag('shared')->addTag('rare.'.($i % 21));
            }
            if ('sparse' === $kind && 1 === $i % 3) {
                $builder->removeDefinition($id);
            }
        }

        $queries = [];
        if ('queried' === $kind || 'mixed' === $kind) {
            for ($i = 0; $i < 7; ++$i) {
                $queries[] = 'query.'.$i;
                $builder->findTaggedServiceIds('query.'.$i);
            }
        }
        $keys = [];
        foreach ($builder->getDefinitions() as $definition) {
            $keys[] = array_keys($definition->getTags());
        }
        $tags = array_unique(array_merge([], ...$keys));
        $count = max(32, intdiv($iterations, max(1, $size)));
        foreach (['findTags' => $tags, 'findUnusedTags' => array_values(array_diff($tags, $queries))] as $method => $expected) {
            if ($expected !== $builder->$method()) {
                throw new LogicException('Unexpected initial tags for '.$kind);
            }

            $start = hrtime(true);
            for ($i = 0; $i < $count; ++$i) {
                $actual = $builder->$method();
            }
            $elapsed = hrtime(true) - $start;
            if ($expected !== $actual) {
                throw new LogicException('Unexpected tags after '.$kind);
            }
            $results[$method.' '.$kind.' '.$size] = $elapsed / $count;
        }
    }
}
echo json_encode($results, \JSON_THROW_ON_ERROR), "\n";
