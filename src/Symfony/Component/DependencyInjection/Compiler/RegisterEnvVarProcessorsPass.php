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
use Symfony\Component\DependencyInjection\EnvVarProcessor;
use Symfony\Component\DependencyInjection\EnvVarProcessorInterface;
use Symfony\Component\DependencyInjection\Exception\InvalidArgumentException;
use Symfony\Component\DependencyInjection\ParameterBag\EnvPlaceholderParameterBag;
use Symfony\Component\DependencyInjection\Reference;

use function symfony_rust_processor_types as processorTypes;

/**
 * Creates the container.env_var_processors_locator service.
 *
 * @author Nicolas Grekas <p@tchwork.com>
 */
class RegisterEnvVarProcessorsPass implements CompilerPassInterface
{
    private const ALLOWED_TYPES = ['array', 'bool', 'float', 'int', 'string', \BackedEnum::class];

    public function process(ContainerBuilder $container): void
    {
        $bag = $container->getParameterBag();
        $services = $container->findTaggedServiceIds('container.env_var_processor');
        if (!$services && !$bag instanceof EnvPlaceholderParameterBag) {
            return;
        }

        static $enabled;
        $enabled ??= \extension_loaded('symfony_rust') && \function_exists('symfony_rust_processor_types');

        $types = [];
        $processors = [];
        foreach ($services as $id => $tags) {
            if (!$r = $container->getReflectionClass($class = $container->getDefinition($id)->getClass())) {
                throw new InvalidArgumentException(\sprintf('Class "%s" used for service "%s" cannot be found.', $class, $id));
            } elseif (!$r->isSubclassOf(EnvVarProcessorInterface::class)) {
                throw new InvalidArgumentException(\sprintf('Service "%s" must implement interface "%s".', $id, EnvVarProcessorInterface::class));
            }

            $provided = $class::getProvidedTypes();
            $batch = null;
            foreach ($provided as $prefix => $type) {
                $processors[$prefix] = new Reference($id);
                $types[$prefix] = $batch[$prefix] ?? self::validateProvidedTypes($type, $class);

                // Bind explode() in PHP after the first Reference has loaded.
                if (null === $batch && $enabled && 1 < \count($provided)) {
                    $batch = processorTypes($provided, self::ALLOWED_TYPES) ?? false;
                }
            }
            unset($provided);
        }
        unset($services);

        if ($bag instanceof EnvPlaceholderParameterBag) {
            $provided = EnvVarProcessor::getProvidedTypes();
            $native = $enabled;
            foreach ($provided as $prefix => $type) {
                if (isset($types[$prefix])) {
                    continue;
                }

                $types[$prefix] = self::validateProvidedTypes($type, EnvVarProcessor::class);
                if ($native) {
                    $native = false;
                    if (null !== $defaults = processorTypes($provided, self::ALLOWED_TYPES)) {
                        // Explicit processor prefixes take precedence over the defaults.
                        $types += $defaults;
                        break;
                    }
                }
            }
            unset($provided);
            $bag->setProvidedTypes($types);
        }

        if ($processors) {
            $container->setAlias('container.env_var_processors_locator', (string) ServiceLocatorTagPass::register($container, $processors))
                ->setPublic(true)
            ;
        }
    }

    private static function validateProvidedTypes(string $types, string $class): array
    {
        $types = explode('|', $types);

        foreach ($types as $type) {
            if (!\in_array($type, self::ALLOWED_TYPES, true)) {
                throw new InvalidArgumentException(\sprintf('Invalid type "%s" returned by "%s::getProvidedTypes()", expected one of "%s".', $type, $class, implode('", "', self::ALLOWED_TYPES)));
            }
        }

        return $types;
    }
}
