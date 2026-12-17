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
        static $previous, $singleKey, $singleFrame, $frames;
        // A single string rule is captured before the only bag read.
        if (null !== $singleFrame && $previous === $this->regexps) {
            // Use the global PCRE handler resolved on the first match.
            $pattern = $singleFrame;
            $key = $singleKey;
            $subject = Request::class === $request::class && ParameterBag::class === $request->attributes::class
                ? $request->attributes->all()[$key] ?? null
                : $request->attributes->get($key);

            return \is_string($subject) && matchAttribute($pattern, $subject);
        }

        if (null === $previous || self::class !== $this::class
            || null === $hit = symfony_rust_matcher_cached($this->regexps, $previous, $frames, $request)
        ) {
            $hit = $this->prepare($request, $previous, $singleKey, $singleFrame, $frames);
        }
        if (\is_bool($hit)) {
            return $hit;
        }

        // A virtual getter can replace the bag or recursively enter another
        // matcher. Read it again for each key in this snapshot of the plan.
        foreach ($hit as $key => $pattern) {
            $subject = $request->attributes->get($key);
            if (!\is_string($subject) || !matchAttribute($pattern, $subject)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return bool|array<string|int, string> A result or the prepared patterns for virtual getters
     */
    private function prepare(Request $request, ?array &$previous, int|string|null &$singleKey, ?string &$singleFrame, ?array &$frames): bool|array
    {
        if (\extension_loaded('symfony_rust')) {
            static $pregMode;
            // Resolve preg_match at its first actual use. Subsequent string
            // rules can reuse their frames until the source array changes.
            if (true === $pregMode && self::class === $this::class && $this->regexps) {
                $direct = Request::class === $request::class && ParameterBag::class === $request->attributes::class;
                $frames = symfony_rust_matcher_prepare($this->regexps, $previous, $frames, $direct ? $request->attributes : null);
                $previous = null === $frames ? null : $this->regexps;
                $singleFrame = null;
                if (null !== $frames) {
                    if (1 === \count($frames)) {
                        $singleFrame = $frames[$singleKey = array_key_first($frames)];
                    }
                    if ($direct) {
                        return symfony_rust_matcher_attribute_map($frames, $request->attributes->all());
                    }

                    return $frames;
                }
            }

            static $patterns = [];
            $regexp = null;
            /** @var string|null $attribute */
            $attribute = null;
            $state = [$this->regexps, &$regexp, &$attribute];
            $calls = [
                'get' => static fn ($key) => $request->attributes->get($key),
                'cast' => static function () use (&$regexp) { return (string) $regexp; },
                'compare' => static function () use (&$regexp, &$attribute) { return preg_match('{'.$regexp.'}sD', $attribute); },
            ];
            try {
                return symfony_rust_matcher_attributes([&$calls, &$state, &$pregMode, &$patterns]);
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
