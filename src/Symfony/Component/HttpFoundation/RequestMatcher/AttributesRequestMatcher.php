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

use Symfony\Component\HttpFoundation\ParameterBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestMatcherInterface;

use function preg_match as matchAttribute;
use function symfony_rust_matcher_compare as compareAttribute;
use function symfony_rust_matcher_run as matchRules;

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
        if (!\defined('SYMFONY_RUST_ABI_1')) {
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

        static $plan;
        if (null === $plan || null === $hit = matchRules($this->regexps, $plan, $request)) {
            $hit = $this->prepare($request, $plan);
        }
        if (\is_bool($hit)) {
            return $hit;
        }

        // A virtual getter can replace the bag or recursively enter another
        // matcher. Read it again for each key in this snapshot of the plan.
        foreach ($hit as $key => $pattern) {
            $subject = $request->attributes->get($key);
            if (!(compareAttribute($pattern, $subject) ?? matchAttribute($pattern, $subject))) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return bool|array<string|int, string> A result or the prepared patterns for virtual getters
     */
    private function prepare(Request $request, ?array &$plan): bool|array
    {
        static $builtin;
        // Publish immutable pairs only after preg_match has bound to
        // the global handler. A failed preparation retains no live rules.
        if (true === $builtin && self::class === $this::class && $this->regexps) {
            $direct = Request::class === $request::class && ParameterBag::class === $request->attributes::class;
            $next = symfony_rust_matcher_extend($this->regexps, $plan, $direct ? $request->attributes : null);
            if (null !== $next) {
                $plan = $next;
                $frames = $next[1];

                return $direct ? symfony_rust_matcher_attribute_map($frames, $request->attributes->all()) : $frames;
            }
        }

        foreach ($this->regexps as $key => $regexp) {
            $attribute = $request->attributes->get($key);
            if (!\is_string($attribute)) {
                return false;
            }
            $builtin ??= \defined('SYMFONY_RUST_ABI_1') && !\function_exists(__NAMESPACE__.'\\preg_match');
            // "s" and "D" make "." and "$" read newlines the same way as the router
            if (!preg_match('{'.$regexp.'}sD', $attribute)) {
                return false;
            }
        }

        return true;
    }
}
