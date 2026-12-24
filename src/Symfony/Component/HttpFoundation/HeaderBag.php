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
use Symfony\Component\HttpFoundation\Internal\HeaderBagConstructor;

use function symfony_rust_header_drop as dropHeader;
use function symfony_rust_header_exists as headerExists;
use function symfony_rust_header_first as firstHeader;
use function symfony_rust_header_includes as headerIncludes;
use function symfony_rust_header_values as headerValues;
use function symfony_rust_header_write_key as headerWriteKey;
use function symfony_rust_render_text as renderText;
use function symfony_rust_response_change as changeResponse;
use function symfony_rust_response_date_input as responseDateInput;

if (!\defined('SYMFONY_RUST_ABI_1') || !trait_exists(CacheControlMethods::class, false)) {
    require_once __DIR__.'/Internal/CacheControlMethods.php';
}

if (!\defined('SYMFONY_RUST_ABI_1') || !trait_exists(HeaderBagConstructor::class, false)) {
    require_once __DIR__.'/Internal/HeaderBagConstructor.php';
}

/**
 * HeaderBag is a container for HTTP headers.
 *
 * @author Fabien Potencier <fabien@symfony.com>
 *
 * @implements \IteratorAggregate<string, list<string|null>>
 */
class HeaderBag implements \IteratorAggregate, \Countable, \Stringable
{
    use CacheControlMethods;
    use HeaderBagConstructor;

    private const DIRECTIVE_MAP = 'cacheControl';

    protected const UPPER = '_ABCDEFGHIJKLMNOPQRSTUVWXYZ';
    protected const LOWER = '-abcdefghijklmnopqrstuvwxyz';

    /**
     * @var array<list<string|null>>
     */
    protected array $headers = [];
    protected array $cacheControl = [];

    private function initializeHeadersScoped(array $headers, ?array $normalized): void
    {
        if (null === $normalized) {
            symfony_rust_header_add($this, $headers);

            return;
        }

        $this->headers = $normalized;
        if (isset($normalized['cache-control'])) {
            $this->cacheControl = $this->parseCacheControl($normalized['cache-control'][0]);
        }
    }

    /**
     * Returns the headers as a string.
     */
    public function __toString(): string
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            if (null !== $lines = renderText($this, 'headers')) {
                return $lines;
            }

            return symfony_rust_header_string($this, static function ($values) {
                foreach ($values as $key => $value) {
                    yield $key => $value;
                }
            });
        }

        if (!$headers = $this->all()) {
            return '';
        }

        ksort($headers);
        $max = max(array_map('strlen', array_keys($headers))) + 1;
        $content = '';
        foreach ($headers as $name => $values) {
            $name = ucwords($name, '-');
            foreach ($values as $value) {
                $content .= \sprintf("%-{$max}s %s\r\n", $name.':', $value);
            }
        }

        return $content;
    }

    /**
     * Returns the headers.
     *
     * @param string|null $key The name of the headers to return or null to get them all
     *
     * @return ($key is null ? array<list<string|null>> : list<string|null>)
     */
    public function all(?string $key = null): array
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            if (null === $key && self::class === $this::class) {
                return $this->headers;
            }

            if (null !== $values = headerValues($this, $key)) {
                return $values;
            }

            return symfony_rust_header_all($key, fn () => $this->headers, fn ($key) => $this->headers[$key] ?? []);
        }

        if (null !== $key) {
            return $this->headers[strtr($key, self::UPPER, self::LOWER)] ?? [];
        }

        return $this->headers;
    }

    /**
     * Returns the parameter keys.
     *
     * @return string[]
     */
    public function keys(): array
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            return symfony_rust_header_keys($this);
        }

        return array_map(strval(...), array_keys($this->all()));
    }

    /**
     * Replaces the current HTTP headers by a new set.
     */
    public function replace(array $headers = []): void
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            symfony_rust_header_replace($this, $headers, [
                'headers' => fn () => $this->headers = [],
                'cache' => fn () => $this->cacheControl = [],
            ]);

            return;
        }

        $this->headers = [];
        $this->cacheControl = [];
        $this->add($headers);
    }

    /**
     * Adds new headers the current HTTP headers set.
     */
    public function add(array $headers): void
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            symfony_rust_header_add($this, $headers);

            return;
        }

        foreach ($headers as $key => $values) {
            $this->set($key, $values);
        }
    }

    /**
     * Returns the first header by name or the default one.
     */
    public function get(string $key, ?string $default = null): ?string
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            if (false !== $value = firstHeader($this, $key, $default)) {
                return $value;
            }

            return symfony_rust_header_get($this, $key, $default);
        }

        $headers = $this->all($key);

        if (!$headers) {
            return $default;
        }

        if (null === $headers[0]) {
            return null;
        }

        return $headers[0];
    }

    /**
     * Sets a header by name.
     *
     * @param string|string[]|null $values  The value or an array of values
     * @param bool                 $replace Whether to replace the actual value or not (true by default)
     */
    public function set(string $key, string|array|null $values, bool $replace = true): void
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            $list = \is_array($values);
            if ($replace && self::class === static::class && null !== $name = headerWriteKey($key)) {
                $this->headers[$name] = $list ? array_values($values) : [$values];

                return;
            }

            symfony_rust_header_set($key, $values, $replace, [
                'isset' => fn ($key) => isset($this->headers[$key]),
                'put' => fn ($key, $values) => $this->headers[$key] = $values,
                'read' => fn ($key) => $this->headers[$key],
                'append' => fn ($key, $value) => $this->headers[$key][] = $value,
                'parse' => $this->parseCacheControl(...),
                'cache' => fn ($cache) => $this->cacheControl = $cache,
            ]);

            return;
        }

        $key = strtr($key, self::UPPER, self::LOWER);

        if (\is_array($values)) {
            $values = array_values($values);

            if ($replace || !isset($this->headers[$key])) {
                $this->headers[$key] = $values;
            } else {
                $this->headers[$key] = array_merge($this->headers[$key], $values);
            }
        } else {
            if ($replace || !isset($this->headers[$key])) {
                $this->headers[$key] = [$values];
            } else {
                $this->headers[$key][] = $values;
            }
        }

        if ('cache-control' === $key) {
            $this->cacheControl = $this->parseCacheControl(implode(', ', $this->headers[$key]));
        }
    }

    /**
     * Returns true if the HTTP header is defined.
     */
    public function has(string $key): bool
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            if (null !== $present = headerExists($this, $key)) {
                return $present;
            }

            return symfony_rust_header_has($this, $key);
        }

        return \array_key_exists(strtr($key, self::UPPER, self::LOWER), $this->all());
    }

    /**
     * Returns true if the given HTTP header contains the given value.
     */
    public function contains(string $key, string $value): bool
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            if (null !== $found = headerIncludes($this, $key, $value)) {
                return $found;
            }

            return symfony_rust_header_contains($this, $key, $value);
        }

        return \in_array($value, $this->all($key), true);
    }

    /**
     * Removes a header.
     */
    public function remove(string $key): void
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            if (dropHeader($this, $key)) {
                return;
            }

            symfony_rust_header_remove($key, function ($key) {
                unset($this->headers[$key]);
            }, fn () => $this->cacheControl = []);

            return;
        }

        $key = strtr($key, self::UPPER, self::LOWER);

        unset($this->headers[$key]);

        if ('cache-control' === $key) {
            $this->cacheControl = [];
        }
    }

    /**
     * Returns the HTTP header value converted to a date.
     *
     * @throws \RuntimeException When the HTTP header is not parseable
     */
    public function getDate(string $key, ?\DateTimeInterface $default = null): ?\DateTimeImmutable
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            if (null !== $input = responseDateInput($this, $key)) {
                $date = \DateTimeImmutable::createFromFormat('!j M Y H:i:s O', $input);
                if (false !== $date) {
                    return $date;
                }
            }

            return symfony_rust_header_date($this, $key, $default, self::parseHttpDate(...), static fn ($value) => throw new \RuntimeException(\sprintf('The "%s" HTTP header is not parseable (%s).', $key, $value)));
        }

        if (null === $value = $this->get($key)) {
            return null !== $default ? \DateTimeImmutable::createFromInterface($default) : null;
        }

        if (null === $date = self::parseHttpDate($value)) {
            throw new \RuntimeException(\sprintf('The "%s" HTTP header is not parseable (%s).', $key, $value));
        }

        return $date;
    }

    /**
     * Adds a custom Cache-Control directive.
     */
    public function addCacheControlDirective(string $key, bool|string $value = true): void
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            if (changeResponse($this, $key, $value)) {
                return;
            }

            symfony_rust_header_cache_change($this, fn () => $this->cacheControl[$key] = $value, $this->getCacheControlHeader(...));

            return;
        }

        $this->cacheControl[$key] = $value;

        $this->set('Cache-Control', $this->getCacheControlHeader());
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
            return symfony_rust_parameter_has($key, fn () => $this->cacheControl);
        }

        return \array_key_exists($key, $this->cacheControl);
    }

    /**
     * Removes a Cache-Control directive.
     */
    public function removeCacheControlDirective(string $key): void
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            if (changeResponse($this, $key, null)) {
                return;
            }

            symfony_rust_header_cache_change($this, function () use ($key) {
                unset($this->cacheControl[$key]);
            }, $this->getCacheControlHeader(...));

            return;
        }

        unset($this->cacheControl[$key]);

        $this->set('Cache-Control', $this->getCacheControlHeader());
    }

    /**
     * Returns an iterator for headers.
     *
     * @return \ArrayIterator<string, list<string|null>>
     */
    public function getIterator(): \ArrayIterator
    {
        return new
            /** @extends \ArrayIterator<string, list<string|null>> */
            class($this->headers) extends \ArrayIterator {
                public function key(): string
                {
                    return (string) parent::key();
                }
            };
    }

    /**
     * Returns the number of headers.
     */
    public function count(): int
    {
        return \count($this->headers);
    }

    protected function getCacheControlHeader(): string
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            return symfony_rust_header_cache_string(fn () => ksort($this->cacheControl), fn () => $this->cacheControl);
        }

        ksort($this->cacheControl);

        return HeaderUtils::toString($this->cacheControl, ',');
    }

    /**
     * Parses a Cache-Control HTTP header.
     */
    protected function parseCacheControl(string $header): array
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            return symfony_rust_header_cache_parse($header);
        }

        // Fast path for plain tokens: no quotes, no escapes, no whitespace but spaces, at most one "=" per directive
        if (!preg_match('/[^\x20-\x7E]|["\\\\]|=[^,=]*+=/', $header)) {
            $directives = [];
            foreach (explode(',', $header) as $directive) {
                $directive = explode('=', $directive, 2);
                $name = strtolower(trim($directive[0]));

                if (isset($directive[1])) {
                    $directives[$name] = trim($directive[1]);
                } elseif ('' !== $name) {
                    $directives[$name] = true;
                }
            }

            return $directives;
        }

        $parts = HeaderUtils::split($header, ',=');

        return HeaderUtils::combine($parts);
    }

    /**
     * Parses a date in one of the three formats of RFC 9110 Section 5.6.7, in any letter case.
     *
     * As with \DATE_RFC2822, IMF-fixdate also accepts one-digit days and hours, zone abbreviations and numeric offsets.
     */
    private static function parseHttpDate(string $value): ?\DateTimeImmutable
    {
        if (\defined('SYMFONY_RUST_ABI_1')) {
            return symfony_rust_header_date_parse($value, static function ($pattern, $value) {
                $result = preg_match($pattern, $value, $matches);

                return [$result, $matches];
            }, static fn () => (int) (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y'));
        }

        $value = trim($value);

        if (preg_match('/^([a-z]{3}), (\d{1,2}) ([a-z]{3}) (\d{4}) (\d{1,2}:\d\d:\d\d) ([a-z]+|[+-]\d{4})$/i', $value, $m)) {
            [, $weekday, $day, $month, $year, $time, $zone] = $m;
        } elseif (preg_match('/^([a-z]{6,9}), (\d\d)-([a-z]{3})-(\d\d) (\d\d:\d\d:\d\d) ([a-z]+|[+-]\d{4})$/i', $value, $m)) {
            [, $weekday, $day, $month, $year, $time, $zone] = $m;

            // a two-digit year that is more than 50 years in the future is in the past century
            $year = (int) $year + 100 * intdiv($currentYear = (int) (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y'), 100);
            $year -= $year > $currentYear + 50 ? 100 : 0;
        } elseif (preg_match('/^([a-z]{3}) ([a-z]{3}) ([ \d]\d) (\d\d:\d\d:\d\d) (\d{4})$/i', $value, $m)) {
            [, $weekday, $month, $day, $time, $year] = $m;
            $zone = 'GMT';
        } else {
            return null;
        }

        if (false === $date = \DateTimeImmutable::createFromFormat('!j M Y H:i:s O', \sprintf('%d %s %d %s %s', $day, $month, $year, $time, $zone))) {
            return null;
        }

        // reject out of range days or times, which PHP reports as warnings, and weekday names that don't match the date
        if (false !== \DateTimeImmutable::getLastErrors() || 0 !== strcasecmp($weekday, $date->format(3 < \strlen($weekday) ? 'l' : 'D'))) {
            return null;
        }

        return $date;
    }
}
