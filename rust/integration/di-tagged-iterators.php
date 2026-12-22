<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Argument\IteratorArgument;
use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\Compiler\ResolveTaggedIteratorArgumentPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

use function symfony_rust_tagged_iterator_walk as taggedIteratorWalk;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$native = 'rust' === $argv[1];
if ($native !== extension_loaded('symfony_rust') || $native !== function_exists('symfony_rust_tagged_iterator_walk')) {
    throw new LogicException('Unexpected iterator backend.');
}
$pass = new ResolveTaggedIteratorArgumentPass();
$builder = new ContainerBuilder();
$builder->register('a')->addTag('item');
$builder->register('b')->addTag('item', ['priority' => 10]);
$reader = new ReflectionProperty($pass, 'currentId');
$iterator = new TaggedIteratorArgument('item');

switch ($argv[2]) {
    case 'plain':
        $builder->register('hole');
        $builder->register('42')->addArgument($iterator);
        $builder->removeDefinition('hole');
        $builder->register('007');
        $builder->register('excluded')->addTag('container.excluded');
        $roots = $builder->getDefinitions();
        if ($native && ([5, 42] !== taggedIteratorWalk($roots, 0) || '007' !== taggedIteratorWalk($roots, 5)
            || true !== taggedIteratorWalk([], 0) || null !== taggedIteratorWalk($roots, -1) || null !== taggedIteratorWalk($roots, 100)
        )) {
            throw new LogicException('Unexpected root after a deleted slot.');
        }
        $last = '007';
        break;

    case 'nested':
        $outer = new IteratorArgument([[new Definition(null, [$iterator])]]);
        $builder->register('first')->addMethodCall('set', [$outer]);
        $builder->register('ordinary');
        $builder->setDefinition('custom', new class extends Definition {});
        $roots = $builder->getDefinitions();
        if ($native && ([4, 'first'] !== taggedIteratorWalk($roots, 0) || [0, 'custom', 'ordinary'] !== taggedIteratorWalk($roots, 4))) {
            throw new LogicException('Unexpected resumption before a custom definition.');
        }
        $last = 'custom';
        break;

    case 'mutation':
        $later = new Definition();
        $first = new class($later, $iterator) extends TaggedIteratorArgument {
            public function __construct(private Definition $later, private TaggedIteratorArgument $next)
            {
                parent::__construct('item');
            }

            public function getExclude(): array
            {
                $this->later->setProperty('added', $this->next);

                return [];
            }
        };
        $builder->register('first')->addArgument($first);
        $builder->setDefinition('later', $later);
        $roots = $builder->getDefinitions();
        if ($native && ([4, 'first'] !== taggedIteratorWalk($roots, 0) || 'later' !== taggedIteratorWalk($roots, 4))) {
            throw new LogicException('Unexpected definition before the callback.');
        }
        $last = 'later';
        break;

    default:
        throw new LogicException('Unknown iterator check.');
}

$pass->process($builder);
if ($last !== $reader->getValue($pass) || [new Reference('b'), new Reference('a')] != $iterator->getValues()) {
    throw new LogicException('Unexpected iterator resolution.');
}
