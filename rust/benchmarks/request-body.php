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

$json = new Request(content: '{"name":"example"}');
$empty = new Request(content: '');
$zero = new Request(content: '0');
$binary = new Request(content: "\0x\xff");
$form = new Request(request: ['name' => 'example'], content: 'ignored');
$complex = new Request(content: '{"id":1234567890123456789012345,"flags":[true,false],"nested":{"a":1}}');
$nested = ['id' => '1234567890123456789012345', 'flags' => [true, false], 'nested' => ['a' => 1]];
$collection = array_fill(0, 40, ['id' => 42, 'name' => 'example', 'data' => ['tag' => 'new', 'rows' => [1, 2, 3, 4]]]);
$large = new Request(content: json_encode($collection, \JSON_THROW_ON_ERROR));
$stream = fopen('php://temp', 'r+');
fwrite($stream, '{"ok":true}');
$streamed = new Request(content: $stream);
$syntax = new Request(content: '{');
$encoding = new Request(content: "\xff");
$scalar = new Request(content: 'false');
$error = static function (Request $request, bool $payload): array {
    try {
        $payload ? $request->getPayload() : $request->toArray();
    } catch (Symfony\Component\HttpFoundation\Exception\JsonException $e) {
        return [$e->getMessage(), $e->getCode(), $e->getPrevious()?->getMessage()];
    }

    throw new LogicException('Expected an invalid request body.');
};
$syntaxError = ['Could not decode request body.', \JSON_ERROR_SYNTAX, 'Syntax error'];
$encodingError = ['Could not decode request body.', \JSON_ERROR_UTF8, 'Malformed UTF-8 characters, possibly incorrectly encoded'];
$scalarError = ['JSON content was expected to decode to an array, "bool" returned.', 0, null];

$cases = [
    'bodyString' => [static fn () => $json->getContent(), '{"name":"example"}'],
    'bodyEmpty' => [static fn () => $empty->getContent(), ''],
    'bodyZero' => [static fn () => $zero->getContent(), '0'],
    'bodyBinary' => [static fn () => $binary->getContent(), "\0x\xff"],
    'bodyStream' => [static fn () => $streamed->getContent(), '{"ok":true}'],
    'bodyHandle' => [static fn () => $streamed->getContent(true), $stream],
    'bodyAsResource' => [static fn () => stream_get_contents($json->getContent(true)), '{"name":"example"}'],
    'bodyArray' => [static fn () => $json->toArray(), ['name' => 'example']],
    'bodyNested' => [static fn () => $complex->toArray(), $nested],
    'bodyCollection' => [static fn () => $large->toArray(), $collection],
    'bodyStreamJson' => [static fn () => $streamed->toArray(), ['ok' => true]],
    'bodyPayload' => [static fn () => $json->getPayload()->all(), ['name' => 'example']],
    'bodyNestedPayload' => [static fn () => $complex->getPayload()->all(), $nested],
    'bodyCollectionPayload' => [static fn () => $large->getPayload()->all(), $collection],
    'bodyStreamPayload' => [static fn () => $streamed->getPayload()->all(), ['ok' => true]],
    'bodyForm' => [static fn () => $form->getPayload()->all(), ['name' => 'example']],
    'bodyNoPayload' => [static fn () => $empty->getPayload()->all(), []],
    'bodyNoArray' => [static fn () => $error($empty, false), ['Request body is empty.', 0, null]],
    'bodySyntax' => [static fn () => $error($syntax, false), $syntaxError],
    'bodySyntaxPayload' => [static fn () => $error($syntax, true), $syntaxError],
    'bodyEncoding' => [static fn () => $error($encoding, false), $encodingError],
    'bodyEncodingPayload' => [static fn () => $error($encoding, true), $encodingError],
    'bodyScalar' => [static fn () => $error($scalar, false), $scalarError],
    'bodyScalarPayload' => [static fn () => $error($scalar, true), $scalarError],
    'bodyNewRequest' => [static fn () => (new Request(server: ['REQUEST_METHOD' => 'POST', 'CONTENT_TYPE' => 'application/json'], content: '{"id":42}'))->getPayload()->getInt('id'), 42],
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
