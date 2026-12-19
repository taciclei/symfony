<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpFoundation;

use Symfony\Component\HttpFoundation\Exception\JsonException;

use function get_debug_type as debugType;

require \dirname(__DIR__).'/test-runtime/vendor/autoload.php';

$native = 'rust' === $argv[1];
if ($native !== \extension_loaded('symfony_rust')) {
    throw new \LogicException('Unexpected extension state.');
}

$phase = $argv[2];
$check = static function (Request $request, string $method, string $type): void {
    try {
        $request->$method();
        throw new \LogicException('The scalar was accepted.');
    } catch (JsonException $error) {
        if (\sprintf('JSON content was expected to decode to an array, "%s" returned.', $type) !== $error->getMessage()) {
            throw new \LogicException('Unexpected decoder or type function in '.$method.'.', previous: $error);
        }
    }
};

$request = new Request(content: 'false');
$child = new class(content: 'true') extends Request {};
if ('array' === $phase) {
    $check($request, 'toArray', 'bool');
} elseif ('payload' === $phase) {
    $check($request, 'getPayload', 'bool');
} elseif ('inherited' === $phase) {
    $check($child, 'toArray', 'bool');
} elseif ('partial' === $phase) {
    if ([1] !== (new Request(content: '[1]'))->toArray()) {
        throw new \LogicException('Unexpected collection.');
    }
    (new Request(request: ['name' => 'example'], content: 'false'))->getPayload();
} elseif ('malformed' === $phase) {
    try {
        (new Request(content: '{'))->toArray();
        throw new \LogicException('A malformed body was accepted.');
    } catch (JsonException $error) {
        if (\JSON_ERROR_SYNTAX !== $error->getCode()) {
            throw $error;
        }
    }
} elseif ('helper' === $phase && $native) {
    // Calling the internal helper directly cannot resolve a public method.
    if ('bool' !== symfony_rust_body_decode($request, false) || 'bool' !== symfony_rust_body_decode($request, true)) {
        throw new \LogicException('Unexpected scalar classification.');
    }
}

// Declare both overrides only after the selected warmup. A JSON array or
// syntax error binds the decoder without reaching the type diagnostic.
if ($phase) {
    function json_decode($value, $assoc, $depth, $flags)
    {
        if (true !== $assoc || 512 !== $depth || (\JSON_BIGINT_AS_STRING | \JSON_THROW_ON_ERROR) !== $flags) {
            throw new \LogicException('Unexpected decoder options.');
        }

        return 17;
    }

    function get_debug_type($value)
    {
        return 'custom-'.debugType($value);
    }
}

$array = match ($phase) {
    'array', 'inherited' => 'bool',
    'partial', 'malformed' => 'custom-bool',
    default => 'custom-int',
};
$payload = 'payload' === $phase ? 'bool' : 'custom-int';
foreach ([$request, $child] as $source) {
    $check($source, 'toArray', $array);
    $check($source, 'getPayload', $payload);
}

echo "JSON scalar bindings passed.\n";
