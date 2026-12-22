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

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

use function array_pop as popService;
use function symfony_rust_no_preload as noPreload;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

$native = 'rust' === $argv[1];
if ($native !== \extension_loaded('symfony_rust') || $native !== \function_exists('symfony_rust_no_preload')) {
    throw new \LogicException('Unexpected preload backend.');
}

function installPopService(): void
{
    function array_pop(array &$ids): mixed
    {
        $id = popService($ids);
        $GLOBALS['popped'][] = $id;

        return $id;
    }
}

$phase = $argv[2] ?? 'plain';
$builder = new ContainerBuilder();
$first = $builder->register('first')->addArgument(new Reference('second'));
$second = $builder->register('second')->addArgument(new Reference('first'));
$builder->setAlias('root', 'second')->setPublic(true);
$skip = $builder->register('skip')->setPublic(true)->addTag('container.no_preload')->addArgument(new Reference('hidden'));
$hidden = $builder->register('hidden');
$pass = new ResolveNoPreloadPass();
$GLOBALS['popped'] = [];

if ('early' === $phase) {
    installPopService();
}
if ($native && ('early' === $phase ? null : [$skip, $hidden]) !== noPreload($builder)) {
    throw new \LogicException('Unexpected preload selection.');
}
$pass->process($builder);
if ('late' === $phase) {
    installPopService();
}
$pass->process($builder);
if ($first->getTags() || $second->getTags() || [[], [], []] !== $skip->getTag('container.no_preload') || [[], []] !== $hidden->getTag('container.no_preload')) {
    throw new \LogicException('Unexpected exclusion tags.');
}

$order = ['second', 'first', 'skip', 'service_container', null];
if (('early' === $phase ? [...$order, ...$order] : []) !== $GLOBALS['popped']) {
    throw new \LogicException('Unexpected order of service IDs.');
}
