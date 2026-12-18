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

use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\ExpressionLanguage\ExpressionLanguage;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestMatcherInterface;

use function symfony_rust_matcher_decode as decodePath;
use function symfony_rust_matcher_values as matcherValues;

/**
 * ExpressionRequestMatcher uses an expression to match a Request.
 *
 * @author Fabien Potencier <fabien@symfony.com>
 */
class ExpressionRequestMatcher implements RequestMatcherInterface
{
    public function __construct(
        private ExpressionLanguage $language,
        private Expression|string $expression,
    ) {
    }

    public function matches(Request $request): bool
    {
        if (\extension_loaded('symfony_rust')) {
            static $classes = [], $last;
            if ($request::class === $last || ($classes[$request::class] ?? false)) {
                return $this->language->evaluate($this->expression, matcherValues(
                    $request,
                    $request->getMethod(),
                    decodePath($request->getPathInfo()),
                    $request->getHost(),
                    $request->getClientIp(),
                    $request->attributes->all(),
                ));
            }

            // Only the reader and empty fields are shared. Each invocation
            // snapshots the current getters, including reference returns.
            static $plan = [
                static fn (Request $request) => [
                    $request->getMethod(),
                    rawurldecode($request->getPathInfo()),
                    $request->getHost(),
                    $request->getClientIp(),
                    $request->attributes->all(),
                ],
                symfony_rust_matcher_context_shape(),
            ];

            $language = $this->language;
            $expression = $this->expression;
            $values = symfony_rust_matcher_context($plan, $request);
            if (!isset($classes[$request::class])) {
                $classes = symfony_rust_matcher_reader_modes($classes, $request);
                $last = ($classes[$request::class] ?? false) ? $request::class : null;
            }

            return $language->evaluate($expression, $values);
        }

        return $this->language->evaluate($this->expression, [
            'request' => $request,
            'method' => $request->getMethod(),
            'path' => rawurldecode($request->getPathInfo()),
            'host' => $request->getHost(),
            'ip' => $request->getClientIp(),
            'attributes' => $request->attributes->all(),
        ]);
    }
}
