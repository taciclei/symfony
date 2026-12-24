<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

$loader = require dirname(__DIR__, 2).'/vendor/autoload.php';

class ResponseTransportFpmResponse extends Response
{
    public static array $frames = [];
    public static array $closed = [];
    public static array $arguments = [];
    protected string $statusText {
        get {
            self::record();

            return $this->statusText;
        }
    }

    public static function record(): void
    {
        self::$frames = array_merge(self::$frames, array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'));
    }

    public function sendHeaders(?int $statusCode = null): static
    {
        self::record();
        self::$arguments[] = func_get_args();

        return parent::sendHeaders(...func_get_args());
    }

    public static function closeOutputBuffers(int $targetLevel, bool $flush): void
    {
        self::record();
        self::$closed[] = [static::class, func_get_args()];
        parent::closeOutputBuffers($targetLevel, $flush);
    }
}

$mode = $_SERVER['HTTP_X_CASE'];
$warnings = [];
set_error_handler(static function (int $severity, string $message) use (&$warnings): bool {
    // The source location of an already-sent header differs between backends.
    $warnings[] = [$severity, preg_replace('/ \(output started at .*\)/', '', $message)];

    return true;
});
$headers = new class(['Date' => 'Wed, 21 Oct 2015 07:28:00 GMT', 'Content-Type' => 'text/plain', 'X-Repeat' => ['one', 'two']]) extends ResponseHeaderBag {
    public function allPreserveCaseWithoutCookies(): array
    {
        ResponseTransportFpmResponse::record();

        return parent::allPreserveCaseWithoutCookies();
    }
};
$response = new ResponseTransportFpmResponse('payload', 'plain' === $mode || 'override' === $mode ? 201 : 200, $headers);
$response->setProtocolVersion('1.1');
if ('head' === $mode) {
    $headers->set('Content-Length', '7');
} elseif ('empty' === $mode) {
    $response->setStatusCode(204);
    $headers->set('Content-Length', '7');
} elseif ('conditional' === $mode) {
    $response->setEtag('tag');
    $response->isNotModified(new Request([], [], [], [], [], ['HTTP_IF_NONE_MATCH' => '"tag"']));
} elseif ('invalid' === $mode) {
    $headers->set('X-Bad', "first\r\nsecond");
} elseif ('cookie' === $mode) {
    $headers->setCookie(Cookie::create('sid', 'a b'));
}
if (in_array($mode, ['head', 'empty', 'conditional'], true)) {
    $response->prepare(Request::create('/', 'head' === $mode ? 'HEAD' : 'GET'));
}
if ('late' === $mode) {
    while (ob_get_level()) {
        ob_end_flush();
    }
    echo 'early';
    flush();
} else {
    ob_start(static function (string $content): string {
        ResponseTransportFpmResponse::record();

        return $content;
    }, 0, 'barrier' === $mode ? \PHP_OUTPUT_HANDLER_FLUSHABLE : \PHP_OUTPUT_HANDLER_STDFLAGS);
}
$before = ob_get_level();
if ('late' === $mode || 'override' === $mode) {
    $response->sendHeaders(202)->sendContent();
} else {
    if ('information' === $mode) {
        $response->sendHeaders(103);
    }
    $response->send(!in_array($mode, ['plain', 'no-flush', 'fallback-no-flush'], true));
}
$after = ob_get_level();
$paths = [];
foreach (['headers', 'send', 'close_buffers'] as $operation) {
    $paths[$operation] = in_array('symfony_rust_http_response_'.$operation, ResponseTransportFpmResponse::$frames, true);
}
$result = [
    'pid' => getmypid(), 'native' => extension_loaded('symfony_rust'), 'authoritative' => $loader->isClassMapAuthoritative(),
    'paths' => $paths, 'arguments' => ResponseTransportFpmResponse::$arguments, 'closed' => ResponseTransportFpmResponse::$closed,
    'finish' => function_exists('fastcgi_finish_request'), 'buffers' => [$before > 0, $before === $after, 0 === $after],
    'status' => $response->getStatusCode(), 'warnings' => $warnings,
];
restore_error_handler();
// Written after send() returns, including after fastcgi_finish_request().
$file = $_SERVER['SYMFONY_TRANSPORT_FILE'];
file_put_contents($file.'.tmp', json_encode($result, \JSON_THROW_ON_ERROR));
rename($file.'.tmp', $file);
