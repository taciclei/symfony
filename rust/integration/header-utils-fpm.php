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
        \HeaderUtilsFpm::mark();

        return ('preg_match_all')($pattern, $subject, $matches, $flags, $offset);
    }
    function preg_match($pattern, $subject, &$matches = null, $flags = 0, $offset = 0)
    {
        \HeaderUtilsFpm::mark();

        return ('preg_match')($pattern, $subject, $matches, $flags, $offset);
    }
    function preg_replace($pattern, $replacement, $subject, $limit = -1, &$count = null)
    {
        \HeaderUtilsFpm::mark();

        return ('preg_replace')($pattern, $replacement, $subject, $limit, $count);
    }
    function urldecode($string)
    {
        \HeaderUtilsFpm::mark();

        return ('urldecode')($string);
    }
    function parse_str($string, &$result): void
    {
        \HeaderUtilsFpm::mark();
        ('parse_str')($string, $result);
    }
}

namespace {
    use Symfony\Component\HttpFoundation\AcceptHeader;
    use Symfony\Component\HttpFoundation\HeaderUtils;
    use Symfony\Component\HttpFoundation\Request;
    use Symfony\Component\HttpFoundation\Response;

    $loader = require dirname(__DIR__, 2).'/vendor/autoload.php';
    final class HeaderUtilsFpm
    {
        public static array $frames = [];

        public static function mark(): void
        {
            self::$frames = array_merge(self::$frames, array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'));
        }
    }
    $mode = $_SERVER['HTTP_X_CASE'];
    $response = new Response('', 200, ['Date' => 'Wed, 21 Oct 2015 07:28:00 GMT', 'Cache-Control' => 'private, max-age=0', 'Content-Type' => 'application/json']);
    $request = Request::create('http://origin.test/');
    $error = null;
    if ('forwarded' === $mode) {
        Request::setTrustedProxies(['10.0.0.1'], Request::HEADER_FORWARDED);
        $request = Request::create('http://internal.test/path?b=2&a.b=one%20two', server: ['REMOTE_ADDR' => '10.0.0.1', 'HTTP_FORWARDED' => 'for=192.0.2.10;host="client.test:8443";proto=https']);
        $result = [$request->getClientIp(), $request->getSchemeAndHttpHost(), $request->getQueryString()];
    } elseif ('accept' === $mode) {
        $result = (string) AcceptHeader::fromString('text/html;q=0.8;level="a b",application/json;q=0.9');
    } elseif ('cache' === $mode) {
        $response->headers->set('Cache-Control', 'max-age=10, custom="a,b \\"c\\""');
        $result = $response->headers->getCacheControlDirective('custom');
    } elseif ('disposition' === $mode) {
        $result = $response->headers->makeDisposition('attachment', 'föö %%.txt', 'foo.txt');
        $response->headers->set('Content-Disposition', $result);
    } elseif ('query' === $mode) {
        $request = Request::create('http://origin.test/?a.b=1&a.b=2&x[y]=v');
        $result = [$request->query->all(), $request->getQueryString()];
    } elseif ('invalid' === $mode) {
        try {
            $response->headers->makeDisposition('inline', 'föö', 'föö');
        } catch (InvalidArgumentException $caught) {
            $error = $caught->getMessage();
            HeaderUtilsFpm::$frames = array_merge(HeaderUtilsFpm::$frames, array_column($caught->getTrace(), 'function'));
        }
        $response->headers->set('X-Recovered', 'yes');
        $result = $error;
    } else {
        $result = HeaderUtils::combine(HeaderUtils::split('a=1; flag', ';='));
    }
    $response->setContent(json_encode($result, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES))->prepare($request)->send(false);
    $observed = false;
    foreach (HeaderUtilsFpm::$frames as $frame) {
        $observed = $observed || str_starts_with($frame, 'symfony_rust_header_utils_');
    }
    file_put_contents($_SERVER['SYMFONY_HEADER_UTILS_FILE'], json_encode(['pid' => getmypid(), 'native' => extension_loaded('symfony_rust'), 'authoritative' => $loader->isClassMapAuthoritative(), 'observed' => $observed, 'error' => $error], \JSON_THROW_ON_ERROR));
}
