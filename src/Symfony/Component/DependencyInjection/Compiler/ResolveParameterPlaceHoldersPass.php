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
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\ParameterNotFoundException;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;

use function symfony_rust_parameter_walk as parameterWalk;

/**
 * Resolves all parameter placeholders "%somevalue%" to their real values.
 *
 * @author Johannes M. Schmitt <schmittjoh@gmail.com>
 */
class ResolveParameterPlaceHoldersPass extends AbstractRecursivePass
{
    protected bool $skipScalars = false;

    private ParameterBagInterface $bag;

    public function __construct(
        private bool $resolveArrays = true,
        private bool $throwOnResolveException = true,
    ) {
    }

    /**
     * @throws ParameterNotFoundException
     */
    public function process(ContainerBuilder $container): void
    {
        $this->bag = $container->getParameterBag();

        try {
            parent::process($container);

            $aliases = [];
            foreach ($container->getAliases() as $name => $target) {
                $this->currentId = $name;
                $aliases[$this->bag->resolveValue($name)] = $target;
            }
            $container->setAliases($aliases);
        } catch (ParameterNotFoundException $e) {
            $e->setSourceId($this->currentId);

            throw $e;
        }

        $this->bag->resolve();
        unset($this->bag);
    }

    protected function processValue(mixed $value, bool $isRoot = false): mixed
    {
        if (\is_string($value)) {
            try {
                $v = $this->bag->resolveValue($value);
            } catch (ParameterNotFoundException $e) {
                if ($this->throwOnResolveException) {
                    throw $e;
                }

                $v = null;
                $this->container->getDefinition($this->currentId)->addError($e->getMessage());
            }

            return $this->resolveArrays || !$v || !\is_array($v) ? $v : $value;
        }
        if ($value instanceof Definition) {
            $value->setBindings($this->processValue($value->getBindings()));
            $changes = $value->getChanges();
            if (isset($changes['class'])) {
                $value->setClass($this->bag->resolveValue($value->getClass()));
            }
            if (isset($changes['file'])) {
                $value->setFile($this->bag->resolveValue($value->getFile()));
            }
            $tags = $value->getTags();
            if (isset($tags['proxy'])) {
                $tags['proxy'] = $this->bag->resolveValue($tags['proxy']);
                $value->setTags($tags);
            }
        }

        static $enabled;
        static $combined = false;
        if (\is_array($value) && $value && ($isRoot || $combined)
            && ($enabled ??= \extension_loaded('symfony_rust') && \function_exists('symfony_rust_parameter_walk'))
            && self::class === static::class && ContainerBuilder::class === $this->container::class
            && null !== $result = parameterWalk($value, $this->bag, $isRoot && $combined ? 0 : $isRoot)
        ) {
            if (!$isRoot) {
                return $result;
            }
            while (\is_array($result)) {
                $id = $result[1];
                if (isset($result[2])) {
                    if (true !== $result[2]) {
                        $this->currentId = $result[2];
                    }
                    parent::processValue([$id => $value[$id]], true);
                } else {
                    $this->currentId = $id;
                    $this->processValue($value[$id], true);
                }
                // A getter may have changed a later definition or the bag.
                $result = $result[0] ? parameterWalk($value, $this->bag ?? null, $result[0]) : true;
            }
            if (true !== $result) {
                $this->currentId = $result;
            }
        } else {
            $value = parent::processValue($value, $isRoot);
        }

        // Bind both namespace calls in PHP before accepting a native array.
        if ($value && \is_array($value)) {
            $value = array_combine($this->bag->resolveValue(array_keys($value)), $value);
            $combined = true;
        }

        return $value;
    }
}
