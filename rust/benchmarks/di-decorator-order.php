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
use Symfony\Component\DependencyInjection\Compiler\DecoratorServicePass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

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

foreach ([DecoratorServicePass::class, ContainerBuilder::class, Definition::class, ChildDefinition::class, Reference::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

function prepareDecorators(string $case, int $size): ContainerBuilder
{
    $builder = new ContainerBuilder();
    if ('empty' === $case) {
        return $builder;
    }
    if ('plain' === $case || 'services' === $case) {
        for ($i = 0; $i < $size; ++$i) {
            $builder->register('service.'.$i);
        }

        return $builder;
    }
    if ('child' === $case) {
        $builder->registerChild('child', 'parent');

        return $builder;
    }
    if ('custom' === $case) {
        $builder->setDefinition('source', new class extends Definition {});
    } else {
        $builder->register('source')->addTag('role');
    }
    if ('chain' === $case) {
        for ($i = 1; $i < $size; ++$i) {
            $builder->register('d.'.$i)->setDecoratedService(1 === $i ? 'source' : 'd.'.($i - 1), null, $i);
        }

        return $builder;
    }
    if ('mixed' === $case || 'many' === $case) {
        for ($i = 0; $i < $size; $i += 4) {
            $id = 0 === $i ? 'source' : 'repo.'.$i;
            if ($i) {
                $builder->register($id);
            }
            $builder->register('outer.'.$i)->setDecoratedService($id, null, -1);
            $builder->register('inner.'.$i)->setDecoratedService($id, null, 1);
            $builder->register('middle.'.$i)->setDecoratedService($id, null, 1);
        }

        return $builder;
    }
    if ('ignored' === $case) {
        $builder->register('wrapper')->setDecoratedService('missing', null, 0, ContainerInterface::IGNORE_ON_INVALID_REFERENCE);

        return $builder;
    }
    if ('alias' === $case) {
        $builder->setAlias('alias', 'source');
        $builder->register('wrapper')->setDecoratedService('alias');

        return $builder;
    }
    $first = $builder->register('a')->setDecoratedService('source', null, 'extremes' === $case ? \PHP_INT_MIN : 0);
    if ('inner' === $case) {
        $first->addArgument(new Reference('.inner'));
    }
    if ('parameter' === $case) {
        $builder->setParameter('container.behavior_describing_tags', ['role']);
    }
    if ('nested' === $case) {
        $builder->register('b')->setDecoratedService('a', null, 2);
        $builder->register('c')->setDecoratedService('source', null, -1);
    } elseif (in_array($case, ['tie', 'reverse', 'extremes', 'constraint'], true)) {
        $priority = match ($case) {
            'reverse' => 1,
            'extremes' => \PHP_INT_MAX,
            default => 0,
        };
        $second = $builder->register('b')->setDecoratedService('source', null, $priority);
        if ('constraint' === $case) {
            $second->addTag('container.decoration_order', ['within' => ['a']]);
        }
    }

    return $builder;
}

function checkDecorators(ContainerBuilder $builder, string $case, int $size): bool
{
    if ('mixed' === $case || 'many' === $case) {
        for ($i = 0; $i < $size; $i += 4) {
            if ('outer.'.$i !== (string) $builder->getAlias(0 === $i ? 'source' : 'repo.'.$i)
                || 'middle.'.$i !== (string) $builder->getAlias('outer.'.$i.'.inner')
                || 'inner.'.$i !== (string) $builder->getAlias('middle.'.$i.'.inner')
                || !$builder->hasDefinition('inner.'.$i.'.inner')
            ) {
                return false;
            }
        }

        return true;
    }

    return match ($case) {
        'empty' => !$builder->getAliases(),
        'plain', 'services' => $builder->hasDefinition('service.'.($size - 1)) && !$builder->getAliases(),
        'child' => $builder->getDefinition('child') instanceof ChildDefinition,
        'chain' => 'd.1' === (string) $builder->getAlias('source') && $builder->getDefinition('d.'.($size - 1))->hasTag('role'),
        'ignored' => !$builder->hasDefinition('wrapper') && !$builder->getAliases(),
        'alias' => 'wrapper' === (string) $builder->getAlias('alias') && 'source' === (string) $builder->getAlias('wrapper.inner'),
        'inner' => 'a.inner' === (string) $builder->getDefinition('a')->getArgument(0),
        'parameter' => $builder->getDefinition('a.inner')->hasTag('role'),
        'nested' => 'b' === (string) $builder->getAlias('a') && $builder->getDefinition('c')->hasTag('role'),
        'tie' => 'b' === (string) $builder->getAlias('source') && 'a' === (string) $builder->getAlias('b.inner'),
        'reverse', 'extremes', 'constraint' => 'a' === (string) $builder->getAlias('source') && 'b' === (string) $builder->getAlias('a.inner'),
        default => 'a' === (string) $builder->getAlias('source') && $builder->hasDefinition('a.inner'),
    };
}

$results = [];
$pass = new DecoratorServicePass();
foreach (['empty', 'plain', 'child', 'one', 'tie', 'reverse', 'extremes', 'inner', 'nested', 'alias', 'ignored', 'parameter', 'custom', 'constraint', 'services', 'mixed', 'chain', 'many'] as $case) {
    $size = match ($case) {
        'services', 'mixed', 'chain' => 32,
        'many' => 256,
        default => 1,
    };
    $count = max(10, intdiv($iterations, $size));
    for ($round = 0; $round < 2; ++$round) {
        $builders = [];
        for ($i = 0; $i < $count; ++$i) {
            $builders[] = prepareDecorators($case, $size);
        }
        $start = hrtime(true);
        foreach ($builders as $builder) {
            $pass->process($builder);
        }
        $duration = hrtime(true) - $start;
        foreach ($builders as $builder) {
            if (!checkDecorators($builder, $case, $size)) {
                throw new LogicException('Unexpected decorator order for '.$case.'.');
            }
        }
        unset($builder, $builders);
    }
    $results['decorator '.$case] = $duration / $count;
}
echo json_encode($results, \JSON_THROW_ON_ERROR);
