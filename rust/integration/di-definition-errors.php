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

use Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\RuntimeException;
use Symfony\Component\DependencyInjection\Reference;

use function symfony_rust_definition_errors as definitionErrors;

require_once \dirname(__DIR__, 2).'/vendor/autoload.php';

$native = 'rust' === $argv[1];
$phase = $argv[2] ?? 'roots';
if ($native !== \extension_loaded('symfony_rust') || $native && !\function_exists('symfony_rust_definition_errors')) {
    throw new \LogicException('Missing definition error support.');
}

$pass = new DefinitionErrorExceptionPass();
$container = new ContainerBuilder();
$leaf = (new Definition())->addError('inner');
$container->register('broken')->addError('outer')->setProperty('child', $leaf);
$consumer = $container->register('0')->addArgument(new ServiceClosureArgument(new Reference('broken', 0)));
$container->register('excluded')->addTag('container.excluded')->addError('ignored');
$pass->process($container);

if ('live' === $phase) {
    function reset(array &$messages): string
    {
        return 'observed '.$messages[0];
    }
}

if ($native && 0 !== definitionErrors($container->getDefinitions())) {
    throw new \LogicException('Expected runtime deferral and numeric final service ID.');
}
$consumer->setProperty('strict', new Reference('broken'));
if ($native && ('live' === $phase ? null : [0, 'broken', $leaf]) !== definitionErrors($container->getDefinitions())) {
    throw new \LogicException('Incorrect blocking definition.');
}
try {
    $pass->process($container);
    throw new \LogicException('Expected an error.');
} catch (RuntimeException $e) {
    if (('live' === $phase ? 'observed inner' : 'inner') !== $e->getMessage()) {
        throw new \LogicException('Wrong message.', 0, $e);
    }
}
unset($e);
if ($native && 'roots' === $phase) {
    $callback = (new Definition())->addError(static function (): never {
        throw new \LogicException('Evaluated a deferred message.');
    });
    $lazy = (new \ReflectionClass(Definition::class))->newLazyGhost(static function (): never {
        throw new \LogicException('Initialized a lazy definition.');
    });
    $deep = [new Reference('a')];
    for ($i = 0; $i < 50; ++$i) {
        $deep = [$deep];
    }
    if (true !== definitionErrors([]) || null !== definitionErrors(false)
        || null !== definitionErrors(['error' => $callback])
        || 'user' !== definitionErrors(['error' => $callback, 'user' => new Definition(null, [new Reference('error', 4)])])
        || null !== definitionErrors([$lazy]) || null !== definitionErrors([new class extends Definition {}])
        || null !== definitionErrors([new Definition(null, [\NAN])])
        || null !== definitionErrors([new Definition(null, $deep)])
        || null !== definitionErrors([new Definition(null, array_fill(0, 65537, 1))])
    ) {
        throw new \LogicException('Unexpected native error scan.');
    }
}

if ('lifetime' === $phase) {
    for ($i = 0; $i < 4096; ++$i) {
        $builder = new ContainerBuilder();
        $problem = $builder->register('service')->addError('message');
        $weak = \WeakReference::create($problem);
        if ($i % 2) {
            $builder->register('optional')->addArgument(new Reference('service', 0));
        }
        try {
            $pass->process($builder);
            if (0 === $i % 2) {
                throw new \LogicException('Lost a blocking service.');
            }
        } catch (RuntimeException $e) {
            if ($i % 2 || 'message' !== $e->getMessage()) {
                throw $e;
            }
        }
        unset($builder, $problem, $e);
        if (null !== $weak->get()) {
            throw new \LogicException('Retained an errored service.');
        }
    }
}

echo "Definition error checks passed ($phase).\n";
