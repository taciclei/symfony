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

use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Exception\ExpiredSignedUriException;
use Symfony\Component\HttpFoundation\Exception\LogicException;
use Symfony\Component\HttpFoundation\Exception\SignedUriException;
use Symfony\Component\HttpFoundation\Exception\UnsignedUriException;
use Symfony\Component\HttpFoundation\Exception\UnverifiedSignedUriException;

use function parse_url as parse_builtin_url;

/**
 * Signs URIs and checks their signature, with an optional expiration.
 *
 * @author Fabien Potencier <fabien@symfony.com>
 */
class UriSigner
{
    private const STATUS_VALID = 1;
    private const STATUS_INVALID = 2;
    private const STATUS_MISSING = 3;
    private const STATUS_EXPIRED = 4;

    private array $secrets;
    private ?\DateInterval $defaultExpiration;

    /**
     * @param string|non-empty-list<string> $secret              The secret, or a list of secrets to rotate it: the first one signs, all of them verify
     * @param string                        $hashParameter       Query string parameter to use
     * @param string                        $expirationParameter Query string parameter to use for expiration
     * @param \DateInterval|int|null        $defaultExpiration   The expiration applied when none is passed to sign(); an int is a number of seconds
     */
    public function __construct(
        #[\SensitiveParameter] string|array $secret,
        private string $hashParameter = '_hash',
        private string $expirationParameter = '_expiration',
        private ?ClockInterface $clock = null,
        \DateInterval|int|null $defaultExpiration = null,
    ) {
        $this->secrets = \is_array($secret) ? array_values($secret) : [$secret];

        if (!$this->secrets || \in_array('', $this->secrets, true)) {
            throw new \InvalidArgumentException('A non-empty secret is required.');
        }

        $this->defaultExpiration = \is_int($defaultExpiration) ? \DateInterval::createFromDateString("$defaultExpiration seconds") : $defaultExpiration;
    }

    /**
     * Signs a URI.
     *
     * The given URI is signed by adding the query string parameter
     * which value depends on the URI and the secret.
     *
     * @param \DateTimeInterface|\DateInterval|int|null $expiration The expiration for the given URI.
     *                                                              If $expiration is a \DateTimeInterface, it's expected to be the exact date + time.
     *                                                              If $expiration is a \DateInterval, the interval is added to "now" to get the date + time.
     *                                                              If $expiration is an int, it's expected to be a timestamp in seconds of the exact date + time.
     *                                                              If $expiration is null, the default expiration passed to the constructor is used.
     * @param string|null                               $version    A token bound to the URI's state (e.g. a user's password hash, to invalidate a reset link
     *                                                              when the password changes). It is folded into the signature and never exposed in the URI.
     *
     * The expiration is added as a query string parameter.
     */
    public function sign(string $uri, \DateTimeInterface|\DateInterval|int|null $expiration = null/* , #[\SensitiveParameter] ?string $version = null */): string
    {
        $version = 2 < \func_num_args() ? func_get_arg(2) : null;

        $expiration ??= $this->defaultExpiration;

        if (null === $expiration) {
            trigger_deprecation('symfony/http-foundation', '8.2', 'Not passing an expiration to "%s::sign()" is deprecated and will be required in 9.0; pass one explicitly, or set a default via the "$defaultExpiration" argument of "%s::__construct()".', self::class, self::class);
        }

        $url = parse_url($uri);
        $params = [];

        if (isset($url['query'])) {
            parse_str($url['query'], $params);
        }

        if (\defined('SYMFONY_RUST_ABI_1')) {
            static $direct;
            if ($direct && self::class === $this::class && \is_int($expiration) && isset($this->secrets, $this->hashParameter, $this->expirationParameter)) {
                $signed = symfony_rust_uri_signed([$url, $params, $this->secrets, $this->hashParameter, $this->expirationParameter, $expiration, $version]);
                if (null !== $signed) {
                    return $signed;
                }
            }

            // An expiration object and the functions of the namespace can enter user code.
            if (\is_object($expiration) || !symfony_rust_uri_builtin_query()) {
                $calls = [
                    'hash' => function () use (&$params) { return isset($params[$this->hashParameter]); },
                    'expiry' => function () use (&$params) { return isset($params[$this->expirationParameter]); },
                    'conflict' => fn ($property) => throw new LogicException(\sprintf('URI query parameter conflict: parameter name "%s" is reserved.', $this->$property)),
                    'expire' => function ($seconds) use (&$params, &$expiration) { $params[$this->expirationParameter] = $seconds ?? $this->getExpirationTime($expiration); },
                    'sign' => function () use (&$params, &$url, &$version) { $params[$this->hashParameter] = $this->computeHash($this->secrets[0], $this->buildUrl($url, $params), $version); },
                ];
                try {
                    symfony_rust_uri_sign([&$calls, &$expiration]);
                } finally {
                    $calls = [];
                }

                $signed = $this->buildUrl($url, $params);
                // Resolve the original PHP call sites before reusing the native query codec.
                $direct ??= symfony_rust_uri_builtin_query();

                return $signed;
            }
        }

        if (isset($params[$this->hashParameter])) {
            throw new LogicException(\sprintf('URI query parameter conflict: parameter name "%s" is reserved.', $this->hashParameter));
        }

        if (isset($params[$this->expirationParameter])) {
            throw new LogicException(\sprintf('URI query parameter conflict: parameter name "%s" is reserved.', $this->expirationParameter));
        }

        if (null !== $expiration) {
            $params[$this->expirationParameter] = $this->getExpirationTime($expiration);
        }

        $params[$this->hashParameter] = $this->computeHash($this->secrets[0], $this->buildUrl($url, $params), $version);

        // The original PHP call sites are resolved.
        if (\defined('SYMFONY_RUST_ABI_1')) {
            $direct = true;
        }

        return $this->buildUrl($url, $params);
    }

    /**
     * Checks that a URI contains the correct hash.
     * Also checks if the URI has not expired (If you used expiration during signing).
     *
     * @param string|null $version Expected "state" for the given URI
     */
    public function check(string $uri/* , #[\SensitiveParameter] ?string $version = null */): bool
    {
        $version = 1 < \func_num_args() ? func_get_arg(1) : null;

        return self::STATUS_VALID === $this->doVerify($uri, $version);
    }

    /**
     * @param string|null $version Expected "state" for the given URI
     */
    public function checkRequest(Request $request/* , #[\SensitiveParameter] ?string $version = null */): bool
    {
        $version = 1 < \func_num_args() ? func_get_arg(1) : null;

        return self::STATUS_VALID === $this->doVerify(self::normalize($request), $version);
    }

    /**
     * Verify a Request or string URI.
     *
     * @param string|null $version Expected "state" for the given URI
     *
     * @throws UnsignedUriException         If the URI is not signed
     * @throws UnverifiedSignedUriException If the signature is invalid
     * @throws ExpiredSignedUriException    If the URI has expired
     * @throws SignedUriException
     */
    public function verify(Request|string $uri/* , #[\SensitiveParameter] ?string $version = null */): void
    {
        $version = 1 < \func_num_args() ? func_get_arg(1) : null;

        $uri = self::normalize($uri);
        $status = $this->doVerify($uri, $version);

        match ($status) {
            self::STATUS_VALID => null,
            self::STATUS_INVALID => throw new UnverifiedSignedUriException(),
            self::STATUS_EXPIRED => throw new ExpiredSignedUriException(),
            default => throw new UnsignedUriException(),
        };
    }

    private function computeHash(#[\SensitiveParameter] string $secret, string $uri, #[\SensitiveParameter] ?string $version = null): string
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            static $builtin;
            if ($builtin ??= symfony_rust_uri_builtin_digest()) {
                return symfony_rust_uri_digest($secret, $uri, $version);
            }

            $uri = symfony_rust_uri_payload($uri, $version);
        } elseif (null !== $version) {
            // the version is folded into the signature without ever being exposed in the URI;
            // the NUL byte safely separates it from the URI, which can never contain one
            $uri .= "\0".$version;
        }

        return strtr(rtrim(base64_encode(hash_hmac('sha256', $uri, $secret, true)), '='), ['/' => '_', '+' => '-']);
    }

    private function buildUrl(array $url, array $params = []): string
    {
        ksort($params, \SORT_STRING);
        $url['query'] = http_build_query($params, '', '&');

        if (\defined('SYMFONY_RUST_ABI_1') && null !== $result = symfony_rust_uri_build($url)) {
            return $result;
        }

        $scheme = isset($url['scheme']) ? $url['scheme'].'://' : (isset($url['host']) ? '//' : '');
        $host = $url['host'] ?? '';
        $port = isset($url['port']) ? ':'.$url['port'] : '';
        $user = $url['user'] ?? '';
        $pass = isset($url['pass']) ? ':'.$url['pass'] : '';
        $pass = (isset($url['user']) || isset($url['pass'])) ? "$pass@" : '';
        $path = $url['path'] ?? '';
        $query = $url['query'] ? '?'.$url['query'] : '';
        $fragment = isset($url['fragment']) ? '#'.$url['fragment'] : '';

        return $scheme.$user.$pass.$host.$port.$path.$query.$fragment;
    }

    private function getExpirationTime(\DateTimeInterface|\DateInterval|int $expiration): string
    {
        if ($expiration instanceof \DateTimeInterface) {
            return $expiration->format('U');
        }

        if ($expiration instanceof \DateInterval) {
            return $this->now()->add($expiration)->format('U');
        }

        return (string) $expiration;
    }

    private function now(): \DateTimeImmutable
    {
        return $this->clock?->now() ?? \DateTimeImmutable::createFromTimestamp(time());
    }

    /**
     * @return self::STATUS_*
     */
    private function doVerify(string $uri, ?string $version): int
    {
        static $builtin;
        $params = [];
        // Read only the query until there is a signature to authenticate.
        if ($builtin ??= \defined('SYMFONY_RUST_ABI_1') && symfony_rust_uri_builtin_parser()) {
            $query = parse_builtin_url($uri, \PHP_URL_QUERY);
            if (\is_string($query)) {
                @parse_str($query, $params);
            }
        } else {
            $url = parse_url($uri);
            if (isset($url['query'])) {
                @parse_str($url['query'], $params);
            }
        }

        if (!\is_string($hash = $params[$this->hashParameter] ?? null) || '' === $hash) {
            return self::STATUS_MISSING;
        }

        if ($builtin) {
            $url = parse_builtin_url($uri);
            // A custom parse_str() can keep a reference to the query field.
            $url['query'] = &$query;
        }

        if (\defined('SYMFONY_RUST_ABI_1')) {
            static $anyMode, $direct;
            if ($direct && self::class === $this::class && isset($this->secrets, $this->expirationParameter)) {
                static $fresh = static fn (#[\SensitiveParameter] self $signer, $expiration) => $signer->now()->getTimestamp() < $expiration;
                $status = symfony_rust_uri_verify([$url, $params, $this->secrets, $this->hashParameter, $this->expirationParameter, $version, $this, $fresh]);
                if (0 !== $status) {
                    return $status;
                }
            }

            // The clock and the functions of the namespace can enter user code.
            if (isset($this->clock) || !$builtin || !symfony_rust_uri_builtin_query() || \function_exists(__NAMESPACE__.'\array_any')) {
                // Keep the original trim and translation call sites stable under OPcache.
                static $translate = static fn (#[\SensitiveParameter] &$hash) => strtr(rtrim($hash, '='), ['/' => '_', '+' => '-']);
                $unsignedUri = null;
                $calls = [
                    'prepare' => function () use (&$params, &$url, &$unsignedUri, &$hash, $translate) {
                        unset($params[$this->hashParameter]);
                        $unsignedUri = $this->buildUrl($url, $params);
                        $hash = $translate($hash);
                    },
                    'candidates' => function () use (&$unsignedUri, &$version, &$hash) {
                        return [$this->secrets, fn (#[\SensitiveParameter] $secret) => hash_equals($this->computeHash($secret, $unsignedUri, $version), $hash)];
                    },
                    'any' => function () use (&$unsignedUri, &$version, &$hash) {
                        return array_any($this->secrets, fn ($secret) => hash_equals($this->computeHash($secret, $unsignedUri, $version), $hash));
                    },
                    'expiration' => function () use (&$params) { return $params[$this->expirationParameter] ?? null; },
                    'fresh' => fn ($expiration) => $this->now()->getTimestamp() < $expiration,
                ];
                try {
                    $status = symfony_rust_uri_verify([&$calls, &$hash, &$anyMode]);
                } finally {
                    $calls = [];
                }
                if (self::STATUS_VALID === $status || self::STATUS_EXPIRED === $status) {
                    $direct ??= $builtin && $anyMode && symfony_rust_uri_builtin_query();
                }

                return $status;
            }
        }

        unset($params[$this->hashParameter]);
        $unsignedUri = $this->buildUrl($url, $params);
        $hash = strtr(rtrim($hash, '='), ['/' => '_', '+' => '-']);

        if (!array_any($this->secrets, fn ($secret) => hash_equals($this->computeHash($secret, $unsignedUri, $version), $hash))) {
            return self::STATUS_INVALID;
        }

        if (\defined('SYMFONY_RUST_ABI_1')) {
            $direct = true;
        }

        if (null === $expiration = $params[$this->expirationParameter] ?? null) {
            return self::STATUS_VALID;
        }

        if ($this->now()->getTimestamp() < $expiration) {
            return self::STATUS_VALID;
        }

        return self::STATUS_EXPIRED;
    }

    private static function normalize(Request|string $uri): string
    {
        if ($uri instanceof Request) {
            $qs = $uri->server->get('QUERY_STRING');
            if (\defined('SYMFONY_RUST_ABI_1') && (null === $qs || \is_string($qs))) {
                return symfony_rust_uri_request($uri, $qs);
            }

            $qs = $qs ? '?'.$qs : '';
            $uri = $uri->getSchemeAndHttpHost().$uri->getBaseUrl().$uri->getPathInfo().$qs;
        }

        return $uri;
    }
}
