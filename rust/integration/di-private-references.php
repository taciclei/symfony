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
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\DependencyInjection\TypedReference;

use function symfony_rust_private_references as privateReferences;

require_once dirname(__DIR__, 2).'/vendor/autoload.php';

$native = 'rust' === $argv[1];
$phase = $argv[2] ?? 'roots';
if ($native !== extension_loaded('symfony_rust') || $native && !function_exists('symfony_rust_private_references')) {
    throw new LogicException('Missing private reference support.');
}
$container = new ContainerBuilder();
$pass = new AliasDeprecatedPublicServicesPass();
$pass->process($container);
$aliases = ['legacy' => '.container.private.legacy'];
$container->register('legacy')->setPublic(true)->addTag('container.private', ['package' => 'app/test', 'version' => '1.0']);
$ref = new Reference('legacy');
$item = $container->register('consumer')->setArguments([5 => $ref, 'nested' => [2 => [$ref]]])
    ->setProperty('dep', new TypedReference('legacy', stdClass::class))
    ->addMethodCall('set', ['arg' => $ref]);
if ($native && 'roots' === $phase) {
    if ('consumer' !== privateReferences($container->getDefinitions(), [])
        || null !== privateReferences($container->getDefinitions(), $aliases)
        || [[5, ['nested', [[2, [0]]]]], ['dep'], [0 => ['arg']]] !== privateReferences($item, $aliases)
        || null !== privateReferences(new class extends Definition {}, $aliases)
        || null !== privateReferences(new Definition(null, [new TypedReference('legacy', stdClass::class, attributes: [new stdClass()])]), $aliases)
        || null !== privateReferences(new Definition(null, [\NAN]), $aliases)
    ) {
        throw new LogicException('Unexpected private reference plan.');
    }
    $lazy = (new ReflectionClass(Definition::class))->newLazyGhost(static function (): void {
        throw new LogicException('Unexpected initialization.');
    });
    $deep = [0];
    for ($i = 0; $i < 49; ++$i) {
        $deep = [$deep];
    }
    if (null !== privateReferences($lazy, $aliases)
        || null !== privateReferences(new Definition(null, $deep), $aliases)
        || null !== privateReferences(new Definition(null, array_fill(0, 65537, null)), $aliases)
    ) {
        throw new LogicException('Unexpected traversal of unsupported input.');
    }
}
$pass->process($container);
$container->getDefinition('.container.private.legacy')->clearTag('container.private');
if ('.container.private.legacy' !== (string) $item->getArgument('nested')[2][0]
    || $item->getArgument(5) === $item->getProperties()['dep']
    || '.container.private.legacy' !== (string) $item->getMethodCalls()[0][1]['arg']
) {
    throw new LogicException('Incorrect reference replacement.');
}

if ('live' === $phase) {
    $weak = new WeakMap();
    $holder = $container->register('holder')->addArgument(new Reference('legacy'));
    $weak[$holder->getArgument(0)] = new class($holder) {
        public function __construct(private Definition $definition)
        {
        }

        public function __destruct()
        {
            $this->definition->setProperty('added', new Reference('legacy'));
        }
    };
    if ($native && null !== privateReferences($holder, $aliases)) {
        throw new LogicException('Skipped a weak reference.');
    }
    $pass->process($container);
    if (count($weak) || '.container.private.legacy' !== (string) $holder->getProperties()['added']) {
        throw new LogicException('Skipped a destructor change.');
    }
}
if ('lifetime' === $phase) {
    for ($i = 0; $i < 4096; ++$i) {
        $item->setArguments([[new Reference('legacy')]]);
        $previous = WeakReference::create($item->getArgument(0)[0]);
        $pass->process($container);
        if (null !== $previous->get() || '.container.private.legacy' !== (string) $item->getArgument(0)[0]) {
            throw new LogicException('Retained a replaced reference.');
        }
    }
}

echo "Private reference checks passed ($phase).\n";
