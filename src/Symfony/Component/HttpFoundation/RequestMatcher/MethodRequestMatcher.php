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
 * Checks the HTTP method of a Request.
 *
 * @author Fabien Potencier <fabien@symfony.com>
 */
class MethodRequestMatcher implements RequestMatcherInterface
{
    /**
     * @var string[]
     */
    private array $methods = [];

    /**
     * @param string[]|string $methods An HTTP method or an array of HTTP methods
     *                                 Strings can contain a comma-delimited list of methods
     */
    public function __construct(array|string $methods)
    {
        $reduce = static fn (array $methods, string $method) => array_merge($methods, preg_split('/\s*,\s*/', $method));
        if (\extension_loaded('symfony_rust')) {
            static $native;
            $state = [$methods, $reduce];
            try {
                $normalized = symfony_rust_matcher_list([&$state, &$native, 1]);
            } finally {
                $state = [];
            }
            if ($native) {
                $this->methods = $normalized;
                unset($normalized);
                $read = self::class === $this::class ? $this->methods : fn () => $this->methods;
                try {
                    $append = symfony_rust_matcher_head([&$read]);
                } finally {
                    $read = null;
                }
                if ($append) {
                    $this->methods[] = 'HEAD';
                }

                return;
            }
        }

        $this->methods = array_reduce(array_map('strtoupper', (array) $methods), $reduce(...), []);

        // HEAD requests are served by the GET handler, as the router does
        if (\in_array('GET', $this->methods, true) && !\in_array('HEAD', $this->methods, true)) {
            $this->methods[] = 'HEAD';
        }
    }

    public function matches(Request $request): bool
    {
        if (\extension_loaded('symfony_rust')) {
            $needle = $values = null;
            $state = [&$request, &$values, &$needle];
            $calls = [
                'nonempty' => fn () => $this->methods,
                'values' => function () use (&$values) { $values = $this->methods; },
                'compare' => static function () use (&$needle, &$values) { return \in_array($needle, $values, true); },
            ];
            try {
                return symfony_rust_matcher_member([&$calls, &$state, 0]);
            } finally {
                $calls = [];
                $state = [];
                try {
                    unset($needle);
                } finally {
                    try {
                        unset($values);
                    } finally {
                        unset($request);
                    }
                }
            }
        }

        if (!$this->methods) {
            return true;
        }

        return \in_array($request->getMethod(), $this->methods, true);
    }
}
