<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpFoundation;

/**
 * ChainRequestMatcher verifies that all checks match against a Request instance.
 *
 * @author Fabien Potencier <fabien@symfony.com>
 */
class ChainRequestMatcher implements RequestMatcherInterface
{
    /**
     * @param iterable<RequestMatcherInterface> $matchers
     */
    public function __construct(private iterable $matchers)
    {
    }

    public function matches(Request $request): bool
    {
        if (\extension_loaded('symfony_rust')) {
            $values = null;
            /** @var RequestMatcherInterface|null $matcher */
            $matcher = null;
            $state = [&$values, &$matcher];
            $calls = [
                'source' => function () use (&$values) { $values = $this->matchers; },
                'iterate' => static function () use (&$values) {
                    foreach ($values as $value) {
                        yield $value;
                    }
                },
                'matches' => static function () use (&$request, &$matcher) { return $matcher->matches($request); },
            ];
            try {
                return symfony_rust_matcher_chain([&$calls, &$state]);
            } finally {
                $calls = [];
                $state = [];
                try {
                    unset($values);
                } finally {
                    try {
                        unset($request);
                    } finally {
                        unset($matcher);
                    }
                }
            }
        }

        foreach ($this->matchers as $matcher) {
            if (!$matcher->matches($request)) {
                return false;
            }
        }

        return true;
    }
}
