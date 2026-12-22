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
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;
use Symfony\Component\DependencyInjection\Exception\ServiceNotFoundException;
use Symfony\Component\DependencyInjection\Reference;

use function symfony_rust_alias_order as aliasOrder;
use function symfony_rust_alias_replacement as aliasReplacement;

/**
 * Replaces aliases with actual service definitions, effectively removing these
 * aliases.
 *
 * @author Johannes M. Schmitt <schmittjoh@gmail.com>
 */
class ReplaceAliasByActualDefinitionPass extends AbstractRecursivePass
{
    protected bool $skipScalars = true;

    private array $replacements;

    /**
     * Process the Container to replace aliases with service definitions.
     *
     * @throws InvalidArgumentException if the service definition does not exist
     */
    public function process(ContainerBuilder $container): void
    {
        // First collect all alias targets that need to be replaced
        $seenAliasTargets = [];
        $replacements = [];

        // Sort aliases so non-deprecated ones come first. This ensures that when
        // multiple aliases point to the same private definition, non-deprecated
        // aliases get priority for renaming. Otherwise, the definition might be
        // renamed to a deprecated alias ID, causing the original service ID to
        // become an alias to the deprecated one (inverting the alias chain).
        $aliases = $container->getAliases();
        static $enabled, $sortBound = false;
        if ($aliases && ($enabled ??= \extension_loaded('symfony_rust') && \function_exists('symfony_rust_alias_order'))
            && null !== $ordered = aliasOrder($aliases)
        ) {
            $aliases = [];
        }
        // Bind the original namespaced call on first use. A custom sorter
        // or an alias with an overridden getter receives the complete list.
        if (!$sortBound || !isset($ordered)) {
            uasort($aliases, static fn ($a, $b) => $a->isDeprecated() <=> $b->isDeprecated());
            $sortBound = true;
        }
        $aliases = $ordered ?? $aliases;

        foreach ($aliases as $definitionId => $target) {
            $targetId = (string) $target;
            // Special case: leave this target alone
            if ('service_container' === $targetId) {
                continue;
            }
            // Check if target needs to be replaced
            if (isset($replacements[$targetId])) {
                $container->setAlias($definitionId, $replacements[$targetId])->setPublic($target->isPublic());

                if ($target->isDeprecated()) {
                    $container->getAlias($definitionId)->setDeprecated(...array_values($target->getDeprecation('%alias_id%')));
                }
            }
            // No need to process the same target twice
            if (isset($seenAliasTargets[$targetId])) {
                continue;
            }
            // Process new target
            $seenAliasTargets[$targetId] = true;
            try {
                $definition = $container->getDefinition($targetId);
            } catch (ServiceNotFoundException $e) {
                if ('' !== $e->getId() && '@' === $e->getId()[0]) {
                    throw new ServiceNotFoundException($e->getId(), $e->getSourceId(), null, [substr($e->getId(), 1)]);
                }

                throw $e;
            }
            if ($definition->isPublic()) {
                continue;
            }
            // Remove private definition and schedule for replacement
            $definition->setPublic($target->isPublic());
            $container->setDefinition($definitionId, $definition);
            $container->removeDefinition($targetId);
            $replacements[$targetId] = $definitionId;

            if ($target->isPublic() && $target->isDeprecated()) {
                $definition->addTag('container.private', $target->getDeprecation('%service_id%'));
            }
        }
        $this->replacements = $replacements;

        parent::process($container);
        $this->replacements = [];
    }

    protected function processValue(mixed $value, bool $isRoot = false): mixed
    {
        static $enabled;
        if (($enabled ??= \extension_loaded('symfony_rust') && \function_exists('symfony_rust_alias_replacement'))
            && self::class === static::class
        ) {
            if ($value instanceof Definition || ($isRoot && !$this->replacements && \is_array($value))) {
                if (null !== $last = aliasReplacement($value, $this->replacements, null)) {
                    if (true !== $last) {
                        $this->currentId = $last;
                    }

                    return $value;
                }
            } elseif (!$isRoot && $this->replacements && \is_array($value) && $value) {
                // Keep the same input snapshot as the original foreach.
                $source = $value;
                $offset = 0;
                do {
                    $step = aliasReplacement($source, $this->replacements, $offset);
                    if (true === $step) {
                        return $value;
                    }
                    if (null === $step) {
                        if (!$offset) {
                            return parent::processValue($value, $isRoot);
                        }

                        // A callback or nested argument needs PHP. Earlier
                        // entries have already been replaced and logged.
                        foreach ($source as $key => $item) {
                            if (0 < $offset-- || !$item || \is_scalar($item)) {
                                continue;
                            }
                            if ($item !== $processed = $this->processValue($item)) {
                                $value[$key] = $processed;
                            }
                        }

                        return $value;
                    }
                    [$offset, $key, $referenceId, $newId, $behavior] = $step;
                    $replacement = new Reference($newId, $behavior);
                    $this->container->log($this, \sprintf('Changed reference of service "%s" previously pointing to "%s" to "%s".', $this->currentId, $referenceId, $newId));
                    $value[$key] = $replacement;
                } while ($offset);

                return $value;
            }
        }

        if ($value instanceof Reference && isset($this->replacements[$referenceId = (string) $value])) {
            // Perform the replacement
            $newId = $this->replacements[$referenceId];
            $value = new Reference($newId, $value->getInvalidBehavior());
            $this->container->log($this, \sprintf('Changed reference of service "%s" previously pointing to "%s" to "%s".', $this->currentId, $referenceId, $newId));
        }

        return parent::processValue($value, $isRoot);
    }
}
