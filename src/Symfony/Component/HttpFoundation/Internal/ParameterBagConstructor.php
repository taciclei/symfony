<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpFoundation\Internal;

if (!\defined('SYMFONY_RUST_ABI_1')) {
    require_once __DIR__.'/PhpMethods.php';
}

if ((\defined('SYMFONY_RUST_ABI_1') || \defined('SYMFONY_RUST_TRAITS_0')) && !trait_exists(ParameterBagConstructor::class, false)) {
    /** @internal */
    trait ParameterBagConstructor
    {
        /**
         * @param array<mixed> $parameters
         */
        public function __construct(
            protected array $parameters = [],
        ) {
        }
    }
}
