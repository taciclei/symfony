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
    function time(): int
    {
        \CookieCli::mark();
        \CookieCli::$calls[] = ['time', \CookieCli::$now];
        if ('age-capture' === \CookieCli::$mode) {
            (new \ReflectionProperty(Cookie::class, 'expire'))->setValue(\CookieCli::$cookie, 888);
        }

        return \CookieCli::$now;
    }
}

namespace {
    use Symfony\Component\HttpFoundation\Cookie;

    require dirname(__DIR__, 2).'/vendor/autoload.php';

    final class CookieCli
    {
        public static string $mode;
        public static int $now = 1000;
        public static array $calls = [];
        public static array $frames = [];
        public static ?Cookie $cookie = null;
        public static int $reads = 0;

        public static function mark(): void
        {
            self::$frames = array_merge(self::$frames, array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'));
        }
    }
    class CookieCliProbe extends Cookie
    {
        protected int $expire {
            get {
                ++CookieCli::$reads;
                $value = 'cleared-reread' === CookieCli::$mode && 2 === CookieCli::$reads ? 0 : $this->expire;
                CookieCli::mark();
                CookieCli::$calls[] = ['expire', $value];

                return $value;
            }
        }

        public function getName(): string
        {
            CookieCli::mark();

            return parent::getName();
        }
    }
    CookieCli::$mode = $mode = $argv[1];
    $result = $error = null;
    try {
        if (str_starts_with($mode, 'parse-')) {
            if ('parse-saturated' === $mode) {
                CookieCli::$now = \PHP_INT_MAX - 5;
            }
            $header = match ($mode) {
                'parse-positive', 'parse-saturated' => 'x=v; max-age=60',
                'parse-future' => 'x=v; expires=2000; max-age=0',
                'parse-past' => 'x=v; expires=12; max-age=-1',
                'parse-zero' => 'x=v; expires=0; max-age=-0',
            };
            CookieCli::$cookie = CookieCliProbe::fromString($header);
        } elseif ('relative-dst' === $mode) {
            date_default_timezone_set('Europe/Paris');
            CookieCli::$now = (new DateTimeImmutable('2026-10-25 02:30:00 +02:00'))->getTimestamp();
            CookieCli::$cookie = new CookieCliProbe('x', 'v', '+30 seconds');
        } else {
            CookieCli::$cookie = new CookieCliProbe('x', 'render-delete' === $mode ? '' : '0', 0);
            $expire = match ($mode) {
                'age-capture' => 1010, 'age-underflow' => \PHP_INT_MIN, 'age-overflow' => \PHP_INT_MAX, 'cleared-reread' => 1, default => 0,
            };
            (new ReflectionProperty(Cookie::class, 'expire'))->setValue(CookieCli::$cookie, $expire);
            if ('age-overflow' === $mode) {
                CookieCli::$now = -1;
            }
            $result = str_starts_with($mode, 'age-') ? CookieCli::$cookie->getMaxAge() : (str_starts_with($mode, 'cleared-') ? CookieCli::$cookie->isCleared() : (string) CookieCli::$cookie);
        }
    } catch (Throwable $caught) {
        $error = [$caught::class, $caught->getMessage()];
    }
    $paths = [];
    foreach (['parse', 'expires', 'age', 'cleared', 'render'] as $operation) {
        $paths[$operation] = in_array('symfony_rust_cookie_'.$operation, CookieCli::$frames, true);
    }
    echo json_encode(['native' => extension_loaded('symfony_rust'), 'paths' => $paths, 'result' => $result, 'error' => $error, 'expire' => (new ReflectionProperty(Cookie::class, 'expire'))->getRawValue(CookieCli::$cookie), 'calls' => CookieCli::$calls], \JSON_THROW_ON_ERROR);
}
