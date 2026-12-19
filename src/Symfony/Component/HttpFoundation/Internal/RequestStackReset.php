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

use function symfony_rust_stack_reset as resetStackFormats;

if (!trait_exists(RequestStackReset::class, false)) {
    /** @internal */
    trait RequestStackReset
    {
        public function resetRequestFormats(): void
        {
            if (\extension_loaded('symfony_rust') && \function_exists('symfony_rust_stack_reset') && resetStackFormats()) {
                return;
            }

            // The property belongs to Request even when the stack holds a subclass.
            static $formats;
            $formats ??= new \ReflectionProperty(Request::class, 'formats');
            $formats->setValue(null, null);
        }
    }
}
