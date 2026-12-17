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
        if (\extension_loaded('symfony_rust')) {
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
        if (\extension_loaded('symfony_rust')) {
            $values = null;
            /** @var string|null $header */
            $header = null;
            $state = [&$values, &$header];
            $calls = [
                'nonempty' => fn () => $this->headers,
                'source' => function () use (&$values) { $values = $this->headers; },
                'iterate' => static function () use (&$values) {
                    foreach ($values as $value) {
                        yield $value;
                    }
                },
                'has' => static function () use (&$request, &$header) { return $request->headers->has($header); },
            ];
            try {
                return symfony_rust_matcher_headers([&$calls, &$state]);
            } finally {
                $calls = [];
                $state = [];
                try {
                    unset($values);
                } finally {
                    try {
                        unset($request);
                    } finally {
                        unset($header);
                    }
                }
            }
        }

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
