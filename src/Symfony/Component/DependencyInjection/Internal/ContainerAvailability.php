<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\DependencyInjection\Internal;

use Symfony\Component\DependencyInjection\Exception\ServiceCircularReferenceException;
use Symfony\Component\DependencyInjection\Exception\ServiceNotFoundException;
use Symfony\Component\DependencyInjection\Reference;

use function symfony_rust_container_available as available;

// The extension supplies this trait, except for the classes that OPcache preloads.
if (\defined('SYMFONY_RUST_ABI_1') && !trait_exists(ContainerAvailability::class, false)) {
    /** @internal */
    trait PreloadedContainerAvailability
    {
        /**
         * Gets a service.
         *
         * @psalm-overload (string $id): object
         *
         * @throws ServiceCircularReferenceException When a circular reference is detected
         * @throws ServiceNotFoundException          When the service is not defined
         *
         * @see Reference
         */
        public function get(string $id, int $invalidBehavior = self::EXCEPTION_ON_INVALID_REFERENCE): ?object
        {
            if (\defined('SYMFONY_RUST_ABI_1') && \function_exists('symfony_rust_container_lookup')) {
                $service = symfony_rust_container_lookup();
                if (\is_object($service)) {
                    return $service;
                }
                if (false !== $service) {
                    return ($this->factories[$service] ?? self::$make ??= self::make(...))($this, $service, $invalidBehavior);
                }
            }

            // Release temporary maps before invoking the factory in the original get() frame.
            return $this->getServiceEntry('services', $id)
                ?? $this->getServiceEntry('services', $id = $this->getServiceEntry('aliases', $id) ?? $id)
                ?? ('service_container' === $id ? $this : ($this->getServiceEntry('factories', $id) ?? self::$make ??= self::make(...))($this, $id, $invalidBehavior));
        }

        public function has(string $id): bool
        {
            return \defined('SYMFONY_RUST_ABI_1') ? available() : $this->hasServiceScoped($id);
        }

        /**
         * Returns true if the given service has actually been initialized.
         */
        public function initialized(string $id): bool
        {
            return \defined('SYMFONY_RUST_ABI_1') ? available() : $this->initializedServiceScoped($id);
        }
    }

    class_alias(__NAMESPACE__.'\PreloadedContainerAvailability', ContainerAvailability::class);
}

// Without the extension, these methods are called too often to look for it each time.
if (!trait_exists(ContainerAvailability::class, false)) {
    /** @internal */
    trait ContainerAvailability
    {
        /**
         * Gets a service.
         *
         * @psalm-overload (string $id): object
         *
         * @throws ServiceCircularReferenceException When a circular reference is detected
         * @throws ServiceNotFoundException          When the service is not defined
         *
         * @see Reference
         */
        public function get(string $id, int $invalidBehavior = self::EXCEPTION_ON_INVALID_REFERENCE): ?object
        {
            return $this->getServiceEntry('services', $id)
                ?? $this->getServiceEntry('services', $id = $this->getServiceEntry('aliases', $id) ?? $id)
                ?? ('service_container' === $id ? $this : ($this->getServiceEntry('factories', $id) ?? self::$make ??= self::make(...))($this, $id, $invalidBehavior));
        }

        public function has(string $id): bool
        {
            if (isset($this->aliases[$id])) {
                $id = $this->aliases[$id];
            }
            if (isset($this->services[$id])) {
                return true;
            }
            if ('service_container' === $id) {
                return true;
            }

            return isset($this->fileMap[$id]) || isset($this->methodMap[$id]);
        }

        /**
         * Returns true if the given service has actually been initialized.
         */
        public function initialized(string $id): bool
        {
            if (isset($this->aliases[$id])) {
                $id = $this->aliases[$id];
            }

            if ('service_container' === $id) {
                return false;
            }

            return isset($this->services[$id]);
        }
    }
}
