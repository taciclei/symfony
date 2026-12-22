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

use Symfony\Component\DependencyInjection\Argument\ArgumentInterface;
use Symfony\Component\DependencyInjection\Argument\LazyProxyArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

use function symfony_rust_hot_path as hotPath;

/**
 * Propagate "container.hot_path" tags to referenced services.
 *
 * @author Nicolas Grekas <p@tchwork.com>
 */
class ResolveHotPathPass extends AbstractRecursivePass
{
    protected bool $skipScalars = true;

    private array $resolvedIds = [];

    public function process(ContainerBuilder $container): void
    {
        try {
            parent::process($container);
            $container->getDefinition('service_container')->clearTag('container.hot_path');
        } finally {
            $this->resolvedIds = [];
        }
    }

    protected function processValue(mixed $value, bool $isRoot = false): mixed
    {
        static $enabled;
        if ($isRoot && \is_array($value) && self::class === static::class && !$this->resolvedIds
            && ($enabled ??= \extension_loaded('symfony_rust') && \function_exists('symfony_rust_hot_path'))
            && ContainerBuilder::class === $this->container::class && null !== $plan = hotPath($value)
        ) {
            if (\is_array($plan)) {
                [$plan, $changes, $removals] = $plan;
                foreach ($removals as $target) {
                    $target->clearTag('container.hot_path');
                }
                foreach ($changes as $target) {
                    $target->addTag('container.hot_path');
                }
            }
            if (true !== $plan) {
                $this->currentId = $plan;
            }

            return $value;
        }

        if ($value instanceof ArgumentInterface) {
            if ($value instanceof LazyProxyArgument && $resolvedReference = $value->getValues()[2]) {
                $this->processValue($resolvedReference);
            }

            return $value;
        }

        if ($value instanceof Definition && $isRoot) {
            if ($value->isDeprecated()) {
                return $value->clearTag('container.hot_path');
            }

            $this->resolvedIds[$this->currentId ?? ''] = true;

            if (!$value->hasTag('container.hot_path')) {
                return $value;
            }
        }

        if ($value instanceof Reference && ContainerBuilder::IGNORE_ON_UNINITIALIZED_REFERENCE !== $value->getInvalidBehavior() && $this->container->hasDefinition($id = (string) $value)) {
            $definition = $this->container->getDefinition($id);

            if ($definition->isDeprecated() || $definition->hasTag('container.hot_path')) {
                return $value;
            }

            $definition->addTag('container.hot_path');

            if (isset($this->resolvedIds[$id])) {
                parent::processValue($definition, false);
            }

            return $value;
        }

        return parent::processValue($value, $isRoot);
    }
}
