<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\HttpFoundation\Exception\JsonException;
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

$inputs = [
    'false' => ['false', 'bool'],
    'null' => ["  \rnull\n", 'null'],
    'max' => [(string) \PHP_INT_MAX, 'int'],
    'big' => [\PHP_INT_MIN.'0', 'string'],
    'float' => ['-1.505e-49', 'float'],
    'short' => ['"hôtel"', 'string'],
    'long' => ['"'.str_repeat('é', 512).'"', 'string'],
    'escaped' => ['"foo\nbar"', 'string'],
    'fallback' => [str_repeat('9', 4097), 'string'],
    'stream' => ['true', 'bool'],
];

$cases = [];
foreach ($inputs as $name => [$data, $kind]) {
    if ('stream' === $name) {
        $stream = fopen('php://temp', 'w+');
        fwrite($stream, $data);
        $data = $stream;
    }

    $request = new Request(content: $data);
    foreach (['toArray', 'getPayload'] as $reader) {
        $cases[$name.'-'.$reader] = [static function () use ($request, $reader) {
            try {
                $request->$reader();
            } catch (JsonException $e) {
                return [$e->getMessage(), $e->getCode(), $e->getPrevious()];
            }

            throw new LogicException('A scalar cannot represent a request array.');
        }, ['JSON content was expected to decode to an array, "'.$kind.'" returned.', 0, null]];
    }
}

// Fill each byte budget with whole characters before JSON encoding.
foreach ([16, 64, 256, 1024, 3968, 8192] as $length) {
    foreach (['ascii' => 'a', 'latin' => 'é', 'mixed' => 'abc語👋🏻', 'escaped' => "foo\nbar"] as $name => $atom) {
        $text = str_repeat($atom, intdiv($length, strlen($atom)));
        foreach (['scalar', 'object'] as $kind) {
            $value = 'object' === $kind ? ['name' => $text] : $text;
            $request = new Request(content: json_encode($value, \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR));
            $cases[$kind.'-'.$length.'-'.$name] = [static function () use ($request) {
                try {
                    return $request->toArray();
                } catch (JsonException $e) {
                    return $e->getMessage();
                }
            }, 'object' === $kind ? $value : 'JSON content was expected to decode to an array, "string" returned.'];
        }
    }
}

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
