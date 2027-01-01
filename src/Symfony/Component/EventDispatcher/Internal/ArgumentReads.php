<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\EventDispatcher\Internal;

if (!\defined('SYMFONY_RUST_ABI_1')) {
    require_once __DIR__.'/PhpMethods.php';
}

if ((\defined('SYMFONY_RUST_ABI_1') || \defined('SYMFONY_RUST_TRAITS_0')) && !trait_exists(ArgumentReads::class, false)) {
    /** @internal */
    trait ArgumentReads
    {
        /**
         * Get argument by key.
         *
         * @throws \InvalidArgumentException if key is not found
         */
        public function getArgument(string $key): mixed
        {
            return $this->getArgumentScoped($key);
        }

        /**
         * Has argument.
         */
        public function hasArgument(string $key): bool
        {
            return $this->hasArgumentScoped($key);
        }
    }
}
