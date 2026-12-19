<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\HttpFoundation\HeaderBag;
use Symfony\Component\HttpFoundation\Request;

require dirname(__DIR__).'/test-runtime/vendor/autoload.php';

[, $mode, $directory, $iterations] = $argv;
$iterations = (int) $iterations;
if (('rust' === $mode) !== extension_loaded('symfony_rust') || !(opcache_get_status(false)['opcache_enabled'] ?? false)) {
    throw new RuntimeException('Unexpected extension or OPcache state.');
}

if ('php' === $mode) {
    // Prepend only the pinned component. Both backends use the same dependencies.
    spl_autoload_register(static function (string $class) use ($directory): void {
        $prefix = 'Symfony\\Component\\HttpFoundation\\';
        if (str_starts_with($class, $prefix)) {
            $file = $directory.'/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
            if (is_file($file)) {
                require $file;
            }
        }
    }, true, true);
}

if (!str_starts_with((new ReflectionClass(Request::class))->getFileName(), $directory.'/')) {
    throw new RuntimeException('Unexpected Request source.');
}

$basic = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/', 'SERVER_PROTOCOL' => 'HTTP/1.1'];
$api = [
    'REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/items?x=a+b#detail', 'SERVER_PROTOCOL' => 'HTTP/1.1',
    'HTTP_HOST' => 'api.test', 'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json',
];
$line = "GET / HTTP/1.1\r\n";
$headerText = "Accept:       application/json\r\nContent-Type: application/json\r\nHost:         api.test\r\n";
$full = "POST /items?x=a+b HTTP/1.1\r\n".$headerText."\r\nbody";
$values = ['X-Repeat' => ['a', 'b', 'c'], 'Accept' => 'text/plain'];
$repeated = "Accept:   text/plain\r\nX-Repeat: a\r\nX-Repeat: b\r\nX-Repeat: c\r\n";
$fields = [];
$sorted = '';
for ($i = 0; $i < 32; ++$i) {
    $fields[sprintf('X-Key-%02d', 31 - $i)] = 'yes';
    $sorted .= sprintf("X-Key-%02d: yes\r\n", $i);
}
$none = new HeaderBag();
$one = new HeaderBag(['HTTP2-Settings' => 'on']);
$multi = new HeaderBag($values);
$many = new HeaderBag($fields);
$empty = new Request(server: $basic, content: '');
$body = new Request(server: $api, content: 'body');
$binary = new Request(server: $basic, content: "\xff\0\r\n");
$large = new Request(server: $basic, content: $payload = str_repeat('abcdefgh', 1024));
$largeText = $line."\r\n".$payload;
$scalar = new Request(cookies: ['session' => 'abc', 'theme' => 'light mode'], server: $basic, content: '');
$array = ['foo.bar' => [1, null, false, 'x y']];
$list = new Request(cookies: $array, server: $basic, content: '');
$listText = $line."Cookie: foo.bar%5B0%5D=1; foo.bar%5B2%5D=0; foo.bar%5B3%5D=x%20y\r\n\r\n";
$nested = new Request(cookies: ['a b' => ['c' => ['d' => '+e']]], server: $basic, content: '');
$mixed = new Request(cookies: [1 => 'x', 'on' => true, 'off' => false, 'n' => null], server: $basic, content: '');
$blank = new Request(cookies: ['empty' => []], server: $basic, content: '');
$locale = new Request();
$explicit = new Request();
$explicit->setLocale('en_US');
$format = new Request(attributes: ['_format' => 'json']);
$cases = [
    'renderHeadersEmpty' => [static fn () => (string) $none, ''],
    'renderHeader' => [static fn () => (string) $one, "Http2-Settings: on\r\n"],
    'renderHeaders' => [static fn () => (string) $body->headers, $headerText],
    'renderRepeated' => [static fn () => (string) $multi, $repeated],
    'renderSorted' => [static fn () => (string) $many, $sorted],
    'renderNewRepeated' => [static fn () => (string) new HeaderBag($values), $repeated],
    'renderNewSorted' => [static fn () => (string) new HeaderBag($fields), $sorted],
    'renderEmpty' => [static fn () => (string) $empty, $line."\r\n"],
    'renderBody' => [static fn () => (string) $body, $full],
    'renderBinary' => [static fn () => (string) $binary, $line."\r\n\xff\0\r\n"],
    'renderLarge' => [static fn () => (string) $large, $largeText],
    'renderScalarCookies' => [static fn () => (string) $scalar, $line."Cookie: session=abc; theme=light mode\r\n\r\n"],
    'renderListCookie' => [static fn () => (string) $list, $listText],
    'renderNestedCookie' => [static fn () => (string) $nested, $line."Cookie: a%20b%5Bc%5D%5Bd%5D=%2Be\r\n\r\n"],
    'renderMixedCookies' => [static fn () => (string) $mixed, $line."Cookie: 1=x; on=1; off=; n=\r\n\r\n"],
    'renderEmptyCookie' => [static fn () => (string) $blank, $line."Cookie: \r\n\r\n"],
    'renderNewEmpty' => [static fn () => (string) new Request(server: $basic, content: ''), $line."\r\n"],
    'renderNewBody' => [static fn () => (string) new Request(server: $api, content: 'body'), $full],
    'renderNewList' => [static fn () => (string) new Request(cookies: $array, server: $basic, content: ''), $listText],
    'renderNewInput' => [static fn () => (string) new Request(server: $basic), $line."\r\n"],
    'localeDefault' => [static function () use ($locale) {
        $locale->setDefaultLocale('fr_CA');

        return $locale->getLocale();
    }, 'fr_CA'],
    'localeExplicit' => [static function () use ($explicit) {
        $explicit->setLocale('it_IT');

        return $explicit->getLocale();
    }, 'it_IT'],
    'localePreserved' => [static function () use ($explicit) {
        $explicit->setDefaultLocale('zh_TW');

        return $explicit->getDefaultLocale();
    }, 'zh_TW'],
    'localeNew' => [static function () {
        $request = new Request();
        $request->setDefaultLocale('fr_CA');

        return $request->getLocale();
    }, 'fr_CA'],
    'routeFormatAbsent' => [static fn () => $empty->getRequestFormat(), 'html'],
    'routeFormatNull' => [static fn () => $empty->getRequestFormat(null), null],
    'routeFormatCached' => [static fn () => $format->getRequestFormat(), 'json'],
    'routeFormatNew' => [static fn () => (new Request(attributes: ['_format' => 'xml']))->getRequestFormat(), 'xml'],
];

$measurements = [];
foreach ($cases as $name => [$operation, $expected]) {
    for ($i = 0; $i < 100; ++$i) {
        if ($operation() !== $expected) {
            throw new LogicException('Unexpected warmup result for '.$name);
        }
    }

    $start = hrtime(true);
    for ($i = 0; $i < $iterations; ++$i) {
        if ($operation() !== $expected) {
            throw new LogicException('Unexpected result for '.$name);
        }
    }
    $measurements[$name] = (hrtime(true) - $start) / $iterations;
}

echo json_encode($measurements, \JSON_THROW_ON_ERROR);
