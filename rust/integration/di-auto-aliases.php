<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\DependencyInjection\ParameterBag;

use Symfony\Component\DependencyInjection\Compiler\AutoAliasServicePass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

use function str_contains as contains;
use function str_starts_with as startsWith;
use function symfony_rust_auto_alias as autoAlias;

require_once \dirname(__DIR__, 2).'/vendor/autoload.php';

$native = 'rust' === $argv[1];
$phase = $argv[2] ?? 'roots';
if ($native !== \extension_loaded('symfony_rust') || $native && !\function_exists('symfony_rust_auto_alias')) {
    throw new \LogicException('Missing automatic alias support.');
}
$pass = new AutoAliasServicePass();
$exercise = static function () use ($pass): ContainerBuilder {
    $container = new ContainerBuilder();
    $container->register('mysql.reader');
    $container->setParameter('db', 'mysql');
    $container->setParameter('nested', '%db%.reader');
    $container->register('a')->addTag('auto_alias', ['format' => '%db%.reader']);
    $container->register('b')->addTag('auto_alias', ['format' => '%nested%']);
    $container->register('c')->addTag('auto_alias', ['format' => 'a']);
    $container->register('d')->addTag('auto_alias', ['format' => '%db%.reader']);
    $pass->process($container);
    foreach (['a', 'b', 'c', 'd'] as $name) {
        if (('c' === $name ? 'a' : 'mysql.reader') !== (string) $container->getAlias($name)) {
            throw new \LogicException('Incorrect automatic alias.');
        }
    }

    return $container;
};

if ('late' === $phase) {
    $exercise();
}
$GLOBALS['calls'] = [];
if ('late' === $phase || 'binding' === $phase) {
    function str_contains(string $value, string $part): bool
    {
        $GLOBALS['calls'][] = 'contains.'.$value;

        return contains($value, $part);
    }

    function str_starts_with(string $value, string $part): bool
    {
        $GLOBALS['calls'][] = 'starts.'.$value;

        return startsWith($value, $part);
    }
}

$container = $exercise();
$expected = ['contains.%db%.reader', 'starts.db', 'contains.%nested%', 'starts.nested', 'contains.%db%.reader', 'starts.db', 'contains.a', 'contains.%db%.reader', 'starts.db'];
if (('binding' === $phase ? $expected : []) !== $GLOBALS['calls']) {
    throw new \LogicException('Unexpected parameter callback order.');
}

if ($native && 'roots' === $phase) {
    if ('mysql.reader' !== autoAlias($container, '%nested%') || 'a' !== autoAlias($container, 'a')
        || false !== autoAlias($container, '%db%.missing') || null !== autoAlias($container, '%missing%')
        || null !== autoAlias($container, '%env(DATABASE)%') || null !== autoAlias($container, null)
        || null !== autoAlias($container, str_repeat('a', 65537)) || null !== autoAlias(new class extends ContainerBuilder {}, 'alias')
    ) {
        throw new \LogicException('Incorrect automatic alias selection.');
    }
    $container->setParameter('db', 'sqlite');
    if (false !== autoAlias($container, '%nested%')) {
        throw new \LogicException('Retained the previous parameter.');
    }
    $container->setAlias('sqlite.reader', 'mysql.reader');
    if ('sqlite.reader' !== autoAlias($container, '%nested%')) {
        throw new \LogicException('Missing alias target.');
    }
    $container->setParameter('db', '%nested%');
    if (null !== autoAlias($container, '%nested%')) {
        throw new \LogicException('Unbounded expansion.');
    }
    $container->setParameter('db', 'mysql');
    $container->deprecateParameter('db', 'test', '1.0');
    if (null !== autoAlias($container, '%db%.reader')) {
        throw new \LogicException('Skipped a deprecation.');
    }
    $lazy = (new \ReflectionClass(ContainerBuilder::class))->newLazyGhost(static function (): void {
        throw new \LogicException('Unexpected builder initialization.');
    });
    if (null !== autoAlias($lazy, 'name')) {
        throw new \LogicException('Read a lazy builder.');
    }
}

if ('lifetime' === $phase) {
    for ($i = 0; $i < 4096; ++$i) {
        $source = $container->setDefinition('source', new Definition())->addTag('auto_alias', ['format' => '%db%.reader']);
        $weak = \WeakReference::create($source);
        unset($source);
        $pass->process($container);
        if (null !== $weak->get() || 'mysql.reader' !== (string) $container->getAlias('source')) {
            throw new \LogicException('Retained a removed definition.');
        }
    }
}

echo "Auto alias checks passed ($phase).\n";
