<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpFoundation\Internal;

use Symfony\Component\HttpFoundation\AcceptHeader;
use Symfony\Component\HttpFoundation\Exception\BadRequestException;
use Symfony\Component\HttpFoundation\Exception\SessionNotFoundException;
use Symfony\Component\HttpFoundation\Exception\SuspiciousOperationException;
use Symfony\Component\HttpFoundation\HeaderBag;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

// Without the extension, one file declares these traits: looking for each of
// them, or for the extension in each method, costs more than their own code.
// The methods named *Scoped() stay in the classes when their functions can be
// replaced in the namespace of the component.
if (!\defined('SYMFONY_RUST_ABI_1') && !trait_exists(CacheControlMethods::class, false)) {
    /** @internal */
    trait CacheControlMethods
    {
        /**
         * Returns true if the Cache-Control directive is defined.
         *
         * @psalm-suppress UndefinedThisPropertyFetch
         */
        public function hasCacheControlDirective(string $key): bool
        {
            // The declaring class selects the map, including parent and reflection calls.
            return \array_key_exists($key, HeaderBag::class === self::class ? $this->cacheControl : $this->computedCacheControl);
        }

        /**
         * Returns a Cache-Control directive value by name.
         *
         * @psalm-suppress UndefinedThisPropertyFetch
         */
        public function getCacheControlDirective(string $key): bool|string|null
        {
            return HeaderBag::class === self::class ? $this->cacheControl[$key] ?? null : $this->computedCacheControl[$key] ?? null;
        }
    }

    /** @internal */
    trait HeaderBagConstructor
    {
        public function __construct(array $headers = [])
        {
            if (!$headers) {
                return;
            }

            foreach ($headers as $key => $values) {
                $this->set($key, $values);
            }
        }
    }

    /**
     * @internal
     *
     * @template TInput of string|int|float|bool|null
     */
    trait InputBagMethods
    {
        /**
         * Returns a scalar input value by name.
         *
         * @template TDefault
         *
         * @param TDefault $default The default value if the input key does not exist
         *
         * @return TInput|(TDefault is \Stringable ? string : (TDefault is scalar|null ? TDefault : never))
         *
         * @throws \InvalidArgumentException if the default is an array, a resource or an object without a string representation
         * @throws BadRequestException       if the input contains a non-scalar value
         */
        public function get(string $key, mixed $default = null): string|int|float|bool|null
        {
            if (null !== $default && !\is_scalar($default)) {
                return $this->readInputScoped($key, $default);
            }

            $value = parent::get($key, $this);
            if (null !== $value && $this !== $value && !\is_scalar($value) && !$value instanceof \Stringable) {
                throw new BadRequestException(\sprintf('Input value "%s" contains a non-scalar value.', $key));
            }

            return $this === $value ? $default : $value;
        }

        /**
         * Returns the input value converted to string.
         *
         * @throws BadRequestException if the input contains a non-scalar value
         */
        public function getString(string $key, string $default = ''): string
        {
            return (string) $this->get($key, $default);
        }
    }

    /** @internal */
    trait ParameterBagConstructor
    {
        /**
         * @param array<mixed> $parameters
         */
        public function __construct(
            protected array $parameters = [],
        ) {
        }
    }

    /** @internal */
    trait ParameterBagMethods
    {
        /**
         * Returns the parameters.
         *
         * @param string|null $key The name of the parameter to return or null to get them all
         *
         * @return array<mixed>
         *
         * @throws BadRequestException if the value is not an array
         */
        public function all(?string $key = null): array
        {
            if (null === $key) {
                return $this->parameters;
            }

            return $this->readArrayScoped($key);
        }

        public function get(string $key, mixed $default = null): mixed
        {
            return \array_key_exists($key, $this->parameters) ? $this->parameters[$key] : $default;
        }

        /**
         * Returns true if the parameter is defined.
         */
        public function has(string $key): bool
        {
            return \array_key_exists($key, $this->parameters);
        }
    }

    /** @internal */
    trait RequestDataMethods
    {
        /**
         * Returns the client IP addresses.
         *
         * In the returned array the most trusted IP address is first, and the
         * least trusted one last. The "real" client IP address is the last one,
         * but this is also the least trusted one. Trusted proxies are stripped.
         *
         * Use this method carefully; you should use getClientIp() instead.
         *
         * @see getClientIp()
         */
        public function getClientIps(): array
        {
            return $this->readClientIpsScoped();
        }

        /**
         * Returns the request body content.
         *
         * @param bool $asResource If true, a resource will be returned
         *
         * @return string|resource
         *
         * @psalm-return ($asResource is true ? resource : string)
         */
        public function getContent(bool $asResource = false)
        {
            return $this->readContentScoped($asResource);
        }

        /**
         * Checks whether the client browser prefers safe content or not according to RFC8674.
         *
         * @see https://tools.ietf.org/html/rfc8674
         */
        public function preferSafeContent(): bool
        {
            if (isset($this->isSafeContentPreferred)) {
                return $this->isSafeContentPreferred;
            }

            if (!$this->isSecure()) {
                // see https://tools.ietf.org/html/rfc8674#section-3
                return $this->isSafeContentPreferred = false;
            }

            return $this->isSafeContentPreferred = AcceptHeader::fromString($this->headers->get('Prefer'))->has('safe');
        }
    }

    /** @internal */
    trait RequestFormatMethods
    {
        /**
         * Gets the format associated with the structured syntax suffix of the mime type.
         *
         * Unlike getFormat(), registered formats take no part in the resolution: only
         * the "+suffix" of an "application/*" mime type is considered, e.g.
         * "application/vnd.api+json" -> "json". Use it when the underlying
         * serialization format matters more than the registered alias.
         *
         * @see https://datatracker.ietf.org/doc/html/rfc6839
         */
        public static function getStructuredSuffixFormat(?string $mimeType): ?string
        {
            if (!$mimeType) {
                return null;
            }

            return self::readStructuredSuffixScoped($mimeType);
        }

        /**
         * Gets the request format.
         *
         * Here is the process to determine the format:
         *
         *  * format defined by the user (with setRequestFormat())
         *  * _format request attribute
         *  * $default
         *
         * @see getPreferredFormat
         */
        public function getRequestFormat(?string $default = 'html'): ?string
        {
            $this->format ??= $this->attributes->get('_format');

            return $this->format ?? $default;
        }

        /**
         * Gets the preferred format for the response by inspecting, in the following order:
         *   * the request format set using setRequestFormat;
         *   * the values of the Accept HTTP header.
         *
         * Note that if you use this method, you should send the "Vary: Accept" header
         * in the response to prevent any issues with intermediary HTTP caches.
         */
        public function getPreferredFormat(?string $default = 'html'): ?string
        {
            if (!isset($this->preferredFormat) && null !== $preferredFormat = $this->getRequestFormat(null)) {
                $this->preferredFormat = $preferredFormat;
            }

            if ($this->preferredFormat ?? null) {
                return $this->preferredFormat;
            }

            foreach ($this->getAcceptableContentTypes() as $mimeType) {
                if ($this->preferredFormat = $this->getFormat($mimeType)) {
                    return $this->preferredFormat;
                }
            }

            return $default;
        }
    }

    /** @internal */
    trait RequestLimiterReset
    {
        public function reset(Request $request): void
        {
            foreach ($this->getLimiters($request) as $limiter) {
                $limiter->reset();
            }
        }
    }

    /** @internal */
    trait RequestLocaleMethods
    {
        /**
         * Sets the default locale.
         */
        public function setDefaultLocale(string $locale): void
        {
            $this->writeDefaultLocaleScoped($locale);
        }

        /**
         * Sets the locale.
         */
        public function setLocale(string $locale): void
        {
            $this->writeLocaleScoped($locale);
        }
    }

    /** @internal */
    trait RequestNetworkMethods
    {
        /**
         * Indicates whether this request originated from a trusted proxy.
         *
         * This can be useful to determine whether or not to trust the
         * contents of a proxy-specific header.
         */
        public function isFromTrustedProxy(): bool
        {
            // The key is written here because OPcache cannot resolve a constant of the class in a trait.
            // same condition as in getSubRequestTrustedHeaderSet(), without the call since this method is called many times per request
            if ('127.0.0.1' === $this->server->get('REMOTE_ADDR') && $this->server->has('SYMFONY_SUB_REQUEST_TRUSTED_HEADER_SET')) {
                $this->server->get('SYMFONY_SUB_REQUEST_TRUSTED_HEADER_SET');

                return true;
            }

            return self::$trustedProxies && IpUtils::checkIp($this->server->get('REMOTE_ADDR', ''), self::$trustedProxies);
        }

        /**
         * Checks whether the request is secure or not.
         *
         * This method can read the client protocol from the "X-Forwarded-Proto" header
         * when trusted proxies were set via "setTrustedProxies()".
         *
         * The "X-Forwarded-Proto" header must contain the protocol: "https" or "http".
         */
        public function isSecure(): bool
        {
            if ($this->isFromTrustedProxy() && $proto = $this->getTrustedValues(self::HEADER_X_FORWARDED_PROTO)) {
                return \in_array(strtolower($proto[0]), ['https', 'on', 'ssl', '1'], true);
            }

            $https = $this->server->get('HTTPS');

            return $https && (!\is_string($https) || 'off' !== strtolower($https));
        }

        /**
         * Returns the host name.
         *
         * This method can read the client host name from the "X-Forwarded-Host" header
         * when trusted proxies were set via "setTrustedProxies()".
         *
         * The "X-Forwarded-Host" header must contain the client host name.
         *
         * @throws SuspiciousOperationException when the host name is invalid or not trusted
         */
        public function getHost(): string
        {
            if ($this->isFromTrustedProxy() && $host = $this->getTrustedValues(self::HEADER_X_FORWARDED_HOST)) {
                $host = $host[0];
            } else {
                $host = $this->headers->get('HOST') ?: $this->server->get('SERVER_NAME') ?: $this->server->get('SERVER_ADDR', '');
            }

            // trim and remove port number from host
            // host is lowercase as per RFC 952/2181
            $host = strtolower(preg_replace('/:\d+$/', '', trim($host)));

            // the host can come from the user (HTTP_HOST and depending on the configuration, SERVER_NAME too can come from the user)
            if ($host && !self::isHostValid($host)) {
                if (!$this->isHostValid) {
                    return '';
                }
                $this->isHostValid = false;

                throw new SuspiciousOperationException(\sprintf('Invalid Host "%s".', $host));
            }

            if (self::$trustedHostsLiterals || self::$trustedHostsRegexps) {
                // to avoid host header injection attacks, you should provide a list of trusted host patterns

                if (self::hasDeprecatedTrustedHosts()) {
                    trigger_deprecation('symfony/http-foundation', '8.2', 'Populating the "%s::$trustedHosts" property is deprecated; it has no effect anymore.', self::class);
                }

                if (isset(self::$trustedHostsLiterals[$host])) {
                    return $host;
                }

                foreach (self::$trustedHostsRegexps as $regexp) {
                    if (preg_match($regexp, $host)) {
                        return $host;
                    }
                }

                if (!$this->isHostValid) {
                    return '';
                }
                $this->isHostValid = false;

                throw new SuspiciousOperationException(\sprintf('Untrusted Host "%s".', $host));
            }

            return $host;
        }
    }

    /** @internal */
    trait RequestReadMethods
    {
        /**
         * Gets the request "intended" method.
         *
         * If the X-HTTP-Method-Override header is set, and if the method is a POST,
         * then it is used to determine the "real" intended HTTP method.
         *
         * The _method request parameter can also be used to determine the HTTP method,
         * but only if enableHttpMethodParameterOverride() has been called.
         *
         * The method is always an uppercased string.
         *
         * @see getRealMethod()
         */
        public function getMethod(): string
        {
            return $this->readMethodScoped();
        }

        /**
         * Gets the "real" request method.
         *
         * @see getMethod()
         */
        public function getRealMethod(): string
        {
            return strtoupper($this->server->get('REQUEST_METHOD', 'GET'));
        }

        /**
         * Checks if the request method is of specified type.
         *
         * @param string $method Uppercase request method (GET, POST etc)
         */
        public function isMethod(string $method): bool
        {
            return $this->getMethod() === strtoupper($method);
        }

        /**
         * Checks whether or not the method is safe.
         *
         * @see https://tools.ietf.org/html/rfc7231#section-4.2.1
         */
        public function isMethodSafe(): bool
        {
            return \in_array($this->getMethod(), ['GET', 'HEAD', 'OPTIONS', 'TRACE', 'QUERY'], true);
        }

        /**
         * Checks whether or not the method is idempotent.
         */
        public function isMethodIdempotent(): bool
        {
            return \in_array($this->getMethod(), ['HEAD', 'GET', 'PUT', 'DELETE', 'TRACE', 'OPTIONS', 'PURGE', 'QUERY'], true);
        }

        /**
         * Checks whether the method is cacheable or not.
         *
         * @see https://tools.ietf.org/html/rfc7231#section-4.2.3
         */
        public function isMethodCacheable(): bool
        {
            return \in_array($this->getMethod(), ['GET', 'HEAD', 'QUERY'], true);
        }

        /**
         * Returns the path being requested relative to the executed script.
         *
         * The path info always starts with a /.
         *
         * Suppose this request is instantiated from /mysite on localhost:
         *
         *  * http://localhost/mysite              returns '/'
         *  * http://localhost/mysite/about        returns '/about'
         *  * http://localhost/mysite/enco%20ded   returns '/enco%20ded'
         *  * http://localhost/mysite/about?var=1  returns '/about'
         *
         * @return string The raw path (i.e. not urldecoded)
         */
        public function getPathInfo(): string
        {
            return $this->pathInfo ??= $this->preparePathInfo();
        }

        /**
         * Returns the root path from which this request is executed.
         *
         * Suppose that an index.php file instantiates this request object:
         *
         *  * http://localhost/index.php         returns an empty string
         *  * http://localhost/index.php/page    returns an empty string
         *  * http://localhost/web/index.php     returns '/web'
         *  * http://localhost/we%20b/index.php  returns '/we%20b'
         *
         * @return string The raw path (i.e. not urldecoded)
         */
        public function getBasePath(): string
        {
            return $this->basePath ??= $this->prepareBasePath();
        }

        /**
         * Returns the requested URI (path and query string).
         *
         * @return string The raw URI (i.e. not URI decoded)
         */
        public function getRequestUri(): string
        {
            return $this->requestUri ??= $this->prepareRequestUri();
        }

        /**
         * Gets a list of languages acceptable by the client browser ordered in the user browser preferences.
         *
         * @return string[]
         */
        public function getLanguages(): array
        {
            return $this->readLanguagesScoped();
        }

        /**
         * Gets a list of charsets acceptable by the client browser in preferable order.
         *
         * @return string[]
         */
        public function getCharsets(): array
        {
            return $this->readCharsetsScoped();
        }

        /**
         * Gets a list of encodings acceptable by the client browser in preferable order.
         *
         * @return string[]
         */
        public function getEncodings(): array
        {
            return $this->readEncodingsScoped();
        }

        /**
         * Gets a list of content types acceptable by the client browser in preferable order.
         *
         * @return string[]
         */
        public function getAcceptableContentTypes(): array
        {
            return $this->readAcceptableContentTypesScoped();
        }
    }

    /** @internal */
    trait RequestSessionMethods
    {
        /**
         * Gets the Session.
         *
         * @throws SessionNotFoundException When session is not set properly
         */
        public function getSession(): SessionInterface
        {
            $session = $this->session;
            if (!$session instanceof SessionInterface && null !== $session) {
                $this->setSession($session = $session());
            }

            if (null === $session) {
                throw new SessionNotFoundException('Session has not been set.');
            }

            return $session;
        }

        /**
         * Whether the request contains a Session object.
         *
         * This method does not give any information about the state of the session object,
         * like whether the session is started or not. It is just a way to check if this Request
         * is associated with a Session instance.
         *
         * @param bool $skipIfUninitialized When true, ignores factories injected by `setSessionFactory`
         */
        public function hasSession(bool $skipIfUninitialized = false): bool
        {
            return null !== $this->session && (!$skipIfUninitialized || $this->session instanceof SessionInterface);
        }
    }

    /** @internal */
    trait RequestStackMethods
    {
        /**
         * Pops the current request from the stack.
         *
         * This operation lets the current request go out of scope.
         *
         * This method should generally not be called directly as the stack
         * management should be taken care of by the application itself.
         */
        public function pop(): ?Request
        {
            return $this->requests ? $this->popWithOverride() : null;
        }

        public function getCurrentRequest(): ?Request
        {
            return $this->requests[\count($this->requests) - 1] ?? null;
        }

        /**
         * Gets the main request.
         *
         * Be warned that making your code aware of the main request
         * might make it un-compatible with other features of your framework
         * like ESI support.
         */
        public function getMainRequest(): ?Request
        {
            if (!$this->requests) {
                return null;
            }

            return $this->requests[0];
        }

        /**
         * Returns the parent request of the current.
         *
         * Be warned that making your code aware of the parent request
         * might make it un-compatible with other features of your framework
         * like ESI support.
         *
         * If current Request is the main request, it returns null.
         */
        public function getParentRequest(): ?Request
        {
            $pos = \count($this->requests) - 2;

            return $this->requests[$pos] ?? null;
        }

        /**
         * Gets the current session.
         *
         * @throws SessionNotFoundException
         */
        public function getSession(): SessionInterface
        {
            $request = $this->requests[\count($this->requests) - 1] ?? null;
            if (null !== $request && $request->hasSession()) {
                return $request->getSession();
            }

            throw new SessionNotFoundException();
        }
    }

    /** @internal */
    trait RequestStackReset
    {
        public function resetRequestFormats(): void
        {
            // The property belongs to Request even when the stack holds a subclass.
            static $formats;
            $formats ??= new \ReflectionProperty(Request::class, 'formats');
            $formats->setValue(null, null);
        }
    }

    /** @internal */
    trait ResponseCacheMethods
    {
        /**
         * Returns true if the response is marked as "immutable".
         *
         * @final
         */
        public function isImmutable(): bool
        {
            return $this->headers->hasCacheControlDirective('immutable');
        }

        /**
         * Returns true if the response must be revalidated by shared caches once it has become stale.
         *
         * This method indicates that the response must not be served stale by a
         * cache in any circumstance without first revalidating with the origin.
         * When present, the TTL of the response should not be overridden to be
         * greater than the value provided by the origin.
         *
         * @final
         */
        public function mustRevalidate(): bool
        {
            return $this->headers->hasCacheControlDirective('must-revalidate') || $this->headers->hasCacheControlDirective('proxy-revalidate');
        }
    }

    /** @internal */
    trait ResponseStatus
    {
        /**
         * Sets the response status code.
         *
         * If the status text is null it will be automatically populated for the known
         * status codes and left empty otherwise.
         *
         * @return $this
         *
         * @throws \InvalidArgumentException When the HTTP status code is not valid
         *
         * @final
         */
        public function setStatusCode(int $code, ?string $text = null): static
        {
            $this->statusCode = $code;
            if ($this->isInvalid()) {
                throw new \InvalidArgumentException(\sprintf('The HTTP status code "%s" is not valid.', $code));
            }

            $this->statusText = $text ?? self::$statusTexts[$code] ?? 'unknown status';

            return $this;
        }

        /**
         * Retrieves the status code for the current web response.
         *
         * @final
         */
        public function getStatusCode(): int
        {
            return $this->statusCode;
        }

        /**
         * Is response invalid?
         *
         * @see https://www.w3.org/Protocols/rfc2616/rfc2616-sec10.html
         *
         * @final
         */
        public function isInvalid(): bool
        {
            return $this->statusCode < 100 || $this->statusCode >= 600;
        }

        /**
         * Is response informative?
         *
         * @final
         */
        public function isInformational(): bool
        {
            return $this->statusCode >= 100 && $this->statusCode < 200;
        }

        /**
         * Is response successful?
         *
         * @final
         */
        public function isSuccessful(): bool
        {
            return $this->statusCode >= 200 && $this->statusCode < 300;
        }

        /**
         * Is the response a redirect?
         *
         * @final
         */
        public function isRedirection(): bool
        {
            return $this->statusCode >= 300 && $this->statusCode < 400;
        }

        /**
         * Is there a client error?
         *
         * @final
         */
        public function isClientError(): bool
        {
            return $this->statusCode >= 400 && $this->statusCode < 500;
        }

        /**
         * Was there a server side error?
         *
         * @final
         */
        public function isServerError(): bool
        {
            return $this->statusCode >= 500 && $this->statusCode < 600;
        }

        /**
         * Is the response OK?
         *
         * @final
         */
        public function isOk(): bool
        {
            return 200 === $this->statusCode;
        }

        /**
         * Is the response forbidden?
         *
         * @final
         */
        public function isForbidden(): bool
        {
            return 403 === $this->statusCode;
        }

        /**
         * Is the response a not found error?
         *
         * @final
         */
        public function isNotFound(): bool
        {
            return 404 === $this->statusCode;
        }

        /**
         * Is the response empty?
         *
         * @final
         */
        public function isEmpty(): bool
        {
            return \in_array($this->statusCode, [204, 304], true);
        }
    }
} elseif (!\defined('SYMFONY_RUST_ABI_1') && !\defined('SYMFONY_RUST_TRAITS_0')) {
    // An extension that is older than its constant supplies most of the traits.
    // The other files of this directory then declare the missing ones.
    \define('SYMFONY_RUST_TRAITS_0', true);
}
