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

use function symfony_rust_container_available as available;

if (!trait_exists(ContainerAvailability::class, false)) {
    /** @internal */
    trait ContainerAvailability
    {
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
