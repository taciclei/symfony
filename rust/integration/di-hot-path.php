<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Argument\LazyProxyArgument;
use Symfony\Component\DependencyInjection\Compiler\ResolveHotPathPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

use function symfony_rust_hot_path as hotPath;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$native = 'rust' === $argv[1];
if ($native !== extension_loaded('symfony_rust') || $native !== function_exists('symfony_rust_hot_path')) {
    throw new LogicException('Unexpected hot path backend.');
}

$tag = 'container.hot_path';
$pass = new ResolveHotPathPass();
for ($i = 0; $i < 128; ++$i) {
    $builder = new ContainerBuilder();
    $first = $builder->register('first')->addArgument(new Reference('second'));
    $second = $builder->register('second')->addArgument(new Reference('first'));
    $entry = $builder->register('entry')->addTag($tag);
    $old = $builder->register('old')->setDeprecated('example/app', '1.0', '%service_id% is deprecated.');
    $builder->register('skipped')->addTag('container.excluded');

    switch ($argv[2]) {
        case 'chain':
            $entry->addArgument(new Reference('first'));
            $old->addTag($tag);
            break;
        case 'proxy':
            $ref = new Reference('unresolved');
            $proxy = new LazyProxyArgument($ref);
            $proxy->setValues([$ref, [], new Reference('first')]);
            $entry->addArgument($proxy);
            $old->addTag($tag);
            break;
        case 'callback':
            $old->addTag($tag, [new class($entry) {
                public function __construct(private Definition $entry)
                {
                }

                public function __destruct()
                {
                    $this->entry->addArgument(new Reference('first'));
                }
            }]);
            break;
        default:
            throw new LogicException('Unknown hot path scenario.');
    }

    $callback = 'callback' === $argv[2];
    if ($native) {
        $changes = hotPath($builder->getDefinitions());
        if (($callback ? null : ['old', [$first, $second], [$old]]) !== $changes || $first->hasTag($tag) || !$old->hasTag($tag)) {
            throw new LogicException('Unexpected hot path plan.');
        }
    }

    $pass->process($builder);
    if ($old->hasTag($tag) || $callback === $first->hasTag($tag) || $callback === $second->hasTag($tag)) {
        throw new LogicException('Unexpected initial tag state.');
    }
    $pass->process($builder);
    if ([[]] !== $first->getTag($tag) || [[]] !== $second->getTag($tag) || $old->hasTag($tag)) {
        throw new LogicException('Unexpected repeated tag state.');
    }
}
