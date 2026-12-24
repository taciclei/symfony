<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpFoundation {
    function preg_match_all($pattern, $subject, &$matches = null, $flags = 0, $offset = 0)
    {
        \HeaderUtilsCli::record('scan', $subject);

        return ('preg_match_all')($pattern, $subject, $matches, $flags, $offset);
    }
    function preg_match($pattern, $subject, &$matches = null, $flags = 0, $offset = 0)
    {
        \HeaderUtilsCli::record('match', $subject);

        return ('preg_match')($pattern, $subject, $matches, $flags, $offset);
    }
    function preg_replace($pattern, $replacement, $subject, $limit = -1, &$count = null)
    {
        \HeaderUtilsCli::record('unquote', $subject);

        return ('preg_replace')($pattern, $replacement, $subject, $limit, $count);
    }
    function addcslashes($string, $characters)
    {
        \HeaderUtilsCli::record('escape', $string);

        return ('addcslashes')($string, $characters);
    }
    function urldecode($string)
    {
        \HeaderUtilsCli::record('decode', $string);
        if ('decode-failure' === \HeaderUtilsCli::$mode && 'fail' === $string) {
            throw new \RuntimeException('Decode failed.');
        }

        return ('urldecode')($string);
    }
    function rawurlencode($string)
    {
        \HeaderUtilsCli::record('encode', $string);

        return ('rawurlencode')($string);
    }
    function parse_str($string, &$result): void
    {
        \HeaderUtilsCli::record('parse', $string);
        ('parse_str')($string, $result);
    }
}

namespace {
    use Symfony\Component\HttpFoundation\HeaderUtils;

    require dirname(__DIR__, 2).'/vendor/autoload.php';
    final class HeaderUtilsCli
    {
        public static string $mode;
        public static array $calls = [];
        public static array $frames = [];

        public static function record(string $operation, string $value): void
        {
            self::$calls[] = [$operation, $value];
            self::$frames = array_merge(self::$frames, array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'));
        }
    }
    HeaderUtilsCli::$mode = $mode = $argv[1];
    $warnings = [];
    error_reporting(-1);
    set_error_handler(static function ($level, $message) use (&$warnings) {
        $kind = str_contains($message, 'Input variables exceeded') ? 'variables' : (str_contains($message, 'nesting level') ? 'nesting' : (str_contains($message, 'hex2bin') ? 'hex' : $message));
        $warnings[] = [$level, $kind, (bool) (error_reporting() & $level)];

        return true;
    });
    $result = $error = null;
    try {
        if ('quote-limit' === $mode) {
            ini_set('pcre.backtrack_limit', '0');
        }
        $result = match ($mode) {
            'split' => HeaderUtils::split('da, en;q="0.8"', ',;='),
            'split-empty' => HeaderUtils::split('""', ','),
            'quote-token', 'quote-limit' => HeaderUtils::quote('token'),
            'quote-escaped' => HeaderUtils::quote('a"b'),
            'disposition' => HeaderUtils::makeDisposition('attachment', 'föö.pdf', 'foo.pdf'),
            'query-custom' => HeaderUtils::parseQuery('a.b=one&two;b[x]=v', false, ';'),
            'query-ignore' => HeaderUtils::parseQuery('a.b=one&two;b[x]=v;b[x]=last', true, ';'),
            'query-limit' => HeaderUtils::parseQuery('a=1&b=2&c=3'),
            'query-depth' => HeaderUtils::parseQuery('a[b][c][d]=x&ok=y'),
            'query-separators' => HeaderUtils::parseQuery('a=x;y&b=z'),
            'query-empty' => HeaderUtils::parseQuery('a=b', false, ''),
            'decode-failure' => HeaderUtils::parseQuery('a=1&fail=2'),
        };
    } catch (Throwable $caught) {
        $error = [$caught::class, $caught->getMessage()];
        HeaderUtilsCli::$frames = array_merge(HeaderUtilsCli::$frames, array_column($caught->getTrace(), 'function'));
    } finally {
        restore_error_handler();
    }
    $observed = false;
    foreach (HeaderUtilsCli::$frames as $frame) {
        $observed = $observed || str_starts_with($frame, 'symfony_rust_header_utils_');
    }
    echo json_encode(['native' => extension_loaded('symfony_rust'), 'observed' => $observed, 'result' => $result, 'error' => $error, 'calls' => HeaderUtilsCli::$calls, 'warnings' => $warnings], \JSON_THROW_ON_ERROR);
}
