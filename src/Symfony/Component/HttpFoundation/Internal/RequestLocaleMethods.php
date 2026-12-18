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

use function symfony_rust_locale_default as writeDefaultLocale;

// Preloading and temporary modules use the PHP adapters. A loader can
// include the file again after the extension has registered the trait.
if (!trait_exists(RequestLocaleMethods::class, false)) {
    /** @internal */
    trait RequestLocaleMethods
    {
        /**
         * Sets the default locale.
         */
        public function setDefaultLocale(string $locale): void
        {
            if (\extension_loaded('symfony_rust')) {
                if (null === $apply = writeDefaultLocale($this, $locale)) {
                    $this->writeDefaultLocaleScoped($locale);
                } elseif ($apply) {
                    $this->setPhpDefaultLocale($locale);
                }

                return;
            }

            $this->defaultLocale = $locale;

            if (null === $this->locale) {
                $this->setPhpDefaultLocale($locale);
            }
        }

        /**
         * Sets the locale.
         */
        public function setLocale(string $locale): void
        {
            $this->writeLocaleScoped($locale);
        }
    }
}
