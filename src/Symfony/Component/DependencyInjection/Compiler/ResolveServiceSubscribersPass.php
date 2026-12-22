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

use Psr\Container\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Contracts\Service\ServiceProviderInterface;

use function symfony_rust_subscriber_plan as subscriberPlan;

/**
 * Compiler pass to inject their service locator to service subscribers.
 *
 * @author Nicolas Grekas <p@tchwork.com>
 */
class ResolveServiceSubscribersPass extends AbstractRecursivePass
{
    protected bool $skipScalars = true;

    private ?string $serviceLocator = null;

    protected function processValue(mixed $value, bool $isRoot = false): mixed
    {
        static $enabled;

        if ($isRoot && \is_array($value)
            && ($enabled ??= \extension_loaded('symfony_rust') && \function_exists('symfony_rust_subscriber_plan'))
            && self::class === static::class
            && null !== $last = subscriberPlan($value, null)
        ) {
            if (true !== $last) {
                $this->currentId = $last;
            }

            return $value;
        }

        if ($value instanceof Reference && $this->serviceLocator && \in_array((string) $value, [ContainerInterface::class, ServiceProviderInterface::class], true)) {
            return new Reference($this->serviceLocator);
        }

        if (!$value instanceof Definition) {
            return parent::processValue($value, $isRoot);
        }

        $serviceLocator = $this->serviceLocator;
        $this->serviceLocator = null;

        if ($value->hasTag('container.service_subscriber.locator')) {
            $this->serviceLocator = $value->getTag('container.service_subscriber.locator')[0]['id'];
            $value->clearTag('container.service_subscriber.locator');
        }

        try {
            if ($enabled && self::class === static::class && null !== $plan = subscriberPlan($value, $this->serviceLocator)) {
                if (true !== $plan) {
                    [$arguments, $properties, $methods] = $plan;
                    if ($arguments) {
                        $values = $value->getArguments();
                        foreach ($arguments as $key) {
                            $values[$key] = new Reference($this->serviceLocator);
                        }
                        $value->setArguments($values);
                    }
                    if ($properties) {
                        $values = $value->getProperties();
                        foreach ($properties as $key) {
                            $values[$key] = new Reference($this->serviceLocator);
                        }
                        $value->setProperties($values);
                    }
                    if ($methods) {
                        $values = $value->getMethodCalls();
                        foreach ($methods as $index => $keys) {
                            foreach ($keys as $key) {
                                $values[$index][1][$key] = new Reference($this->serviceLocator);
                            }
                        }
                        $value->setMethodCalls($values);
                    }
                }

                return $value;
            }

            return parent::processValue($value);
        } finally {
            $this->serviceLocator = $serviceLocator;
        }
    }
}
