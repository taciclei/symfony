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

if (!trait_exists(ParameterBagConstructor::class, false)) {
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
