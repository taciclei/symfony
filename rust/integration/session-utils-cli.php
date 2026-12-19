<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpFoundation\Session {
    function headers_list()
    {
        return cookie_source();
    }
    function header_remove($name)
    {
        cookie_record('remove', $name);
    }
    function header($value, $replace)
    {
        cookie_record('header', [$value, $replace]);
    }
}

namespace {
    use Symfony\Component\HttpFoundation\Session\SessionUtils;

    require dirname(__DIR__).'/test-runtime/vendor/autoload.php';

    function cookie_record(string $name, mixed $value = null): void
    {
        $GLOBALS['calls'][] = [$name, $value];
        foreach (debug_backtrace() as $frame) {
            if ('symfony_rust_session_cookie' === $frame['function']) {
                $GLOBALS['observed'] = true;
                $GLOBALS['masked'] = $frame['args'][0] instanceof SensitiveParameterValue;
            }
        }
    }

    function cookie_source(): mixed
    {
        cookie_record('list');

        return match ($GLOBALS['mode']) {
            'temporary-header', 'return-throw', 'header-release-throw' => [new CookieCliHeader()],
            'invalid-source' => 42,
            'invalid-header' => [[]],
            'null-header' => [null],
            'object-release', 'object-throw', 'iterator-throw', 'iterator-key' => new CookieCliIterator(),
            default => $GLOBALS['headers'],
        };
    }

    class CookieCliHeader implements Stringable
    {
        private int $casts = 0;

        public function __toString(): string
        {
            cookie_record('cast', ++$this->casts);
            if ('return-throw' === $GLOBALS['mode'] && 4 === $this->casts) {
                throw new RuntimeException('Return conversion failed.');
            }

            return 'Set-Cookie: SID=token;';
        }

        public function __destruct()
        {
            cookie_record('header-drop');
            if ('header-release-throw' === $GLOBALS['mode']) {
                throw new RuntimeException('Header release failed.');
            }
        }
    }

    class CookieCliIterator implements Iterator
    {
        private int $position = 0;

        public function rewind(): void
        {
            cookie_record('rewind');
            $this->position = 0;
        }

        public function valid(): bool
        {
            return $this->position < 2;
        }

        public function current(): mixed
        {
            cookie_record('current', $this->position);

            return $this->position ? 'Set-Cookie: SID=token;' : 'Set-Cookie: Other=x;';
        }

        public function key(): mixed
        {
            throw new RuntimeException('Keys must not be read.');
        }

        public function next(): void
        {
            cookie_record('next');
            if ('iterator-throw' === $GLOBALS['mode']) {
                throw new RuntimeException('Iterator failed.');
            }
            ++$this->position;
        }

        public function __destruct()
        {
            cookie_record('drop');
            if ('object-throw' === $GLOBALS['mode']) {
                throw new RuntimeException('Release failed.');
            }
        }
    }

    $mode = $argv[1];
    $calls = $warnings = [];
    $observed = $masked = false;
    $headers = ['Set-Cookie: SID=token;'];
    $result = [];
    $error = null;
    $install = static function (string $code): void { eval('namespace Symfony\\Component\\HttpFoundation\\Session; '.$code); };
    set_error_handler(static function ($type, $message) use (&$warnings) {
        $warnings[] = [$type, $message];

        return true;
    });
    try {
        if (str_starts_with($mode, 'late-')) {
            $headers = match ($mode) {
                'late-prefix' => ['X: x'], 'late-name' => ['Set-Cookie: Other=x;'], default => ['Set-Cookie: SID=first;'],
            };
            $result[] = SessionUtils::popSessionCookie('SID', 'first');
            $install('function stripos($a,$b) { \\cookie_record("stripos"); return 0; } function strpos($a,$b,$c) { \\cookie_record("strpos"); return 11; }');
            $headers = ['Set-Cookie: SID=token;'];
        } elseif (str_starts_with($mode, 'prefix-')) {
            $install('function stripos($a,$b) { \\cookie_record("stripos"); return '.$argv[2].'; }');
        } elseif (str_starts_with($mode, 'position-')) {
            $install('function strpos($a,$b,$c) { \\cookie_record("strpos"); return '.$argv[2].'; }');
        } elseif ('offset-error' === $mode) {
            $install('function stripos($a,$b) { return 0; }');
            $headers = ['x'];
        } elseif ('codec' === $mode) {
            $install('function urlencode($a) { \\cookie_record("encode", $a); return "fixed"; } function sprintf(...$a) { throw new \\LogicException("Global sprintf required."); }');
            $headers = ['Set-Cookie: fixed=fixed;'];
        } elseif ('null-selection' === $mode) {
            $install('function stripos($a,$b) { return 0; } function strpos($a,$b,$c) { return 11; }');
            $headers = [null];
        }
        $result[] = SessionUtils::popSessionCookie('SID', 'token');
    } catch (Throwable $exception) {
        $error = [$exception::class, $exception->getMessage()];
    }
    restore_error_handler();
    echo json_encode(['native' => extension_loaded('symfony_rust'), 'observed' => $observed, 'masked' => $masked, 'result' => $result, 'calls' => $calls, 'warnings' => $warnings, 'error' => $error], \JSON_THROW_ON_ERROR);
}
