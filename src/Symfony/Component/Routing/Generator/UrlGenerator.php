<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Routing\Generator;

use Psr\Log\LoggerInterface;
use Symfony\Component\Routing\Exception\InvalidParameterException;
use Symfony\Component\Routing\Exception\MissingMandatoryParametersException;
use Symfony\Component\Routing\Exception\RouteNotFoundException;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouteCollection;

use function array_replace as mergeRouteParameters;
use function symfony_rust_route_authority as routeAuthority;
use function symfony_rust_route_context_path as contextPath;
use function symfony_rust_route_encode as encodeUrlPart;
use function symfony_rust_route_encode_path as encodePath;
use function symfony_rust_route_encoding_builtin as usesBuiltinEncoding;
use function symfony_rust_route_filter_query as filterQuery;
use function symfony_rust_route_localized_object as localizedRoute;
use function symfony_rust_route_optional_path as optionalPath;
use function symfony_rust_route_parameter_builtins as usesBuiltinParameters;
use function symfony_rust_route_parameter_slot as parameterSlot;
use function symfony_rust_route_path_sites as pathSites;
use function symfony_rust_route_query_defaults_builtin as usesBuiltinQueryDefaults;
use function symfony_rust_route_relative as relativePath;
use function symfony_rust_route_scalar_parameters as hasScalarParameters;
use function symfony_rust_route_static_url as staticUrl;
use function symfony_rust_route_validation_builtin as usesBuiltinValidation;
use function symfony_rust_route_validation_pattern as validationPattern;
use function symfony_rust_route_walk_builtin as usesBuiltinWalk;

/**
 * UrlGenerator can generate a URL or a path for any route in the RouteCollection
 * based on the passed parameters.
 *
 * @author Fabien Potencier <fabien@symfony.com>
 * @author Tobias Schultze <http://tobion.de>
 */
class UrlGenerator implements UrlGeneratorInterface, ConfigurableRequirementsInterface
{
    private const QUERY_FRAGMENT_DECODED = [
        // RFC 3986 explicitly allows those in the query/fragment to reference other URIs unencoded
        '%2F' => '/',
        '%252F' => '%2F',
        '%3F' => '?',
        // reserved chars that have no special meaning for HTTP URIs in a query or fragment
        // this excludes esp. "&", "=" and also "+" because PHP would treat it as a space (form-encoded)
        '%40' => '@',
        '%3A' => ':',
        '%21' => '!',
        '%3B' => ';',
        '%2C' => ',',
        '%2A' => '*',
    ];

    // rawurlencode() keeps these chars as is
    private const UNRESERVED_CHARS_AND_SLASH = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-._~/';

    private const PATH_DECODED = [
        // the slash can be used to designate a hierarchical structure and we want allow using it with this meaning
        // some webservers don't allow the slash in encoded form in the path for security reasons anyway
        // see http://stackoverflow.com/questions/4069002/http-400-if-2f-part-of-get-url-in-jboss
        '%2F' => '/',
        '%252F' => '%2F',
        // the following chars are general delimiters in the URI specification but have only special meaning in the authority component
        // so they can safely be used in the path in unencoded form
        '%40' => '@',
        '%3A' => ':',
        // these chars are only sub-delimiters that have no predefined meaning and can therefore be used literally
        // so URI producing applications can use these chars to delimit subcomponents in a path segment without being encoded for better readability
        '%3B' => ';',
        '%2C' => ',',
        '%3D' => '=',
        '%2B' => '+',
        '%21' => '!',
        '%2A' => '*',
        '%7C' => '|',
    ];

    protected ?bool $strictRequirements = true;

    /**
     * This array defines the characters (besides alphanumeric ones) that will not be percent-encoded in the path segment of the generated URL.
     *
     * PHP's rawurlencode() encodes all chars except "a-zA-Z0-9-._~" according to RFC 3986. But we want to allow some chars
     * to be used in their literal form (reasons below). Other chars inside the path must of course be encoded, e.g.
     * "?" and "#" (would be interpreted wrongly as query and fragment identifier),
     * "'" and """ (are used as delimiters in HTML).
     */
    protected array $decodedChars = self::PATH_DECODED;

    public function __construct(
        protected RouteCollection $routes,
        protected RequestContext $context,
        protected ?LoggerInterface $logger = null,
        private ?string $defaultLocale = null,
    ) {
    }

    public function setContext(RequestContext $context): void
    {
        $this->context = $context;
    }

    public function getContext(): RequestContext
    {
        return $this->context;
    }

    public function setStrictRequirements(?bool $enabled): void
    {
        $this->strictRequirements = $enabled;
    }

    public function isStrictRequirements(): ?bool
    {
        return $this->strictRequirements;
    }

    public function generate(string $name, array $parameters = [], int $referenceType = self::ABSOLUTE_PATH): string
    {
        $route = null;
        $locale = $parameters['_locale'] ?? $this->context->getParameter('_locale') ?: $this->defaultLocale;

        if (null !== $locale) {
            do {
                if (self::class === static::class && \defined('SYMFONY_RUST_ABI_1') && null !== $localizedRoute = localizedRoute($this->routes, $name, $locale)) {
                    if (false !== $localizedRoute) {
                        $route = $localizedRoute;
                        break;
                    }
                } else {
                    $localizedRoute = $this->routes->get($name.'.'.$locale);
                    if ($localizedRoute && ($localizedRoute->getDefault('_canonical_route') === $name || ($this->routes->getAlias($name.'.'.$locale) && $localizedRoute->getDefault('_locale') === $locale))) {
                        $route = $localizedRoute;
                        break;
                    }
                }
            } while (false !== $locale = strstr($locale, '_', true));
        }

        if (null === $route ??= $this->routes->get($name)) {
            throw new RouteNotFoundException(\sprintf('Unable to generate a URL for the named route "%s" as such route does not exist.', $name));
        }

        // the Route has a cache of its own and is not recompiled as long as it does not get modified
        $compiledRoute = $route->compile();

        $defaults = $route->getDefaults();
        $variables = $compiledRoute->getVariables();

        if (isset($defaults['_canonical_route']) && isset($defaults['_locale'])) {
            if (!\in_array('_locale', $variables, true)) {
                unset($parameters['_locale']);
            } elseif (!isset($parameters['_locale'])) {
                $parameters['_locale'] = $defaults['_locale'];
            }
        }

        return $this->doGenerate($variables, $defaults, $route->getRequirements(), $compiledRoute->getTokens(), $parameters, $name, $referenceType, $compiledRoute->getHostTokens(), $route->getSchemes());
    }

    /**
     * @throws MissingMandatoryParametersException When some parameters are missing that are mandatory for the route
     * @throws InvalidParameterException           When a parameter value for a placeholder is not correct because
     *                                             it does not match the requirement
     */
    protected function doGenerate(array $variables, array $defaults, array $requirements, array $tokens, array $parameters, string $name, int $referenceType, array $hostTokens, array $requiredSchemes = []): string
    {
        $defaultQuery = $defaults['_query'] ?? [];

        if (!\is_array($defaultQuery)) {
            throw new InvalidParameterException(\sprintf('Default "_query" must be an array of query parameters for route "%s".', $name));
        }

        $queryParameters = [];

        if (isset($parameters['_query'])) {
            if (\is_array($parameters['_query'])) {
                $queryParameters = $parameters['_query'];
                unset($parameters['_query']);
            } else {
                throw new InvalidParameterException('Parameter "_query" must be an array of query parameters.');
            }
        }

        // Static variables cost time on each call, even when nothing reads them.
        if ($rust = \defined('SYMFONY_RUST_ABI_1')) {
            static $nativeParameters;
        }
        $url = '';
        $extra = [];
        if ($rust && !$variables && $nativeParameters && !$parameters && !$hostTokens && null !== $path = staticUrl($tokens)) {
            // Keep the context read and its returned values alive through generation.
            $mergedParams = $this->context->getParameters();
            $url = $path;
            $tokens = [];
            $diff = [];
        } elseif ($rust && $nativeParameters && $variables && null !== $slot = parameterSlot($variables, $parameters, $defaults)) {
            $mergedParams = $this->context->getParameters();
            // For a single defaulted variable Rust can return the path or
            // the one parameter map needed by the original rendering loop.
            if ($defaults && 1 === \count($variables) && !$hostTokens && \array_key_exists($variables[0], $defaults)
                && null !== $path = contextPath($tokens, $defaults, $mergedParams, $parameters)
            ) {
                $diff = [];
                if (\is_string($path)) {
                    $url = $path;
                    $tokens = [];
                } else {
                    // Keep temporary context values alive through the original rendering loop.
                    $contextParameters = $mergedParams;
                    $mergedParams = $path;
                }
            } else {
                if (!$parameters && !$mergedParams) {
                    $mergedParams = $defaults;
                } elseif ($defaults || ($parameters && $mergedParams)) {
                    $mergedParams = mergeRouteParameters($defaults, $mergedParams, $parameters);
                } elseif ($parameters) {
                    $mergedParams = $parameters;
                }

                // An integer identifies the only variable which still needs
                // a lookup. Both boolean results guarantee full coverage.
                $diff = \is_int($slot) && !\array_key_exists($variables[$slot], $mergedParams) ? [$variables[$slot] => $slot] : [];

                // Tokens are reversed. Rust returns the whole path or the
                // remaining prefix for PHP to validate and render.
                if (false === $slot && null !== $path = optionalPath($tokens, $defaults, $mergedParams)) {
                    if (\is_string($path)) {
                        $url = $path;
                        $tokens = [];
                    } else {
                        $tokens = $path;
                    }
                }
            }
        } else {
            $extra = null;
            $variables = array_flip($variables);
            $mergedParams = array_replace($defaults, $this->context->getParameters(), $parameters);
            $diff = array_diff_key($variables, $mergedParams);
        }

        if ($diff) {
            throw new MissingMandatoryParametersException($name, array_keys($diff));
        }

        $optional = true;
        $message = 'Parameter "{parameter}" for route "{route}" must match "{expected}" ("{given}" given) to generate a corresponding URL.';
        foreach ($tokens as $token) {
            if ('variable' === $token[0]) {
                $varName = $token[3];
                // variable is not important by default
                $important = $token[5] ?? false;

                if (!$optional || $important || !\array_key_exists($varName, $defaults) || (null !== $mergedParams[$varName] && (string) $mergedParams[$varName] !== (string) $defaults[$varName])) {
                    // "%2F" is kept as is in the generated path (see $decodedChars) and the matcher decodes it to "/"
                    $decodedValue = str_replace('%2F', '/', $mergedParams[$token[3]] ?? '');

                    // Bind preg_replace independently for path and host requirements.
                    if ($rust) {
                        static $nativePathPattern;
                    }
                    if (null !== $this->strictRequirements) {
                        $pattern = $rust && $nativePathPattern ? validationPattern($token) : null;
                        if (!preg_match($pattern ?? '#^(?:'.preg_replace('/\(\?(?:=|<=|!|<!)((?:[^()\\\\]+|\\\\.|\((?1)\))*)\)/', '', $token[2]).')$#i'.(empty($token[4]) ? '' : 'u'), $decodedValue)) {
                            if ($this->strictRequirements) {
                                throw new InvalidParameterException(strtr($message, ['{parameter}' => $varName, '{route}' => $name, '{expected}' => $token[2], '{given}' => $mergedParams[$varName]]));
                            }

                            $this->logger?->error($message, ['parameter' => $varName, 'route' => $name, 'expected' => $token[2], 'given' => $mergedParams[$varName]]);

                            return '';
                        }

                        if ($rust) {
                            $nativePathPattern ??= usesBuiltinValidation();
                        }
                    }

                    // browsers resolve "." and ".." path segments even when they are percent-encoded
                    $value = (string) $mergedParams[$varName];
                    if (false !== strpbrk($decodedValue, './') && preg_match('#(?:^|/)\.\.?(?:/|$)#D', $token[1].$decodedValue.explode('/', str_replace('%2F', '/', $url), 2)[0])) {
                        $message = 'Parameter "{parameter}" for route "{route}" must not add "." or ".." segments to the path ("{given}" given) to generate a corresponding URL.';

                        if ($this->strictRequirements) {
                            throw new InvalidParameterException(strtr($message, ['{parameter}' => $varName, '{route}' => $name, '{given}' => $mergedParams[$varName]]));
                        }

                        $this->logger?->error($message, ['parameter' => $varName, 'route' => $name, 'given' => $mergedParams[$varName]]);

                        return '';
                    }

                    $url = $token[1].$value.$url;
                    $optional = false;
                }
            } else {
                // static text
                $url = $token[1].$url;
                $optional = false;
            }
        }

        if ('' === $url) {
            $url = '/';
        }

        // the contexts base URL is already encoded (see Symfony\Component\HttpFoundation\Request)
        if ($rust) {
            static $pathSites = 0;
        }
        if ($rust && 0 < $pathSites && (self::class === static::class || CompiledUrlGenerator::class === static::class) && isset($this->decodedChars['%2F']) && self::PATH_DECODED === $this->decodedChars && null !== $encodedPath = encodePath($url, $pathSites)) {
            $url = $encodedPath;
        } else {
            if ($escapes = \strlen($url) !== strspn($url, self::UNRESERVED_CHARS_AND_SLASH) || '/' !== ($this->decodedChars['%2F'] ?? null)) {
                $url = strtr(rawurlencode($url), $this->decodedChars);
            }

            // the path segments "." and ".." are interpreted as relative reference when resolving a URI; see http://tools.ietf.org/html/rfc3986#section-3.3
            // so we need to encode them as they are not used for this purpose here
            // otherwise we would generate a URI that, when followed by a user agent (e.g. browser), does not match this route
            if ($dots = (bool) str_contains($url, '/.')) {
                $segments = explode('/', $url);
                foreach ($segments as $i => $segment) {
                    if ('.' === $segment) {
                        $segments[$i] = '%2E';
                    } elseif ('..' === $segment) {
                        $segments[$i] = '%2E%2E';
                    }
                }
                $url = implode('/', $segments);
            }

            if ($rust && 0 <= $pathSites) {
                $pathSites = pathSites($pathSites, $escapes, $dots);
            }
        }

        $schemeAuthority = '';
        $host = $this->context->getHost();
        $scheme = $this->context->getScheme();

        if ($requiredSchemes) {
            if (!\in_array($scheme, $requiredSchemes, true)) {
                $referenceType = self::ABSOLUTE_URL;
                $scheme = current($requiredSchemes);
            }
        }

        if ($hostTokens) {
            $routeHost = '';
            foreach ($hostTokens as $token) {
                if ('variable' === $token[0]) {
                    // Bind preg_replace independently for path and host requirements.
                    if ($rust) {
                        static $nativeHostPattern;
                    }
                    if (null !== $this->strictRequirements) {
                        $pattern = $rust && $nativeHostPattern ? validationPattern($token) : null;
                        if (!preg_match($pattern ?? '#^(?:'.preg_replace('/\(\?(?:=|<=|!|<!)((?:[^()\\\\]+|\\\\.|\((?1)\))*)\)/', '', $token[2]).')$#i'.(empty($token[4]) ? '' : 'u'), $mergedParams[$token[3]])) {
                            if ($this->strictRequirements) {
                                throw new InvalidParameterException(strtr($message, ['{parameter}' => $token[3], '{route}' => $name, '{expected}' => $token[2], '{given}' => $mergedParams[$token[3]]]));
                            }

                            $this->logger?->error($message, ['parameter' => $token[3], 'route' => $name, 'expected' => $token[2], 'given' => $mergedParams[$token[3]]]);

                            return '';
                        }

                        if ($rust) {
                            $nativeHostPattern ??= usesBuiltinValidation();
                        }
                    }

                    // characters that are forbidden in a host, or that IDNA maps to ".", can change which host the URL points to
                    // only IPv6 literals like "[::1]" can contain some of them
                    $value = $mergedParams[$token[3]] ?? '';
                    if (preg_match('/[\x00-\x20#%\/:<>?@\[\\\\\]^|\x7F]|\xE3\x80\x82|\xEF\xBC\x8E|\xEF\xBD\xA1/', $value) && !(str_starts_with($value, '[') && str_ends_with($value, ']') && filter_var(substr($value, 1, -1), \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV6))) {
                        $message = 'Parameter "{parameter}" for route "{route}" must not contain characters that are forbidden in a host ("{given}" given) to generate a corresponding URL.';

                        if ($this->strictRequirements) {
                            throw new InvalidParameterException(strtr($message, ['{parameter}' => $token[3], '{route}' => $name, '{given}' => $mergedParams[$token[3]]]));
                        }

                        $this->logger?->error($message, ['parameter' => $token[3], 'route' => $name, 'given' => $mergedParams[$token[3]]]);

                        return '';
                    }

                    $routeHost = $token[1].$mergedParams[$token[3]].$routeHost;
                } else {
                    $routeHost = $token[1].$routeHost;
                }
            }

            if ($routeHost !== $host) {
                $host = $routeHost;
                if (self::ABSOLUTE_URL !== $referenceType) {
                    $referenceType = self::NETWORK_PATH;
                }
            }
        }

        if (self::ABSOLUTE_URL === $referenceType || self::NETWORK_PATH === $referenceType) {
            if ($rust && null !== $authority = routeAuthority($this->context, $scheme, $host, self::NETWORK_PATH === $referenceType)) {
                $schemeAuthority = $authority;
            } elseif ('' !== $host || ('' !== $scheme && 'http' !== $scheme && 'https' !== $scheme)) {
                $port = '';
                if ('http' === $scheme && 80 !== $this->context->getHttpPort()) {
                    $port = ':'.$this->context->getHttpPort();
                } elseif ('https' === $scheme && 443 !== $this->context->getHttpsPort()) {
                    $port = ':'.$this->context->getHttpsPort();
                }

                $schemeAuthority = self::NETWORK_PATH === $referenceType || '' === $scheme ? '//' : "$scheme://";
                $schemeAuthority .= $host.$port;
            }
        }

        if (self::RELATIVE_PATH === $referenceType) {
            $url = self::getRelativePath($this->context->getPathInfo(), $url);
        } else {
            $url = $schemeAuthority.$this->context->getBaseUrl().$url;

            // without scheme and host, a URL that starts with "//" would point to another host
            if ('' === $schemeAuthority && str_starts_with($url, '//')) {
                $url = '/%2F'.substr($url, 2);
            }
        }

        // Native selection already established that every supplied key belongs to the route.
        if ($rust) {
            static $nativeDefaults;
        }
        if (null === $extra && $extra = array_diff_key($parameters, $variables)) {
            if ($rust && $nativeDefaults && null !== $filtered = filterQuery($extra, $defaults)) {
                $extra = $filtered;
            } else {
                $extra = array_udiff_assoc($extra, $defaults, static fn ($a, $b) => $a == $b ? 0 : 1);
                if ($rust) {
                    $nativeDefaults ??= usesBuiltinQueryDefaults();
                }
            }
        }

        // Wait for both array_diff_key calls. An invalid parameter can abort generation before the second call.
        if ($rust) {
            $nativeParameters ??= usesBuiltinParameters();
        }

        if ($defaultQuery || $queryParameters) {
            $extra = array_replace($defaultQuery, $extra, $queryParameters);
            unset($filtered);
        }

        if ($rust) {
            static $nativeWalk;
        }
        if ($extra && (!$rust || !$nativeWalk || (!isset($filtered) && !hasScalarParameters($extra)))) {
            $seen = [];
            array_walk_recursive($extra, $caster = static function (&$v) use (&$caster, &$seen, $name) {
                if (\is_object($v)) {
                    if (isset($seen[$id = spl_object_id($v)])) {
                        throw new InvalidParameterException(\sprintf('Parameters for route "%s" cannot contain a circular reference (in object of class "%s").', $name, get_debug_type($v)));
                    }
                    if ($vars = get_object_vars($v)) {
                        $seen[$id] = true;
                        array_walk_recursive($vars, $caster);
                        unset($seen[$id]);
                        $v = $vars;
                    } elseif ($v instanceof \Stringable) {
                        $v = (string) $v;
                    } else {
                        $v = [];
                    }
                }
            });
            if ($rust) {
                $nativeWalk ??= usesBuiltinWalk();
            }
        }

        // extract fragment
        $fragment = $defaults['_fragment'] ?? '';

        if (isset($extra['_fragment'])) {
            $fragment = $extra['_fragment'];
            unset($extra['_fragment']);
        }

        if ($extra && $query = http_build_query($extra, '', '&', \PHP_QUERY_RFC3986)) {
            // Bind each unqualified PHP call before reusing its native equivalent.
            if ($rust) {
                static $nativeQuery;
            }
            if ($rust && $nativeQuery && null !== $encoded = encodeUrlPart($query, false)) {
                $url .= '?'.$encoded;
            } else {
                $url .= '?'.strtr($query, self::QUERY_FRAGMENT_DECODED);
                if ($rust) {
                    $nativeQuery ??= usesBuiltinEncoding(false);
                }
            }
        }

        if ('' !== $fragment) {
            if ($rust) {
                static $nativeFragment;
            }
            if ($rust && $nativeFragment && null !== $encoded = encodeUrlPart($fragment, true)) {
                $url .= '#'.$encoded;
            } else {
                $url .= '#'.strtr(rawurlencode($fragment), self::QUERY_FRAGMENT_DECODED);
                if ($rust) {
                    $nativeFragment ??= usesBuiltinEncoding(true);
                }
            }
        }

        return $url;
    }

    /**
     * Returns the target path as relative reference from the base path.
     *
     * Only the URIs path component (no schema, host etc.) is relevant and must be given, starting with a slash.
     * Both paths must be absolute and not contain relative parts.
     * Relative URLs from one resource to another are useful when generating self-contained downloadable document archives.
     * Furthermore, they can be used to reduce the link size in documents.
     *
     * Example target paths, given a base path of "/a/b/c/d":
     * - "/a/b/c/d"     -> ""
     * - "/a/b/c/"      -> "./"
     * - "/a/b/"        -> "../"
     * - "/a/b/c/other" -> "other"
     * - "/a/x/y"       -> "../../x/y"
     *
     * @param string $basePath   The base path
     * @param string $targetPath The target path
     */
    public static function getRelativePath(string $basePath, string $targetPath): string
    {
        if ($basePath === $targetPath) {
            return '';
        }

        if (\defined('SYMFONY_RUST_ABI_1')) {
            static $sites = 0;
            if (null !== $path = relativePath($basePath, $targetPath, $sites)) {
                return $path;
            }
        }

        $sourceDirs = explode('/', isset($basePath[0]) && '/' === $basePath[0] ? substr($basePath, 1) : $basePath);
        $targetDirs = explode('/', isset($targetPath[0]) && '/' === $targetPath[0] ? substr($targetPath, 1) : $targetPath);
        array_pop($sourceDirs);
        $targetFile = array_pop($targetDirs);

        foreach ($sourceDirs as $i => $dir) {
            if (isset($targetDirs[$i]) && $dir === $targetDirs[$i]) {
                unset($sourceDirs[$i], $targetDirs[$i]);
            } else {
                break;
            }
        }

        $targetDirs[] = $targetFile;
        $path = str_repeat('../', \count($sourceDirs)).implode('/', $targetDirs);

        // A reference to the same base directory or an empty subdirectory must be prefixed with "./".
        // This also applies to a segment with a colon character (e.g., "file:colon") that cannot be used
        // as the first segment of a relative-path reference, as it would be mistaken for a scheme name
        // (see http://tools.ietf.org/html/rfc3986#section-4.2).
        // A leading backslash, space or control character needs the prefix too,
        // since browsers read a backslash as a slash and ignore leading spaces and control characters.
        return '' === $path || '/' === $path[0] || '\\' === $path[0] || \ord($path[0]) <= 0x20
            || false !== ($colonPos = strpos($path, ':')) && ($colonPos < ($slashPos = strpos($path, '/')) || false === $slashPos)
            ? "./$path" : $path;
    }
}
