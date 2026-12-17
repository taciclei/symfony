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
 * Checks the HTTP scheme of a Request.
 *
 * @author Fabien Potencier <fabien@symfony.com>
 */
class SchemeRequestMatcher implements RequestMatcherInterface
{
    /**
     * @var string[]
     */
    private array $schemes;

    /**
     * @param string[]|string $schemes A scheme or a list of schemes
     *                                 Strings can contain a comma-delimited list of schemes
     */
    public function __construct(array|string $schemes)
    {
        $reduce = static fn (array $schemes, string $scheme) => array_merge($schemes, preg_split('/\s*,\s*/', $scheme));
        if (\extension_loaded('symfony_rust')) {
            static $native;
            $state = [$schemes, $reduce];
            try {
                $normalized = symfony_rust_matcher_list([&$state, &$native, 2]);
            } finally {
                $state = [];
            }
            if ($native) {
                $this->schemes = $normalized;

                return;
            }
        }

        $this->schemes = array_reduce(array_map('strtolower', (array) $schemes), $reduce(...), []);
    }

    public function matches(Request $request): bool
    {
        if (\extension_loaded('symfony_rust')) {
            $needle = $values = null;
            $state = [&$request, &$values, &$needle];
            $calls = [
                'nonempty' => fn () => $this->schemes,
                'values' => function () use (&$values) { $values = $this->schemes; },
                'compare' => static function () use (&$needle, &$values) { return \in_array($needle, $values, true); },
            ];
            try {
                return symfony_rust_matcher_member([&$calls, &$state, 1]);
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

        if (!$this->schemes) {
            return true;
        }

        return \in_array($request->getScheme(), $this->schemes, true);
    }
}
