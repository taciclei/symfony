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
 * Checks the presence of HTTP query parameters of a Request.
 *
 * @author Alexandre Daubois <alex.daubois@gmail.com>
 */
class QueryParameterRequestMatcher implements RequestMatcherInterface
{
    /**
     * @var string[]
     */
    private array $parameters;

    /**
     * @param string[]|string $parameters A parameter or a list of parameters
     *                                    Strings can contain a comma-delimited list of query parameters
     */
    public function __construct(array|string $parameters)
    {
        $reduce = static fn (array $parameters, string $parameter) => array_merge($parameters, preg_split('/\s*,\s*/', $parameter));
        if (\extension_loaded('symfony_rust')) {
            static $native;
            $state = [$parameters, $reduce];
            try {
                $normalized = symfony_rust_matcher_list([&$state, &$native, 0]);
            } finally {
                $state = [];
            }
            if ($native) {
                $this->parameters = $normalized;

                return;
            }
        }

        $this->parameters = array_reduce((array) $parameters, $reduce(...), []);
    }

    public function matches(Request $request): bool
    {
        if (\extension_loaded('symfony_rust')) {
            static $diffMode;
            $parameters = $keys = null;
            $state = [&$parameters, &$keys];
            $calls = [
                'nonempty' => fn () => $this->parameters,
                'parameters' => function () use (&$parameters) { $parameters = $this->parameters; },
                'keys' => static function () use (&$request, &$keys) { $keys = $request->query->keys(); },
                'compare_global' => static function () use (&$parameters, &$keys) { return !('array_diff')($parameters, $keys); },
                'compare' => function () use (&$request) { return !array_diff($this->parameters, $request->query->keys()); },
            ];
            try {
                return symfony_rust_matcher_query([&$calls, &$state, &$diffMode]);
            } finally {
                $calls = [];
                $state = [];
                try {
                    unset($parameters);
                } finally {
                    try {
                        unset($keys);
                    } finally {
                        unset($request);
                    }
                }
            }
        }

        if (!$this->parameters) {
            return true;
        }

        return !array_diff($this->parameters, $request->query->keys());
    }
}
