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

use Symfony\Component\HttpFoundation\Internal\CacheControlMethods;

use function symfony_rust_header_drop as dropHeader;
use function symfony_rust_header_values as headerValues;
use function symfony_rust_parameter_contains as containsDirective;
use function symfony_rust_response_case as preserveCase;
use function symfony_rust_response_initial as initialHeaders;
use function symfony_rust_response_write as writeHeader;

if (!\defined('SYMFONY_RUST_ABI_1') || !trait_exists(CacheControlMethods::class, false)) {
    require_once __DIR__.'/Internal/CacheControlMethods.php';
}

/**
 * ResponseHeaderBag is a container for Response HTTP headers.
 *
 * @author Fabien Potencier <fabien@symfony.com>
 */
class ResponseHeaderBag extends HeaderBag
{
    use CacheControlMethods;

    public const COOKIES_FLAT = 'flat';
    public const COOKIES_ARRAY = 'array';

    public const DISPOSITION_ATTACHMENT = 'attachment';
    public const DISPOSITION_INLINE = 'inline';

    private const DIRECTIVE_MAP = 'computedCacheControl';
    private const LOWERCASE_TOKEN_CHARS = '!#$%&\'*-.^_`|~0123456789abcdefghijklmnopqrstuvwxyz';
    private const TOKEN_CHARS = self::LOWERCASE_TOKEN_CHARS.'ABCDEFGHIJKLMNOPQRSTUVWXYZ';
    private const DEFAULT_CACHE_CONTROL = [
        'no-cache, private' => ['no-cache' => true, 'private' => true],
        'private, must-revalidate' => ['private' => true, 'must-revalidate' => true],
    ];

    protected array $computedCacheControl = [];
    protected array $cookies = [];
    protected array $headerNames = [];

    /**
     * The last sorted directives made of tokens only, and their header.
     */
    private array $tokenCacheControl = [[], ''];

    public function __construct(array $headers = [])
    {
        if (\defined('SYMFONY_RUST_ABI_1') && null !== $initial = initialHeaders($this, $headers)) {
            [$this->headers, $this->headerNames, $computed] = $initial;
            if (isset($initial[3])) {
                $this->cacheControl = $initial[3];
                $this->tokenCacheControl = [$initial[3], $initial[4]];
                $this->computedCacheControl = $computed;
            } else {
                $this->computedCacheControl = self::DEFAULT_CACHE_CONTROL[$computed];
            }

            // Date stays last so the namespace clock sees the initialized bag.
            if (!isset($this->headers['date'])) {
                $this->initDate();
            }

            return;
        }

        parent::__construct($headers);

        if (\defined('SYMFONY_RUST_ABI_1')) {
            symfony_rust_response_init($this, [
                'has_cache' => fn () => isset($this->headers['cache-control']),
                'has_date' => fn () => isset($this->headers['date']),
                'date' => $this->initDate(...),
            ]);

            return;
        }

        if (!isset($this->headers['cache-control'])) {
            $this->set('Cache-Control', '');
        }

        /* RFC2616 - 14.18 says all Responses need to have a Date */
        if (!isset($this->headers['date'])) {
            $this->initDate();
        }
    }

    /**
     * Returns the headers, with original capitalizations.
     */
    public function allPreserveCase(): array
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            if (null !== $headers = preserveCase($this, false)) {
                return $headers;
            }

            return symfony_rust_response_preserve($this, fn ($name) => $this->headerNames[$name] ?? $name);
        }

        $headers = [];
        foreach ($this->all() as $name => $value) {
            $headers[$this->headerNames[$name] ?? $name] = $value;
        }

        return $headers;
    }

    public function allPreserveCaseWithoutCookies(): array
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            if (null !== $headers = preserveCase($this, true)) {
                return $headers;
            }

            return symfony_rust_response_without_cookies($this, [
                'isset' => fn () => isset($this->headerNames['set-cookie']),
                'name' => fn () => $this->headerNames['set-cookie'],
                'remove' => static function (&$headers, $name) {
                    unset($headers[$name]);
                },
            ]);
        }

        $headers = $this->allPreserveCase();
        if (isset($this->headerNames['set-cookie'])) {
            unset($headers[$this->headerNames['set-cookie']]);
        }

        return $headers;
    }

    public function replace(array $headers = []): void
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            symfony_rust_response_replace($this, $headers, [
                'names' => fn () => $this->headerNames = [],
                'cookies' => fn () => $this->cookies = [],
                'computed' => fn () => $this->computedCacheControl = [],
                'parent' => parent::replace(...),
                'has_cache' => fn () => isset($this->headers['cache-control']),
                'has_date' => fn () => isset($this->headers['date']),
                'date' => $this->initDate(...),
            ]);

            return;
        }

        $this->headerNames = [];
        $this->cookies = [];
        $this->computedCacheControl = [];

        parent::replace($headers);

        if (!isset($this->headers['cache-control'])) {
            $this->set('Cache-Control', '');
        }

        if (!isset($this->headers['date'])) {
            $this->initDate();
        }
    }

    public function all(?string $key = null): array
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            if (null !== $values = headerValues($this, $key)) {
                return $values;
            }

            return symfony_rust_response_all($this, $key, [
                'parent' => parent::all(...),
                'append' => static function (&$headers, $value) {
                    $headers['set-cookie'][] = $value;
                },
            ]);
        }

        $headers = parent::all();

        if (null !== $key) {
            $key = strtr($key, self::UPPER, self::LOWER);

            return 'set-cookie' !== $key ? $headers[$key] ?? [] : array_map('strval', $this->getCookies());
        }

        foreach ($this->getCookies() as $cookie) {
            $headers['set-cookie'][] = (string) $cookie;
        }

        return $headers;
    }

    public function set(string $key, string|array|null $values, bool $replace = true): void
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            $list = \is_array($values);
            if ((!$list || $replace) && self::class === $this::class && null !== $field = symfony_rust_response_field($key, true)) {
                $this->headerNames[$field] = $key;
                if ($list) {
                    $this->headers[$field] = array_values($values);
                } elseif ($replace || !isset($this->headers[$field])) {
                    $this->headers[$field] = [$values];
                } else {
                    $this->headers[$field][] = $values;
                }

                return;
            }

            if ($replace && writeHeader($this, $key, $values)) {
                return;
            }

            symfony_rust_response_set($this, $key, $values, $replace, [
                'clear_cookies' => fn () => $this->cookies = [],
                'name' => fn ($unique, $name) => $this->headerNames[$unique] = $name,
                'parent' => parent::set(...),
                'compute' => $this->computeCacheControlValue(...),
                'stored' => fn () => $this->headers['cache-control'],
                'cache' => fn () => $this->cacheControl,
                'parse' => $this->parseCacheControl(...),
                'computed' => fn ($cache) => $this->computedCacheControl = $cache,
                'header' => function ($header) {
                    $this->headers['cache-control'] = [$header];
                    $this->headerNames['cache-control'] = 'Cache-Control';
                },
            ]);

            return;
        }

        $uniqueKey = strtr($key, self::UPPER, self::LOWER);

        if ('set-cookie' === $uniqueKey) {
            if ($replace) {
                $this->cookies = [];
            }
            foreach ((array) $values as $cookie) {
                $this->setCookie(Cookie::fromString($cookie));
            }
            $this->headerNames[$uniqueKey] = $key;

            return;
        }

        $this->headerNames[$uniqueKey] = $key;

        parent::set($key, $values, $replace);

        // ensure the cache-control header has sensible defaults
        if (\in_array($uniqueKey, ['cache-control', 'etag', 'last-modified', 'expires'], true) && '' !== $computed = $this->computeCacheControlValue()) {
            // parent::set() already parsed the header if it holds the computed value
            $this->computedCacheControl = 'cache-control' === $uniqueKey && [$computed] === $this->headers['cache-control'] ? $this->cacheControl : $this->parseCacheControl($computed);
            $this->headers['cache-control'] = [$computed];
            $this->headerNames['cache-control'] = 'Cache-Control';
        }
    }

    public function remove(string $key): void
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            if (dropHeader($this, $key)) {
                return;
            }

            symfony_rust_response_remove($key, [
                'name' => function ($name) {
                    unset($this->headerNames[$name]);
                },
                'cookies' => fn () => $this->cookies = [],
                'parent' => parent::remove(...),
                'computed' => fn () => $this->computedCacheControl = [],
                'date' => $this->initDate(...),
            ]);

            return;
        }

        $uniqueKey = strtr($key, self::UPPER, self::LOWER);
        unset($this->headerNames[$uniqueKey]);

        if ('set-cookie' === $uniqueKey) {
            $this->cookies = [];

            return;
        }

        parent::remove($key);

        if ('cache-control' === $uniqueKey) {
            $this->computedCacheControl = [];
        }

        if ('date' === $uniqueKey) {
            $this->initDate();
        }
    }

    private function readDirectiveValue(string $map, string $key): mixed
    {
        // Read the map before the offset. Tracing JIT can skip a subclass getter after warmup.
        return ($this->{$map} ?? [])[$key] ?? null;
    }

    private function readDirectiveScoped(string $key, bool $presence): mixed
    {
        if (!$presence) {
            return $this->readDirectiveValue(self::DIRECTIVE_MAP, $key);
        }

        if (\defined('SYMFONY_RUST_ABI_1')) {
            return containsDirective($this->computedCacheControl, $key);
        }

        return \array_key_exists($key, $this->computedCacheControl);
    }

    public function setCookie(Cookie $cookie): void
    {
        $this->cookies[$cookie->getDomain() ?? ''][$cookie->getPath()][$cookie->getName()] = $cookie;
        $this->headerNames['set-cookie'] = 'Set-Cookie';
    }

    /**
     * Removes a cookie from the array, but does not unset it in the browser.
     */
    public function removeCookie(string $name, ?string $path = '/', ?string $domain = null): void
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            symfony_rust_response_cookie_remove($name, $path, $domain, [
                'remove' => function ($domain, $path, $name) {
                    unset($this->cookies[$domain][$path][$name]);
                },
                'empty_path' => fn ($domain, $path) => empty($this->cookies[$domain][$path]),
                'path' => function ($domain, $path) {
                    unset($this->cookies[$domain][$path]);
                },
                'empty_domain' => fn ($domain) => empty($this->cookies[$domain]),
                'domain' => function ($domain) {
                    unset($this->cookies[$domain]);
                },
                'cookies' => fn () => $this->cookies,
                'name' => function () {
                    unset($this->headerNames['set-cookie']);
                },
            ]);

            return;
        }

        $path ??= '/';

        unset($this->cookies[$domain ?? ''][$path][$name]);

        if (empty($this->cookies[$domain ?? ''][$path])) {
            unset($this->cookies[$domain ?? ''][$path]);

            if (empty($this->cookies[$domain ?? ''])) {
                unset($this->cookies[$domain ?? '']);
            }
        }

        if (!$this->cookies) {
            unset($this->headerNames['set-cookie']);
        }
    }

    /**
     * Returns an array with all cookies.
     *
     * @return ($format is self::COOKIES_ARRAY ? array<array<array<Cookie>>> : list<Cookie>)
     *
     * @throws \InvalidArgumentException When the $format is invalid
     */
    public function getCookies(string $format = self::COOKIES_FLAT): array
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            if (self::COOKIES_FLAT === $format && self::class === $this::class && !$this->cookies) {
                return [];
            }

            return symfony_rust_response_cookies($format, fn () => $this->cookies, static fn () => throw new \InvalidArgumentException(\sprintf('Format "%s" invalid (%s).', $format, implode(', ', [self::COOKIES_FLAT, self::COOKIES_ARRAY]))), static function ($values) {
                foreach ($values as $key => $value) {
                    yield $key => $value;
                }
            });
        }

        if (!\in_array($format, [self::COOKIES_FLAT, self::COOKIES_ARRAY], true)) {
            throw new \InvalidArgumentException(\sprintf('Format "%s" invalid (%s).', $format, implode(', ', [self::COOKIES_FLAT, self::COOKIES_ARRAY])));
        }

        if (self::COOKIES_ARRAY === $format) {
            return $this->cookies;
        }

        $flattenedCookies = [];
        foreach ($this->cookies as $path) {
            foreach ($path as $cookies) {
                foreach ($cookies as $cookie) {
                    $flattenedCookies[] = $cookie;
                }
            }
        }

        return $flattenedCookies;
    }

    /**
     * Clears a cookie in the browser.
     */
    public function clearCookie(string $name, ?string $path = '/', ?string $domain = null, bool $secure = false, bool $httpOnly = true, ?string $sameSite = null, bool $partitioned = false): void
    {
        $this->setCookie(new Cookie($name, null, 1, $path, $domain, $secure, $httpOnly, false, $sameSite, $partitioned));
    }

    /**
     * @see HeaderUtils::makeDisposition()
     */
    public function makeDisposition(string $disposition, string $filename, string $filenameFallback = ''): string
    {
        return HeaderUtils::makeDisposition($disposition, $filename, $filenameFallback);
    }

    /**
     * Returns the calculated value of the cache-control header.
     *
     * This considers several other headers and calculates or modifies the
     * cache-control header to a sensible, conservative value.
     */
    protected function computeCacheControlValue(): string
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            return symfony_rust_response_cache_compute([
                'cache' => fn () => $this->cacheControl,
                'header' => fn ($name) => \array_key_exists($name, $this->headers),
                'format' => $this->getCacheControlHeader(...),
                'directive' => fn ($name) => isset($this->cacheControl[$name]),
            ]);
        }

        if (!$this->cacheControl) {
            if (\array_key_exists('last-modified', $this->headers) || \array_key_exists('expires', $this->headers)) {
                return 'private, must-revalidate'; // allows for heuristic expiration (RFC 7234 Section 4.2.2) in the case of "Last-Modified"
            }

            // conservative by default
            return 'no-cache, private';
        }

        $header = $this->getCacheControlHeader();
        if (isset($this->cacheControl['public']) || isset($this->cacheControl['private'])) {
            return $header;
        }

        // public if s-maxage is defined, private otherwise
        if (!isset($this->cacheControl['s-maxage'])) {
            return $header.', private';
        }

        return $header;
    }

    protected function getCacheControlHeader(): string
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            return symfony_rust_response_cache_string([
                'cache' => fn () => $this->cacheControl,
                'token' => fn ($index) => $this->tokenCacheControl[$index],
                'sort' => fn () => ksort($this->cacheControl),
                'save' => fn ($cache) => $this->tokenCacheControl = $cache,
                'parent' => parent::getCacheControlHeader(...),
            ]);
        }

        if ($this->cacheControl === $this->tokenCacheControl[0]) {
            return $this->tokenCacheControl[1];
        }

        ksort($this->cacheControl);
        $header = '';

        foreach ($this->cacheControl as $name => $value) {
            // Lowercase names and values made of token chars are written as is and parse back to themselves
            if ('' === $name || \strlen($name) !== strspn($name, self::LOWERCASE_TOKEN_CHARS) || true !== $value && (!\is_string($value) || '' === $value || \strlen($value) !== strspn($value, self::TOKEN_CHARS))) {
                return parent::getCacheControlHeader();
            }

            $header .= ', '.(true === $value ? $name : $name.'='.$value);
        }

        $this->tokenCacheControl = [$this->cacheControl, $header = substr($header, 2)];

        return $header;
    }

    protected function parseCacheControl(string $header): array
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            return symfony_rust_response_cache_parse($header, [
                'token' => fn () => $this->tokenCacheControl,
                'private' => static function (&$directives) {
                    $directives['private'] = true;
                },
                'defaults' => self::DEFAULT_CACHE_CONTROL,
                'parent' => parent::parseCacheControl(...),
            ]);
        }

        [$directives, $tokenHeader] = $this->tokenCacheControl;

        if ($header === $tokenHeader) {
            return $directives;
        }

        if ($header === $tokenHeader.', private') {
            $directives['private'] = true;

            return $directives;
        }

        return self::DEFAULT_CACHE_CONTROL[$header] ?? parent::parseCacheControl($header);
    }

    private function initDate(): void
    {
        $this->set('Date', gmdate('D, d M Y H:i:s').' GMT');
    }
}
