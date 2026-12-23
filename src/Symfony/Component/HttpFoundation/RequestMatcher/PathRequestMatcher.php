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

use function preg_match as matchGlobalPattern;
use function symfony_rust_matcher_path as matchPath;

/**
 * Checks the Request URL path info matches a regular expression.
 *
 * @author Fabien Potencier <fabien@symfony.com>
 */
class PathRequestMatcher implements RequestMatcherInterface
{
    public function __construct(private string $regexp)
    {
    }

    public function matches(Request $request): bool
    {
        // PHP resolves preg_match before reading the pattern and rawurldecode
        // afterwards. A lazy matcher can declare a function between the two.
        static $native = \defined('SYMFONY_RUST_ABI_1')
            && \function_exists('symfony_rust_matcher_path')
            && \function_exists('preg_match')
            && !\function_exists(__NAMESPACE__.'\\preg_match');
        if (!$native) {
            return preg_match('{'.$this->regexp.'}sD', rawurldecode($request->getPathInfo()));
        }

        $source = $this->regexp;
        static $decode = \function_exists('rawurldecode') && !\function_exists(__NAMESPACE__.'\\rawurldecode');
        if (!$decode) {
            return (bool) matchGlobalPattern('{'.$source.'}sD', rawurldecode($request->getPathInfo()));
        }

        $result = matchPath($source, $request->getPathInfo());
        if (\is_bool($result)) {
            return $result;
        }

        // Rust returns the decoded bytes when PHP must compile a pattern.
        return (bool) matchGlobalPattern('{'.$source.'}sD', $result);
    }
}
