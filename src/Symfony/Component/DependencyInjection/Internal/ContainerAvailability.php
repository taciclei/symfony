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
use function symfony_rust_container_service as service;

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
            if (!\extension_loaded('symfony_rust')) {
                return $this->getServiceScoped($id, $invalidBehavior);
            }

            $service = service();

            return \is_string($service) ? (self::$make ??= self::make(...))($this, $service, $invalidBehavior) : $service;
        }

        public function has(string $id): bool
        {
            return \extension_loaded('symfony_rust') ? available() : $this->hasServiceScoped($id);
        }

        /**
         * Returns true if the given service has actually been initialized.
         */
        public function initialized(string $id): bool
        {
            return \extension_loaded('symfony_rust') ? available() : $this->initializedServiceScoped($id);
        }
    }
}
