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

if ((\defined('SYMFONY_RUST_ABI_1') || \defined('SYMFONY_RUST_TRAITS_0')) && !trait_exists(HeaderBagConstructor::class, false)) {
    /** @internal */
    trait HeaderBagConstructor
    {
        public function __construct(array $headers = [])
        {
            if (!$headers) {
                return;
            }

            if (\defined('SYMFONY_RUST_ABI_1')) {
                $normalized = self::class === $this::class && isset($this->headers) && !$this->headers
                    ? symfony_rust_header_initial($this, $headers)
                    : null;
                if (null !== $normalized && !isset($normalized['cache-control'])) {
                    $this->headers = $normalized;

                    return;
                }

                $this->initializeHeadersScoped($headers, $normalized);

                return;
            }

            foreach ($headers as $key => $values) {
                $this->set($key, $values);
            }
        }
    }
}
