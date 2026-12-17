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
 * Checks the Request attributes matches all regular expressions.
 *
 * @author Fabien Potencier <fabien@symfony.com>
 */
class AttributesRequestMatcher implements RequestMatcherInterface
{
    /**
     * @param array<string, string> $regexps
     */
    public function __construct(private array $regexps)
    {
    }

    public function matches(Request $request): bool
    {
        if (\extension_loaded('symfony_rust')) {
            static $pregMode;
            $regexp = $attribute = null;
            $state = [$this->regexps, &$regexp, &$attribute];
            $calls = [
                'get' => static fn ($key) => $request->attributes->get($key),
                'cast' => static function () use (&$regexp) { return (string) $regexp; },
                'compare' => static function () use (&$regexp, &$attribute) { return preg_match('{'.$regexp.'}sD', $attribute); },
            ];
            try {
                return symfony_rust_matcher_attributes([&$calls, &$state, &$pregMode]);
            } finally {
                $calls = [];
                $state = [];
                try {
                    unset($request);
                } finally {
                    try {
                        unset($regexp);
                    } finally {
                        unset($attribute);
                    }
                }
            }
        }

        foreach ($this->regexps as $key => $regexp) {
            $attribute = $request->attributes->get($key);
            if (!\is_string($attribute)) {
                return false;
            }
            // "s" and "D" make "." and "$" read newlines the same way as the router
            if (!preg_match('{'.$regexp.'}sD', $attribute)) {
                return false;
            }
        }

        return true;
    }
}
