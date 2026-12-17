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

use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RequestContextAwareInterface;

/**
 * A helper service for manipulating URLs within and outside the request scope.
 *
 * @author Valentin Udaltsov <udaltsov.valentin@gmail.com>
 */
final class UrlHelper
{
    public function __construct(
        private RequestStack $requestStack,
        private RequestContextAwareInterface|RequestContext|null $requestContext = null,
    ) {
    }

    public function getAbsoluteUrl(string $path): string
    {
        if (str_contains($path, '://') || str_starts_with($path, '//') || preg_match('/^[a-z][a-z0-9+.-]*:/i', $path)) {
            return $path;
        }

        if (\extension_loaded('symfony_rust') && \is_string($path)) {
            $main = $this->requestStack;
            $resolved = RequestStack::class === $main::class;
            if ($resolved && null === $main = $main->getMainRequest()) {
                return $this->getAbsoluteUrlFromContext($path);
            }

            static $operations = self::requestOperations();

            $url = symfony_rust_url_request($main, $path, $operations, $resolved);
            if (!\is_array($url)) {
                return $url ?? $this->getAbsoluteUrlFromContext($path);
            }

            // Preserve the shared OPcache scope for both str_starts_with calls
            // when a namespace override or a custom query requires PHP.
            [$request, $pathInfo, $queryString] = $url;
            $current = true;
        } else {
            if (null === $request = $this->requestStack->getMainRequest()) {
                return $this->getAbsoluteUrlFromContext($path);
            }

            $current = '' === $path || '#' === $path[0] || '?' === $path[0];
            if ($current) {
                [$requestPath, $queryString] = explode('?', $request->getRequestUri(), 2) + [1 => null];
                $pathInfo = $request->getPathInfo();

                // The path info of "/index.php" is "/", but the URL has no slash after the base URL.
                if (!str_ends_with($requestPath, $pathInfo)) {
                    $pathInfo = substr($pathInfo, 1);
                }
            }
        }

        if ($current) {
            if (null !== $queryString && !str_starts_with($path, '?')) {
                $path = '?'.$queryString.$path;
            }

            $path = $request->getBaseUrl().$pathInfo.$path;
        }

        if (!$path || '/' !== $path[0]) {
            $prefix = $request->getPathInfo();
            $last = \strlen($prefix) - 1;
            if ($last !== $pos = strrpos($prefix, '/')) {
                $prefix = substr($prefix, 0, $pos).'/';
            }

            return $request->getUriForPath($prefix.$path);
        }

        return $request->getSchemeAndHttpHost().$path;
    }

    public function getRelativePath(string $path): string
    {
        if (str_contains($path, '://') || str_starts_with($path, '//')) {
            return $path;
        }

        if (\extension_loaded('symfony_rust') && \is_string($path)) {
            if (RequestStack::class === $this->requestStack::class) {
                return $this->requestStack->getMainRequest()?->getRelativeUriForPath($path) ?? $path;
            }

            return symfony_rust_url_request($this->requestStack, $path, null, false);
        }

        if (null === $request = $this->requestStack->getMainRequest()) {
            return $path;
        }

        return $request->getRelativeUriForPath($path);
    }

    private function getAbsoluteUrlFromContext(string $path): string
    {
        if (null === $context = $this->requestContext) {
            return $path;
        }

        if ($context instanceof RequestContextAwareInterface) {
            $context = $context->getContext();
        }

        if (\extension_loaded('symfony_rust')) {
            static $operations = self::contextOperations();

            return symfony_rust_url_context($context, $path, $operations);
        }

        if ('' === $host = $context->getHost()) {
            return $path;
        }

        $scheme = $context->getScheme();
        $port = '';

        if ('http' === $scheme && 80 !== $context->getHttpPort()) {
            $port = ':'.$context->getHttpPort();
        } elseif ('https' === $scheme && 443 !== $context->getHttpsPort()) {
            $port = ':'.$context->getHttpsPort();
        }

        $isCurrentPathReference = '' === $path || str_starts_with($path, '#') || str_starts_with($path, '?');

        if ('' === $path || '#' === $path[0]) {
            $queryString = $context->getQueryString();
            $path = $context->getPathInfo().($queryString ? '?'.$queryString : '').$path;
        } elseif ('?' === $path[0]) {
            $path = $context->getPathInfo().$path;
        }

        if ('/' !== $path[0]) {
            $path = rtrim($context->getBaseUrl(), '/').'/'.$path;
        } elseif ($isCurrentPathReference) {
            $path = $context->getBaseUrl().$path;
        }

        return $scheme.'://'.$host.$port.$path;
    }

    // Each operation keeps its own PHP function resolution for this request.
    // The closures and flags never store an application request or context.
    private static function requestOperations(): array
    {
        $hooks = [
            'split' => static function ($request) {
                [$requestPath, $queryString] = explode('?', $request->getRequestUri(), 2) + [1 => null];

                return [$requestPath, $queryString];
            },
            'suffix' => static function ($requestPath, $pathInfo) {
                $matched = str_ends_with($requestPath, $pathInfo);

                return [$pathInfo, (bool) $matched];
            },
            'join' => static fn ($request, $info, $tail) => $request->getBaseUrl().$info.$tail,
            'append' => static fn ($prefix, $path) => $prefix.$path,
            'position' => static function ($prefix) {
                $pos = strrpos($prefix, '/');

                return [$prefix, $pos];
            },
            'slice' => static fn ($path, ...$pos) => $pos ? substr($path, 0, $pos[0]).'/' : substr($path, 1),
        ];

        $split = $suffix = $query = $position = $prefixSlice = null;

        return [$hooks, &$split, &$suffix, &$query, &$position, &$prefixSlice];
    }

    private static function contextOperations(): array
    {
        $hooks = [
            'reference' => static function ($path) {
                $current = '' === $path || str_starts_with($path, '#') || str_starts_with($path, '?');

                return [$path, $current];
            },
            'offset' => static fn ($path) => $path[0],
            'trim' => static fn ($context) => rtrim($context->getBaseUrl(), '/').'/',
        ];

        $trim = $fragment = $question = null;

        return [$hooks, &$trim, &$fragment, &$question];
    }
}
