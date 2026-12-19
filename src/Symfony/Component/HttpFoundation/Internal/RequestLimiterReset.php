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

use Symfony\Component\HttpFoundation\Request;

use function symfony_rust_limiter_reset as resetLimiters;

if (!trait_exists(RequestLimiterReset::class, false)) {
    /** @internal */
    trait RequestLimiterReset
    {
        public function reset(Request $request): void
        {
            // Preloaded classes and late module loads use the PHP trait.
            if (\extension_loaded('symfony_rust')) {
                static $fallback = self::resetSourceScoped(...);
                resetLimiters($this->getLimiters($request), $fallback);

                return;
            }

            foreach ($this->getLimiters($request) as $limiter) {
                $limiter->reset();
            }
        }
    }
}
