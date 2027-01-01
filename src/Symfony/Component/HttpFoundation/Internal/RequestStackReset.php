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

if (!\defined('SYMFONY_RUST_ABI_1')) {
    require_once __DIR__.'/PhpMethods.php';
}

if ((\defined('SYMFONY_RUST_ABI_1') || \defined('SYMFONY_RUST_TRAITS_0')) && !trait_exists(RequestStackReset::class, false)) {
    /** @internal */
    trait RequestStackReset
    {
        public function resetRequestFormats(): void
        {
            if (\defined('SYMFONY_RUST_ABI_1') && \function_exists('symfony_rust_stack_reset') && resetStackFormats()) {
                return;
            }

            // The property belongs to Request even when the stack holds a subclass.
            static $formats;
            $formats ??= new \ReflectionProperty(Request::class, 'formats');
            $formats->setValue(null, null);
        }
    }
}
