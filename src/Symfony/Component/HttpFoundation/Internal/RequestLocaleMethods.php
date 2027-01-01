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

use function symfony_rust_locale_write as writeLocale;
use function symfony_rust_locale_write_default as writeDefaultLocale;

if (!\defined('SYMFONY_RUST_ABI_1')) {
    require_once __DIR__.'/PhpMethods.php';
}

// Preloading and temporary modules use the PHP adapters. A loader can
// include the file again after the extension has registered the trait.
// The adapters read $locale from the active setter after PHP type checks.
if ((\defined('SYMFONY_RUST_ABI_1') || \defined('SYMFONY_RUST_TRAITS_0')) && !trait_exists(RequestLocaleMethods::class, false)) {
    /** @internal */
    trait RequestLocaleMethods
    {
        /**
         * Sets the default locale.
         */
        public function setDefaultLocale(string $locale): void
        {
            if (\defined('SYMFONY_RUST_ABI_1')) {
                writeDefaultLocale();

                return;
            }

            $this->writeDefaultLocaleScoped($locale);
        }

        /**
         * Sets the locale.
         */
        public function setLocale(string $locale): void
        {
            if (\defined('SYMFONY_RUST_ABI_1')) {
                writeLocale();

                return;
            }

            $this->writeLocaleScoped($locale);
        }
    }
}
