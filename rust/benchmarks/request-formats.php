<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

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

$json = new Request(server: ['CONTENT_TYPE' => 'application/json; charset=utf-8', 'HTTP_ACCEPT' => 'application/vnd.api+json']);
$absent = new Request();
$problem = new Request(server: ['CONTENT_TYPE' => 'application/problem+json']);
$route = new Request(attributes: ['_format' => 'xml']);
$negotiated = new Request(server: ['HTTP_ACCEPT' => 'image/png, application/ld+json;q=0.9, application/xml;q=0.5']);
$empty = new Request(server: ['HTTP_ACCEPT' => 'image/png']);
$fresh = clone $negotiated;
$negotiated->getAcceptableContentTypes();
$prepared = clone $negotiated;
$unreadRoute = clone $route;
$json->setFormat('vendor', ['application/acme', 'application/foo']);
$json->setFormat('exact', 'application/acme; version=3');
$json->setFormat('latest', 'application/acme');

$preferences = new Request(server: [
    'HTTP_ACCEPT_CHARSET' => 'iso-8859-1;q=0.5, utf-8',
    'HTTP_ACCEPT_ENCODING' => 'gzip;q=0.95, br, identity;q=0',
    'HTTP_ACCEPT' => '*/*;q=0.1, text/plain;q=0.7, image/*;q=0.7',
]);

$cases = [
    'mimeJson' => [static fn () => $json->getMimeType('json'), 'application/json'],
    'mimeUnknown' => [static fn () => $json->getMimeType('unknown'), null],
    'mimeRegistered' => [static fn () => $json->getMimeType('vendor'), 'application/acme'],
    'mimeList' => [static fn () => Request::getMimeTypes('xml'), ['text/xml', 'application/xml', 'application/x-xml']],
    'mimeEmpty' => [static fn () => Request::getMimeTypes('unknown'), []],
    'formatJson' => [static fn () => $json->getFormat('application/json'), 'json'],
    'formatJsonApi' => [static fn () => $json->getFormat('application/vnd.api+json'), 'jsonapi'],
    'formatCanonical' => [static fn () => $json->getFormat(' application/json ; charset=UTF-8'), 'json'],
    'formatLastAlias' => [static fn () => $json->getFormat('application/acme'), 'latest'],
    'formatExact' => [static fn () => $json->getFormat('application/acme; version=3'), 'exact'],
    'formatUnknown' => [static fn () => $json->getFormat('text/unknown'), null],
    'formatNull' => [static fn () => $json->getFormat(null), null],
    'formatUnknownSuffix' => [static fn () => $json->getFormat('application/acme+quux', true), null],
    'formatSuffix' => [static fn () => $json->getFormat('application/acme+foo+json; v=1'), 'json'],
    'formatSubtype' => [static fn () => $json->getFormat('text/x-custom', true), 'custom'],
    'formatBinary' => [static fn () => $json->getFormat("image/x-bin\xff", true), "bin\xff"],
    'suffixJson' => [static fn () => Request::getStructuredSuffixFormat('application/vnd.api+json'), 'json'],
    'suffixParams' => [static fn () => Request::getStructuredSuffixFormat('application/acme+ber; version=1'), 'asn1'],
    'suffixAbsent' => [static fn () => Request::getStructuredSuffixFormat('application/json'), null],
    'suffixOther' => [static fn () => Request::getStructuredSuffixFormat('image/svg+xml'), null],
    'suffixNull' => [static fn () => Request::getStructuredSuffixFormat(null), null],
    'formatContentJson' => [static fn () => $json->getContentTypeFormat(), 'json'],
    'formatContentProblem' => [static fn () => $problem->getContentTypeFormat(), 'problem'],
    'formatContentMissing' => [static fn () => $absent->getContentTypeFormat(), null],
    'preferredRoute' => [static fn () => $route->getPreferredFormat(), 'xml'],
    'preferredAccept' => [static fn () => $negotiated->getPreferredFormat(), 'jsonld'],
    'preferredUnknown' => [static fn () => $empty->getPreferredFormat('default'), 'default'],
    'preferredMissing' => [static fn () => $absent->getPreferredFormat(null), null],
    'preferredNewRoute' => [static fn () => (clone $unreadRoute)->getPreferredFormat(), 'xml'],
    'preferredNewAccept' => [static fn () => (clone $prepared)->getPreferredFormat(), 'jsonld'],
    'preferredParseAccept' => [static fn () => (clone $fresh)->getPreferredFormat(), 'jsonld'],
    'acceptValues' => [static fn () => (clone $fresh)->getAcceptableContentTypes(), ['image/png', 'application/ld+json', 'application/xml']],
    'acceptCharsets' => [static fn () => (clone $preferences)->getCharsets(), ['utf-8', 'iso-8859-1']],
    'acceptEncodings' => [static fn () => (clone $preferences)->getEncodings(), ['br', 'gzip', 'identity']],
    'acceptWildcard' => [static fn () => (clone $preferences)->getAcceptableContentTypes(), ['text/plain', 'image/*', '*/*']],
    'formatExchange' => [static fn () => [$json->getContentTypeFormat(), $json->getPreferredFormat(), $json->getMimeType('jsonapi')], ['json', 'jsonapi', 'application/vnd.api+json']],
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
