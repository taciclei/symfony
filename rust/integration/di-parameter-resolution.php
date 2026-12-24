<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\DependencyInjection\Compiler;

use Symfony\Component\DependencyInjection\Argument\IteratorArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;

use function symfony_rust_parameter_walk as parameterWalk;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

$native = 'rust' === $argv[1];
if ($native !== \extension_loaded('symfony_rust') || $native !== \function_exists('symfony_rust_parameter_walk')) {
    throw new \LogicException('Unexpected parameter backend.');
}

$pass = new ResolveParameterPlaceHoldersPass();
$builder = new ContainerBuilder();
$builder->setParameter('n', 42);
$builder->setParameter('name', 'value');
$bag = $builder->getParameterBag();

switch ($argv[2]) {
    case 'roots':
        $builder->register('hole');
        $builder->register('42', 'Example')->addArgument(new IteratorArgument(['plain']));
        $builder->removeDefinition('hole');
        $builder->register('excluded')->addTag('container.excluded')->addArgument('%missing%');
        $roots = $builder->getDefinitions();
        if ($native && (42 !== parameterWalk($roots, $bag, true) || null !== parameterWalk($roots, $bag, -1)
            || null !== parameterWalk($roots, new class extends ParameterBag {}, true))) {
            throw new \LogicException('Unexpected literal walk.');
        }
        $pass->process($builder);
        if ('42' !== (new \ReflectionProperty($pass, 'currentId'))->getValue($pass)) {
            throw new \LogicException('Unexpected last active service.');
        }
        break;

    case 'scalars':
        $reader = $builder->register('reader')->addArgument('%n%');
        $pass->process($builder);
        $values = ['%n%', 'key' => '%name%', 'literal'];
        $expected = [42, 'key' => 'value', 'literal'];
        $reader->setArguments($values);
        if ($native) {
            $reference = '%name%';
            if ($expected !== parameterWalk($values, $bag, false)
                || null !== parameterWalk(['%missing%'], $bag, false)
                || null !== parameterWalk(['%env(PORT)%'], $bag, false)
                || null !== parameterWalk([&$reference], $bag, false)
                || null !== parameterWalk(['%name%' => 'literal'], $bag, false)
            ) {
                throw new \LogicException('Unexpected direct parameter resolution.');
            }
        }
        $pass->process($builder);
        if ($reader->getArguments() !== $expected) {
            throw new \LogicException('Unexpected parameter list.');
        }
        break;

    case 'resume':
        $pass->process($builder);
        $builder->register('reader')->addArgument('%n%');
        $later = $builder->register('later');
        $builder->setDefinition('last', new class($later) extends Definition {
            public function __construct(private Definition $later)
            {
                parent::__construct();
            }

            public function hasTag(string $name): bool
            {
                $this->later->setProperty('live', '%name%');

                return parent::hasTag($name);
            }
        });
        $roots = $builder->getDefinitions();
        if ($native && ([2, 'reader'] !== parameterWalk($roots, $bag, 0)
            || [0, 'last', 'later'] !== parameterWalk($roots, $bag, 2))) {
            throw new \LogicException('Unexpected cursor before custom service.');
        }
        $pass->process($builder);
        if (['live' => '%name%'] !== $later->getProperties()) {
            throw new \LogicException('An earlier service was visited twice.');
        }
        break;

    default:
        throw new \LogicException('Unknown parameter check.');
}
