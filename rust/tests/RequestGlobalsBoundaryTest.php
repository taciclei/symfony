<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class RequestGlobalsBoundaryTest extends TestCase
{
    #[DataProvider('provideMethods')]
    public function testGlobalsKeepStrictMethodSelectionAndFactoryArguments(mixed $method)
    {
        $saved = [$_GET, $_POST, $_COOKIE, $_FILES, $_SERVER];
        $arguments = $frames = [];
        $instance = new Request();
        Request::setFactory(static function (...$args) use (&$arguments, &$frames, $instance) {
            $arguments = $args;
            $frames = array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function');

            return $instance;
        });
        try {
            $_GET = ['query' => 'value'];
            $_POST = ['body' => 'fallback'];
            $_COOKIE = ['cookie' => 'value'];
            $_FILES = ['file' => null];
            $_SERVER = ['REQUEST_METHOD' => $method, 'CONTENT_TYPE' => 'application/json'];
            self::assertSame($instance, Request::createFromGlobals());
            self::assertSame([$_GET, $_POST, [], $_COOKIE, $_FILES, $_SERVER, null], $arguments);
            self::assertSame(extension_loaded('symfony_rust') && !in_array($method, ['PUT', 'DELETE', 'PATCH', 'QUERY'], true), in_array('symfony_rust_request_globals', $frames, true));
        } finally {
            [$_GET, $_POST, $_COOKIE, $_FILES, $_SERVER] = $saved;
            Request::setFactory(null);
        }
    }

    public static function provideMethods(): array
    {
        return [['GET'], ['POST'], ['PUT'], ['DELETE'], ['PATCH'], ['QUERY'], ['put'], [null], [false], [0], [[]]];
    }
}
