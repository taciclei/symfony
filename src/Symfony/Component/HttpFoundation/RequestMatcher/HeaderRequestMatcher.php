<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpFoundation\RequestMatcher;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestMatcherInterface;

/**
 * Checks the presence of HTTP headers in a Request.
 *
 * @author Alexandre Daubois <alex.daubois@gmail.com>
 */
class HeaderRequestMatcher implements RequestMatcherInterface
{
    /**
     * @var string[]
     */
    private array $headers;

    /**
     * @param string[]|string $headers A header or a list of headers
     *                                 Strings can contain a comma-delimited list of headers
     */
    public function __construct(array|string $headers)
    {
        $reduce = static fn (array $headers, string $header) => array_merge($headers, preg_split('/\s*,\s*/', $header));
        if (\defined('SYMFONY_RUST_ABI_1')) {
            static $native;
            $state = [$headers, $reduce];
            try {
                $normalized = symfony_rust_matcher_list([&$state, &$native, 0]);
            } finally {
                $state = [];
            }
            if ($native) {
                $this->headers = $normalized;

                return;
            }
        }

        $this->headers = array_reduce((array) $headers, $reduce(...), []);
    }

    public function matches(Request $request): bool
    {
        if (!$this->headers) {
            return true;
        }

        foreach ($this->headers as $header) {
            if (!$request->headers->has($header)) {
                return false;
            }
        }

        return true;
    }
}
