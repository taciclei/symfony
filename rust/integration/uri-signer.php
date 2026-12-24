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

$cli = 'cli' === \PHP_SAPI;
$loader = require $cli && isset($argv[2]) ? $argv[2] : \dirname(__DIR__, 2).'/vendor/autoload.php';
$case = $cli ? $argv[1] : $_SERVER['HTTP_X_CASE'];
$events = $routes = $result = [];
$error = null;
$failure = new \LogicException('URI operation failed.');

function uriEvent(string $name, mixed $value = null): void
{
    $GLOBALS['events'][] = [$name, $value];
    foreach (debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
        if (\in_array($frame['function'], ['symfony_rust_uri_secrets', 'symfony_rust_uri_sign', 'symfony_rust_uri_verify', 'symfony_rust_uri_request'], true)) {
            $GLOBALS['routes'][$frame['function']] = true;
        }
    }
    if ($name.'-error' === $GLOBALS['case']) {
        throw $GLOBALS['failure'];
    }
}

final class UriProbeClock implements ClockInterface
{
    public int $now = 100;

    public function now(): \DateTimeImmutable
    {
        uriEvent('clock', $this->now);

        return \DateTimeImmutable::createFromTimestamp($this->now);
    }
}

function installUriHash(): void
{
    function hash_hmac($algorithm, $payload, #[\SensitiveParameter] $key, $raw)
    {
        uriEvent('hash', [$algorithm, bin2hex($payload), $raw, 'first' === $key]);
        if ('rotate-reference' === $GLOBALS['case']) {
            $GLOBALS['next'] = 'old';
        }

        return ('hash_hmac')($algorithm, $payload, $key, $raw);
    }

    function hash_equals($known, $input)
    {
        uriEvent('compare', [$known, $input]);

        return ('hash_equals')($known, $input);
    }
}

function installUriAny(): void
{
    function array_any(&$secrets, $test)
    {
        uriEvent('any', \count($secrets));
        $GLOBALS['saved'] = $test;
        $secrets[] = 'added';

        return $test('old');
    }
}

function installUriCodecs(): void
{
    function parse_url($uri)
    {
        uriEvent('parse', $uri);
        $url = ('parse_url')($uri);
        if ('mixed' === $GLOBALS['case']) {
            $url['path'] = new class implements \Stringable {
                public function __toString(): string
                {
                    uriEvent('string');

                    return '/converted';
                }
            };
        }

        return $url;
    }

    function parse_str(&$query, &$params)
    {
        uriEvent('query', [$query, (bool) (error_reporting() & \E_WARNING)]);
        ('parse_str')($query, $params);
        $GLOBALS['params'] = &$params;
    }

    function ksort(&$params, $flags)
    {
        uriEvent('sort', [array_keys($params), $flags]);

        return ('ksort')($params, $flags);
    }

    function http_build_query($params, $prefix, $separator)
    {
        uriEvent('encode', [array_keys($params), $prefix, $separator]);

        return ('http_build_query')($params, $prefix, $separator);
    }
}

function installUriTranslation(): void
{
    function rtrim($input, $chars)
    {
        uriEvent('trim', $chars);

        return ('rtrim')($input, $chars);
    }

    function strtr($input, $map)
    {
        uriEvent('translate', $map);

        return ('strtr')($input, $map);
    }
}

class UriProbeRequest extends Request
{
    public function getSchemeAndHttpHost(): string
    {
        uriEvent('authority');

        return 'https://host';
    }

    public function getBaseUrl(): string
    {
        uriEvent('base');

        return '/base';
    }

    public function getPathInfo(): string
    {
        uriEvent('path');

        return '/p';
    }
}

class UriProbeSigner extends UriSigner
{
    public array $list = [];
    public int $reads = 0;

    public function reset(): void
    {
        \Closure::bind(function () { unset($this->secrets); }, $this, UriSigner::class)();
    }

    public function __set(string $name, mixed $value): void
    {
        uriEvent('set', $name);
        $this->list = $value;
    }

    public function &__get(string $name): mixed
    {
        uriEvent('read', [$name, ++$this->reads]);
        if (2 === $this->reads && 'fresh' === $GLOBALS['case']) {
            $this->list = [''];
        }

        return $this->list;
    }
}

$clock = new UriProbeClock();
$signer = new UriSigner(['first', 'old'], clock: $clock, defaultExpiration: 2);
$uri = 'https://host/base/p?_expiration=102&_hash=JjaqJL8ZhHg8_U2m_LOlhySBVAJ4D4IUwY2r2t5xI9k&a=1&z=2';
set_error_handler(static function (int $level, string $message) {
    if ('query-limit' === $GLOBALS['case']) {
        $message = str_replace('exceeded '.\ini_get('max_input_nesting_level').'.', 'exceeded LIMIT.', $message);
        uriEvent('suppressed', !(error_reporting() & $level));
    }
    uriEvent('notice', [$level, $message]);

    return true;
});
try {
    switch ($case) {
        case 'payload':
        case 'hash-error':
            installUriHash();
            $result[] = $signer->sign('/p?z=%FF#f', 120, "v\0x");
            break;

        case 'rotation':
        case 'compare-error':
            installUriHash();
            $result[] = $signer->check($uri, 'v');
            $result[] = $signer->check($uri, 'other');
            break;

        case 'rotate-reference':
            installUriHash();
            $next = 'before';
            $signer = new UriSigner(['first', &$next], clock: $clock);
            $result[] = $signer->check($uri, 'v');
            break;

        case 'any':
        case 'any-error':
            installUriAny();
            $result[] = $signer->check($uri, 'v');
            $result[] = \count((new \ReflectionProperty(UriSigner::class, 'secrets'))->getValue($signer));
            $result[] = $saved('old');
            break;

        case 'any-reference':
            function array_any($secrets, &$test)
            {
                uriEvent('unexpected');

                return false;
            }
            $result[] = $signer->check($uri, 'v');
            break;

        case 'late-codecs':
        case 'late-hash':
            $result[] = $signer->check($uri, 'v');
            if ('late-codecs' === $case) {
                installUriTranslation();
            } else {
                installUriHash();
            }
            $result[] = $signer->check($uri, 'v');
            $result[] = $signer->sign('/after', 101);
            break;

        case 'warm':
        case 'cold':
            $result[] = $signer->check('warm' === $case ? $uri : '/no-hash', 'v');
            installUriAny();
            $result[] = $signer->check($uri, 'v');
            break;

        case 'codecs':
        case 'mixed':
        case 'query-error':
        case 'encode-error':
        case 'sort-error':
            installUriCodecs();
            $signed = $signer->sign('//user:pass@host:0/p?b=1&a=2#', 101);
            $result[] = $signed;
            $result[] = $params;
            $result[] = $signer->check($signed);
            $result[] = $params;
            break;

        case 'translation':
        case 'trim-error':
        case 'translate-error':
            installUriTranslation();
            $signed = $signer->sign('/x?a=1', 101);
            $result[] = $signed;
            $result[] = $signer->check($signed);
            break;

        case 'default':
        case 'clock-error':
            $signed = $signer->sign('/default');
            $result[] = $signed;
            $clock->now = 102;
            $signer->verify($signed);
            break;

        case 'deprecated':
            $signed = (new UriSigner('old'))->sign('/legacy');
            $result[] = $signer->check($signed);
            break;

        case 'query-limit':
            ini_set('display_errors', '0');
            error_reporting(-1);
            $long = '/?x'.str_repeat('[x]', (int) \ini_get('max_input_nesting_level') + 1).'=1&z=2';
            $result[] = $signer->check($long);
            $result[] = $signer->sign($long, 101);
            break;

        case 'request':
        case 'base-error':
        case 'path-error':
        case 'authority-error':
            $request = new UriProbeRequest();
            $request->server->set('QUERY_STRING', ('parse_url')($uri, \PHP_URL_QUERY));
            $result[] = $signer->checkRequest($request, 'v');
            $signer->verify($request, 'v');
            break;

        case 'zero-query':
        case 'string-query':
            installUriCodecs();
            $request = new UriProbeRequest();
            $request->server->set('QUERY_STRING', 'zero-query' === $case ? '0' : new class implements \Stringable {
                public function __toString(): string
                {
                    uriEvent('string');

                    return '0';
                }

                public function __destruct()
                {
                    uriEvent('destruct');
                }
            });
            $result[] = $signer->checkRequest($request);
            break;

        case 'fresh':
        case 'empty':
        case 'read-error':
            $child = new UriProbeSigner('old');
            $child->reset();
            $child->__construct('empty' === $case ? [] : ['first']);
            break;

        case 'recovery':
            $signed = $signer->sign('https://host/base/p?b=2&a=1', null, 'v');
            $result[] = $signed;
            $result[] = $signer->check($signed, 'v');
            $result[] = $signer->checkRequest(Request::create($signed), 'v');
            $result[] = $signer->check($uri, 'v');
            break;

        default:
            throw new \LogicException('Unknown URI scenario.');
    }
} catch (\Throwable $caught) {
    $error = [$caught::class, $caught->getMessage(), $caught === $failure];
} finally {
    restore_error_handler();
}
$native = \extension_loaded('symfony_rust');
$sensitive = true;
if ($native) {
    foreach (['secrets', 'sign', 'payload', 'build', 'request', 'verify'] as $name) {
        foreach ((new \ReflectionFunction('symfony_rust_uri_'.$name))->getParameters() as $parameter) {
            $sensitive = $sensitive && 1 === \count($parameter->getAttributes(\SensitiveParameter::class));
        }
    }
}
$output = ['native' => $native, 'sensitive' => $sensitive, 'routes' => array_keys($routes), 'result' => $result, 'events' => $events, 'error' => $error];
if (!$cli) {
    $output += ['pid' => getmypid(), 'authoritative' => $loader->isClassMapAuthoritative()];
}
echo json_encode($output, \JSON_THROW_ON_ERROR);
