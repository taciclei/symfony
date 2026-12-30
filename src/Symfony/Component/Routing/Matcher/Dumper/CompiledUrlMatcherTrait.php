<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Routing\Matcher\Dumper;

use Symfony\Component\Routing\Exception\MethodNotAllowedException;
use Symfony\Component\Routing\Exception\NoConfigurationException;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Component\Routing\Matcher\CompiledUrlMatcher;
use Symfony\Component\Routing\Matcher\RedirectableUrlMatcherInterface;
use Symfony\Component\Routing\RequestContext;

use function symfony_rust_route_defaults as mergeCaptures;
use function symfony_rust_route_dynamic_selection as selectDynamicRoute;
use function symfony_rust_route_host_builtin as usesBuiltinHostMatch;
use function symfony_rust_route_host_selection as selectHostRoute;
use function symfony_rust_route_match as matchRoute;
use function symfony_rust_route_path_selection as selectPathRoute;
use function symfony_rust_route_static_selection as selectStaticRoute;

/**
 * @author Nicolas Grekas <p@tchwork.com>
 *
 * @internal
 *
 * @property RequestContext $context
 */
trait CompiledUrlMatcherTrait
{
    private bool $matchHost = false;
    private array $staticRoutes = [];
    private array $regexpList = [];
    private array $dynamicRoutes = [];
    private ?\Closure $checkCondition;

    public function match(string $pathinfo): array
    {
        // Rust returns null, before any effect, when PHP has to match the path.
        if (!isset($this->checkCondition) && \defined('SYMFONY_RUST_ABI_1') && \function_exists('symfony_rust_route_match') && null !== $ret = matchRoute($this, $pathinfo)) {
            if (isset($ret['_route'])) {
                return $ret;
            }
            if (\is_string($ret)) {
                throw new ResourceNotFoundException(\sprintf('No routes found for "%s".', $ret));
            }
            if (!$ret) {
                throw new NoConfigurationException();
            }
            if (!\is_array($ret[1] ?? null)) {
                throw new MethodNotAllowedException($ret);
            }

            return $this->redirectMatch(...$ret);
        }

        $allow = $allowSchemes = $trailingSlashSchemes = [];
        if ($ret = $this->doMatch($pathinfo, $allow, $allowSchemes, $trailingSlashSchemes)) {
            return $ret;
        }
        if ($allow) {
            throw new MethodNotAllowedException(array_keys($allow));
        }
        if (!$this instanceof RedirectableUrlMatcherInterface) {
            throw new ResourceNotFoundException(\sprintf('No routes found for "%s".', $pathinfo));
        }
        if (!\in_array($this->context->getMethod(), ['HEAD', 'GET'], true)) {
            // no-op
        } elseif ($allowSchemes) {
            redirect_scheme:
            $scheme = $this->context->getScheme();
            $this->context->setScheme(key($allowSchemes));
            try {
                if ($ret = $this->doMatch($pathinfo)) {
                    // a leading "//" or "/\", even with tabs or newlines in between, would make the redirection point to another host
                    return ['_scheme_redirect' => true] + $this->redirect(preg_replace(['#^/[\t\n\r]*+\K/#', '#^/[\t\n\r]*+\K\\\\#'], ['%2F', '%5C'], $pathinfo), $ret['_route'], $this->context->getScheme()) + $ret;
                }
            } finally {
                $this->context->setScheme($scheme);
            }
        } elseif ('' !== $trimmedPathinfo = rtrim($pathinfo, '/')) {
            $fallbackSchemes = $trailingSlashSchemes;
            $fallbackPathinfo = $pathinfo;
            $pathinfo = $trimmedPathinfo === $pathinfo ? $pathinfo.'/' : $trimmedPathinfo;
            if ($ret = $this->doMatch($pathinfo, $allow, $allowSchemes, $trailingSlashSchemes)) {
                return $this->redirect(preg_replace(['#^/[\t\n\r]*+\K/#', '#^/[\t\n\r]*+\K\\\\#'], ['%2F', '%5C'], $pathinfo), $ret['_route']) + $ret;
            }
            if ($allowSchemes = $allowSchemes ?: $trailingSlashSchemes) {
                goto redirect_scheme;
            }
            if ($allowSchemes = $fallbackSchemes) {
                $pathinfo = $fallbackPathinfo;
                goto redirect_scheme;
            }
        }

        throw new ResourceNotFoundException(\sprintf('No routes found for "%s".', $pathinfo));
    }

    /**
     * Redirects to the path or to the scheme of a route that Rust found.
     */
    private function redirectMatch(string $pathinfo, array $ret, ?string $redirectScheme): array
    {
        \assert($this instanceof RedirectableUrlMatcherInterface);
        $path = preg_replace(['#^/[\t\n\r]*+\K/#', '#^/[\t\n\r]*+\K\\\\#'], ['%2F', '%5C'], $pathinfo);
        if (null === $redirectScheme) {
            return $this->redirect($path, $ret['_route']) + $ret;
        }

        $scheme = $this->context->getScheme();
        $this->context->setScheme($redirectScheme);
        try {
            return ['_scheme_redirect' => true] + $this->redirect($path, $ret['_route'], $this->context->getScheme()) + $ret;
        } finally {
            $this->context->setScheme($scheme);
        }
    }

    private function doMatch(string $pathinfo, array &$allow = [], array &$allowSchemes = [], array &$trailingSlashSchemes = []): array
    {
        $allow = $allowSchemes = $trailingSlashSchemes = [];
        if (str_contains($pathinfo, '%')) {
            $pathinfo = rawurldecode($pathinfo);
        }

        $pathinfo = '' === $pathinfo ? '/' : $pathinfo;

        // browsers resolve "." and ".." segments before sending a request, and URLs that contain them cannot be generated
        if (str_contains($pathinfo, '/.') && preg_match('#/\.\.?(?:/|$)#D', $pathinfo)) {
            return [];
        }

        $trimmedPathinfo = $pathinfo;
        if ('/' === $pathinfo[-1] && '' === ($trimmedPathinfo = rtrim($pathinfo, '/'))) {
            $trimmedPathinfo = '/';
        }

        $context = $this->context;
        $requestMethod = $context->getMethod();

        if ($this->matchHost) {
            $host = strtolower($context->getHost());
        }

        if ($candidates = $this->staticRoutes[$trimmedPathinfo] ?? null) {
            if ($rust = \defined('SYMFONY_RUST_ABI_1')) {
                static $nativeCaptures;
            }
            if ($rust && $trimmedPathinfo === $pathinfo) {
                if (!$this->matchHost) {
                    $selection = selectPathRoute($candidates, $requestMethod, $context);
                } elseif ($nativeCaptures && CompiledUrlMatcher::class === static::class) {
                    $selection = selectHostRoute($candidates, $host, $requestMethod, $context);
                } else {
                    $selection = selectStaticRoute($candidates, $host, $requestMethod, $context);
                }
                if (\is_array($selection)) {
                    return $selection;
                }
                if (null !== $selection) {
                    // Resume at the first candidate that still needs a PHP check.
                    $candidates = \array_slice($candidates, $selection);
                }
            }

            $canonicalMethod = 'HEAD' === $requestMethod ? 'GET' : $requestMethod;
            foreach ($candidates as [$ret, $requiredHost, $requiredMethods, $requiredSchemes, $hasTrailingSlash, , $condition]) {
                if ($trimmedPathinfo !== $pathinfo && str_ends_with($pathinfo, '//')) {
                    break;
                }

                if ($requiredHost) {
                    if ('{' !== $requiredHost[0] ? $requiredHost !== $host : !preg_match($requiredHost, $host, $hostMatches)) {
                        continue;
                    }
                    if ('{' === $requiredHost[0] && $hostMatches) {
                        // The standard merger already starts with the route defaults.
                        // Custom mergers receive the full PHP capture array.
                        if ($rust && $nativeCaptures && CompiledUrlMatcher::class === static::class && !isset($hostMatches['_route']) && \is_array($ret) && isset($ret['_route']) && null !== $merged = mergeCaptures($hostMatches, $ret)) {
                            $ret = $merged;
                            unset($merged);
                        } else {
                            if ($rust) {
                                $nativeCaptures ??= usesBuiltinHostMatch();
                            }
                            $hostMatches['_route'] = $ret['_route'];
                            $ret = $this->mergeDefaults($hostMatches, $ret);
                        }
                    }
                }

                if ($condition && !($this->checkCondition)($condition, $context, 0 < $condition ? $request ??= $this->request ?: $this->createRequest($pathinfo) : null, $ret)) {
                    continue;
                }

                if ('/' !== $pathinfo && $hasTrailingSlash === ($trimmedPathinfo === $pathinfo)) {
                    if ('GET' === $canonicalMethod && $this instanceof RedirectableUrlMatcherInterface && (!$requiredMethods || isset($requiredMethods['GET']))) {
                        $trailingSlashSchemes = $allowSchemes;

                        return $allow = $allowSchemes = [];
                    }
                    continue;
                }

                $hasRequiredScheme = !$requiredSchemes || isset($requiredSchemes[$context->getScheme()]);
                if ($hasRequiredScheme && $requiredMethods && !isset($requiredMethods[$canonicalMethod]) && !isset($requiredMethods[$requestMethod])) {
                    $allow += $requiredMethods;
                    continue;
                }

                if (!$hasRequiredScheme) {
                    $allowSchemes += $requiredSchemes;
                    continue;
                }

                return $ret;
            }
            unset($candidates);
        }

        $matchedPathinfo = $this->matchHost ? $host.'.'.$pathinfo : $pathinfo;

        foreach ($this->regexpList as $offset => $regex) {
            while (preg_match($regex, $matchedPathinfo, $matches)) {
                $m = (int) $matches['MARK'];
                if ($trimmedPathinfo === $pathinfo && \defined('SYMFONY_RUST_ABI_1') && null !== $selection = selectDynamicRoute($this->dynamicRoutes[$m] ?? null, $matches, $requestMethod, $context)) {
                    return $selection;
                }

                $canonicalMethod = 'HEAD' === $requestMethod ? 'GET' : $requestMethod;
                foreach ($this->dynamicRoutes[$m] as [$ret, $vars, $requiredMethods, $requiredSchemes, $hasTrailingSlash, $hasTrailingVar, $condition]) {
                    if (0 === $condition) { // marks the last route in the regexp
                        continue 3;
                    }

                    $hasTrailingVar = $trimmedPathinfo !== $pathinfo && $hasTrailingVar;

                    // the trailing slash of the route stands for one slash only: with more, the variable keeps them all
                    if ($hasTrailingVar && !str_ends_with($pathinfo, '//') && ($hasTrailingSlash || (null === $n = $matches[\count($vars)] ?? null) || '/' !== ($n[-1] ?? '/')) && preg_match($regex, $this->matchHost ? $host.'.'.$trimmedPathinfo : $trimmedPathinfo, $n) && $m === (int) $n['MARK']) {
                        if ($hasTrailingSlash) {
                            $matches = $n;
                        } else {
                            $hasTrailingVar = false;
                        }
                    }

                    if ($condition) {
                        foreach ($vars as $i => $v) {
                            if (isset($matches[1 + $i]) && '_route' !== $v) {
                                $ret[$v] = $matches[1 + $i];
                            }
                        }

                        if (!($this->checkCondition)($condition, $context, 0 < $condition ? $request ??= $this->request ?: $this->createRequest($pathinfo) : null, $ret)) {
                            continue;
                        }
                    }

                    if ('/' !== $pathinfo && !$hasTrailingVar && $hasTrailingSlash === ($trimmedPathinfo === $pathinfo)) {
                        if ('GET' === $canonicalMethod && $this instanceof RedirectableUrlMatcherInterface && '/' !== $trimmedPathinfo && (!$requiredMethods || isset($requiredMethods['GET']))) {
                            $trailingSlashSchemes = $allowSchemes;

                            return $allow = $allowSchemes = [];
                        }
                        continue;
                    }

                    if ($requiredSchemes && !isset($requiredSchemes[$context->getScheme()])) {
                        $allowSchemes += $requiredSchemes;
                        continue;
                    }

                    if ($requiredMethods && !isset($requiredMethods[$canonicalMethod]) && !isset($requiredMethods[$requestMethod])) {
                        $allow += $requiredMethods;
                        continue;
                    }

                    if (!$condition) {
                        foreach ($vars as $i => $v) {
                            if (isset($matches[1 + $i]) && '_route' !== $v) {
                                $ret[$v] = $matches[1 + $i];
                            }
                        }
                    }

                    return $ret;
                }

                $regex = substr_replace($regex, 'F', $m - $offset, 1 + \strlen($m));
                $offset += \strlen($m);
            }
        }

        if ('/' === $pathinfo && !$allow && !$allowSchemes) {
            throw new NoConfigurationException();
        }

        return [];
    }
}
