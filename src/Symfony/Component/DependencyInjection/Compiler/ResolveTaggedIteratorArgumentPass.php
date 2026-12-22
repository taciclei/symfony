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

use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;

use function symfony_rust_tagged_iterator_walk as taggedIteratorWalk;

/**
 * Resolves all TaggedIteratorArgument arguments.
 *
 * @author Roland Franssen <franssen.roland@gmail.com>
 */
class ResolveTaggedIteratorArgumentPass extends AbstractRecursivePass
{
    use PriorityTaggedServiceTrait;

    protected bool $skipScalars = true;

    protected function processValue(mixed $value, bool $isRoot = false): mixed
    {
        if (!$value instanceof TaggedIteratorArgument) {
            if (!$isRoot || !\is_array($value)) {
                return parent::processValue($value, $isRoot);
            }

            static $enabled;
            if (!($enabled ??= \extension_loaded('symfony_rust') && \function_exists('symfony_rust_tagged_iterator_walk'))
                || self::class !== static::class || ContainerBuilder::class !== $this->container::class
                || null === $step = taggedIteratorWalk($value, 0)
            ) {
                return parent::processValue($value, $isRoot);
            }

            while (\is_array($step)) {
                $id = $step[1];
                if (isset($step[2])) {
                    // A custom hasTag() can observe the preceding service ID.
                    if (true !== $step[2]) {
                        $this->currentId = $step[2];
                    }
                    parent::processValue([$id => $value[$id]], true);
                } else {
                    $this->currentId = $id;
                    parent::processValue($value[$id], true);
                }
                if (!$step[0]) {
                    return $value;
                }

                // Resolving a tag may have changed the next definition.
                $step = taggedIteratorWalk($value, $step[0]);
            }
            if (true !== $step) {
                $this->currentId = $step;
            }

            return $value;
        }

        $exclude = $value->getExclude();
        if ($value->excludeSelf()) {
            $exclude[] = $this->currentId;
        }

        $value->setValues($this->findAndSortTaggedServices($value, $this->container, $exclude));

        return $value;
    }
}
