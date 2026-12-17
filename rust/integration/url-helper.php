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

$cli = 'cli' === \PHP_SAPI;
$loader = require $cli && isset($argv[2]) ? $argv[2] : \dirname(__DIR__, 2).'/vendor/autoload.php';
$case = $cli ? $argv[1] : $_SERVER['HTTP_X_CASE'];
$events = $routes = $result = [];
$error = null;
$failure = new \LogicException('URL operation failed.');

function urlEvent(string $name, mixed $value = null): void
{
    $GLOBALS['events'][] = [$name, $value];
    foreach (debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
        if (\in_array($frame['function'], ['symfony_rust_url_request', 'symfony_rust_url_context'], true)) {
            $GLOBALS['routes'][$frame['function']] = true;
        }
    }
    if ($name.'-error' === $GLOBALS['case']) {
        throw $GLOBALS['failure'];
    }
}

final class UrlProbeStack extends RequestStack
{
    public ?Request $main = null;

    public function &getMainRequest(): ?Request
    {
        urlEvent('main');

        return $this->main;
    }
}

final class UrlProbeRequest extends Request
{
    public string $info = '/dir/file';
    public string $uri = '/base/dir/file?0';

    public function __construct()
    {
    }

    public function &getRequestUri(): string
    {
        urlEvent('uri');
        if ('during-uri' === $GLOBALS['case']) {
            installUrlSplit();
            installUrlSuffix();
        }

        return $this->uri;
    }

    public function &getPathInfo(): string
    {
        urlEvent('info');
        $this->uri = '/other?changed';
        if ('replace' === $GLOBALS['case']) {
            $GLOBALS['stack']->main = null;
        }
        if ('nested' === $GLOBALS['case']) {
            $GLOBALS['result'][] = $GLOBALS['helper']->getAbsoluteUrl('/inner');
        }

        return $this->info;
    }

    public function getBaseUrl(): string
    {
        urlEvent('base');
        $this->info = '/changed';

        return 'second-prefix' === $GLOBALS['case'] ? 'relative' : '/base';
    }

    public function getSchemeAndHttpHost(): string
    {
        urlEvent('authority');

        return 'https://request';
    }

    public function getUriForPath(string $path): string
    {
        urlEvent('absolute', $path);

        return 'uri:'.$path;
    }

    public function getRelativeUriForPath(string $path): string
    {
        urlEvent('relative', $path);

        return 'relative:'.$path;
    }
}

final class UrlProbeContext extends RequestContext implements RequestContextAwareInterface
{
    public int $calls = 0;

    public function setContext(RequestContext $context): void
    {
        throw new \LogicException('Unexpected context publication.');
    }

    public function getContext(): RequestContext
    {
        urlEvent('context');

        return $this;
    }

    public function getHost(): string
    {
        urlEvent('host');

        return 'empty-host' === $GLOBALS['case'] ? '' : 'ctx';
    }

    public function getScheme(): string
    {
        urlEvent('scheme');

        return match ($GLOBALS['case']) {
            'http', 'default' => 'http',
            'other' => 'custom',
            default => 'https',
        };
    }

    public function getHttpPort(): int
    {
        urlEvent('http', ++$this->calls);

        return 'default' === $GLOBALS['case'] ? 80 : 8000 + $this->calls;
    }

    public function getHttpsPort(): int
    {
        urlEvent('https', ++$this->calls);

        return 9000 + $this->calls;
    }

    public function getQueryString(): string
    {
        urlEvent('query');

        return \in_array($GLOBALS['case'], ['empty-offset', 'warning-error'], true) ? '' : 'q=1';
    }

    public function getPathInfo(): string
    {
        urlEvent('path');

        return \in_array($GLOBALS['case'], ['empty-offset', 'warning-error'], true) ? '' : '/place';
    }

    public function getBaseUrl(): string
    {
        urlEvent('root');

        return '/root///';
    }
}

final class UrlProbeString implements \Stringable
{
    public function __toString(): string
    {
        urlEvent('convert');

        return 'hook';
    }
}

function installUrlSplit(): void
{
    function explode($separator, $uri, $limit)
    {
        urlEvent('split', [$separator, $uri, $limit]);

        if ('object-query' === $GLOBALS['case']) {
            return ['/dir/file', new UrlProbeString()];
        }

        return ['/rewritten', 'a=2'];
    }
}

function installUrlSuffix(): void
{
    function str_ends_with(&$path, &$info)
    {
        urlEvent('suffix', [$path, $info]);
        $info = '/hook';

        return false;
    }
}

function installUrlStarts(): void
{
    function str_starts_with(&$path, $prefix)
    {
        urlEvent('starts', [$path, $prefix]);
        if ('?' === $prefix) {
            $path = '#rewritten';
        }

        return ('str_starts_with')($path, $prefix);
    }
}

function installUrlDirectory(): void
{
    function strrpos(&$path, $separator)
    {
        urlEvent('position', [$path, $separator]);
        if ('object-directory' === $GLOBALS['case']) {
            $last = \strlen($path) - 1;
            $path = new UrlProbeString();

            return $last;
        }
        $path = '/edited/path';

        return 7;
    }
}

function installUrlSubstring(): void
{
    function substr(&$path, $offset, $length = null)
    {
        urlEvent('slice', [$path, $offset, $length]);

        return \in_array($GLOBALS['case'], ['object-slice', 'convert-error'], true) ? new UrlProbeString() : 'slice';
    }
}

function installUrlTrim(): void
{
    function rtrim($path, $mask)
    {
        urlEvent('trim', [$path, $mask]);

        return 'trimmed';
    }
}

$stack = new UrlProbeStack();
$context = new UrlProbeContext();
$helper = new UrlHelper($stack, $context);
$request = new UrlProbeRequest();
set_error_handler(static function ($level, $message) {
    urlEvent('warning', [$level, $message]);

    return true;
});

try {
    switch ($case) {
        case 'early':
            function str_contains(&$path, $needle)
            {
                urlEvent('contains', [$path, $needle]);
                $path = '/from-hook';

                return false;
            }
            function preg_match($regex, &$path)
            {
                urlEvent('pcre', [$regex, $path]);
                $path = 'changed';

                return true;
            }
            installUrlStarts();
            $stack->main = $request;
            $result[] = $helper->getAbsoluteUrl('skip');
            $result[] = $helper->getRelativePath('skip');
            break;

        case 'scheme-skip':
            $result[] = $helper->getAbsoluteUrl('tel:123');
            $result[] = $helper->getRelativePath('//host');
            $result[] = $helper->getAbsoluteUrl('x://y');
            break;

        case 'relative':
        case 'relative-error':
            $stack->main = $request;
            $result[] = $helper->getRelativePath('tel:123');
            break;

        case 'main-error':
        case 'context-error':
        case 'host-error':
        case 'scheme-error':
        case 'https-error':
        case 'query-error':
        case 'path-error':
        case 'empty-host':
        case 'http':
        case 'default':
        case 'other':
            $result[] = $helper->getAbsoluteUrl('#hash');
            break;

        case 'empty-offset':
        case 'warning-error':
            $result[] = $helper->getAbsoluteUrl('');
            break;

        case 'root-error':
        case 'trim':
        case 'trim-error':
        case 'late-trim':
            if ('late-trim' === $case) {
                $result[] = $helper->getAbsoluteUrl('early');
            }
            installUrlTrim();
            $result[] = $helper->getAbsoluteUrl('asset');
            break;

        case 'context-starts':
            installUrlStarts();
            $result[] = $helper->getAbsoluteUrl('?new');
            break;

        case 'context-root':
            $result[] = $helper->getAbsoluteUrl('/root');
            $result[] = $helper->getAbsoluteUrl('?new');
            break;

        case 'late-strip':
        case 'late-prefix':
            $stack->main = $request;
            $request->uri = '/different';
            $result[] = $helper->getAbsoluteUrl('late-strip' === $case ? 'asset' : '#id');
            installUrlSubstring();
            $request->info = '/dir/file';
            $result[] = $helper->getAbsoluteUrl('late-strip' === $case ? '#id' : 'asset');
            break;

        case 'object-query':
            $stack->main = $request;
            installUrlSplit();
            $result[] = $helper->getAbsoluteUrl('#id');
            break;

        case 'object-slice':
        case 'convert-error':
            $stack->main = $request;
            $request->uri = '/other';
            installUrlSubstring();
            $result[] = $helper->getAbsoluteUrl('#id');
            break;

        case 'object-directory':
        case 'prefix-only':
            $stack->main = $request;
            installUrlDirectory();
            $result[] = $helper->getAbsoluteUrl('item');
            break;

        case 'absolute-error':
        case 'directory':
        case 'late-directory':
        case 'late-slice':
        case 'position-error':
            $stack->main = $request;
            if ('late-directory' === $case || 'late-slice' === $case) {
                $request->info = 'late-slice' === $case ? '/dir/' : '/dir/file';
                $result[] = $helper->getAbsoluteUrl('early');
                $request->info = '/dir/file';
            }
            installUrlDirectory();
            installUrlSubstring();
            $result[] = $helper->getAbsoluteUrl('file');
            break;

        case 'split':
        case 'split-error':
        case 'suffix-error':
        case 'slice-error':
        case 'late-current':
        case 'late-query':
            $stack->main = $request;
            if ('late-current' === $case || 'late-query' === $case) {
                $request->uri = 'late-query' === $case ? '/base/dir/file' : '/base/dir/file?first';
                $result[] = $helper->getAbsoluteUrl('#early');
                $request->info = '/dir/file';
                $request->uri = '/base/dir/file?second';
            }
            installUrlSplit();
            installUrlSuffix();
            installUrlSubstring();
            installUrlStarts();
            $result[] = $helper->getAbsoluteUrl('#last');
            break;

        case 'suffix-only':
            $stack->main = $request;
            installUrlSuffix();
            $result[] = $helper->getAbsoluteUrl('#only');
            break;

        case 'replace':
        case 'nested':
        case 'second-prefix':
        case 'during-uri':
        case 'info-error':
        case 'uri-error':
        case 'base-error':
        case 'authority-error':
            $stack->main = $request;
            $result[] = $helper->getAbsoluteUrl('#f');
            break;

        case 'recovery':
            $result[] = $helper->getRelativePath('x');
            $result[] = $helper->getAbsoluteUrl('asset');
            $stack->main = $request;
            $result[] = $helper->getAbsoluteUrl('asset');
            $result[] = $helper->getAbsoluteUrl('#here');
            break;

        default:
            throw new \LogicException('Unknown URL scenario.');
    }
} catch (\Throwable $caught) {
    $error = [$caught::class, $caught->getMessage(), $caught === $failure];
} finally {
    restore_error_handler();
}
$native = \extension_loaded('symfony_rust');
$sensitive = true;
if ($native) {
    foreach (['request', 'context'] as $name) {
        $function = 'symfony_rust_url_'.$name;
        if (!\function_exists($function)) {
            $sensitive = false;
            continue;
        }
        foreach ((new \ReflectionFunction($function))->getParameters() as $parameter) {
            $sensitive = $sensitive && 1 === \count($parameter->getAttributes(\SensitiveParameter::class));
        }
    }
}
$output = ['native' => $native, 'sensitive' => $sensitive, 'routes' => array_keys($routes), 'result' => $result, 'events' => $events, 'error' => $error];
if (!$cli) {
    $output += ['pid' => getmypid(), 'authoritative' => $loader->isClassMapAuthoritative()];
}
echo json_encode($output, \JSON_THROW_ON_ERROR);
