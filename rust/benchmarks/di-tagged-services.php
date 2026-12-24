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
use Symfony\Component\DependencyInjection\Definition;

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

foreach ([ContainerBuilder::class, Definition::class, ChildDefinition::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

$results = [];
foreach (['empty', 'miss', 'hit', 'excluded', 'numeric', 'child', 'binary', 'resource', 'abstract', 'sparse', 'dense', 'none', 'mixed', 'resources'] as $case) {
    $builder = new ContainerBuilder();
    $size = match ($case) {
        'empty' => 0,
        'sparse', 'dense' => 32,
        'none', 'mixed', 'resources' => 256,
        default => 1,
    };
    $tag = match ($case) {
        'binary' => "role\0\xff",
        'numeric' => '7',
        default => 'role',
    };
    $resource = 'resource' === $case || 'resources' === $case;
    $strict = 'abstract' !== $case;
    $expected = [];
    for ($i = 0; $i < $size; ++$i) {
        $id = 'numeric' === $case ? (string) $i : 'item.'.$i;
        $def = 'child' === $case ? $builder->registerChild($id, 'base') : $builder->register($id, 'Item');
        if ('miss' === $case || 'none' === $case || ('sparse' === $case && $i) || ('mixed' === $case && $i % 4)) {
            $def->addTag('other');
            continue;
        }
        $attributes = ['index' => $i];
        if ($resource) {
            $def->addResourceTag($tag, $attributes);
        } elseif ('excluded' === $case) {
            $def->addResourceTag($tag);
            continue;
        } else {
            $def->setAbstract(!$strict)->addTag($tag, $attributes);
        }
        $expected[$id] = [$attributes];
    }
    for ($round = 0; $round < 2; ++$round) {
        $start = hrtime(true);
        if ($resource) {
            for ($i = 0; $i < $iterations; ++$i) {
                $found = $builder->findTaggedResourceIds($tag, $strict);
            }
        } else {
            for ($i = 0; $i < $iterations; ++$i) {
                $found = $builder->findTaggedServiceIds($tag, $strict);
            }
        }
        $duration = hrtime(true) - $start;
        if ($expected !== $found) {
            throw new LogicException('Unexpected matches for '.$case.'.');
        }
    }
    $results['tags '.$case] = $duration / $iterations;
}
echo json_encode($results, \JSON_THROW_ON_ERROR);
