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

$native = 'rust' === $argv[1];
if ($native !== extension_loaded('symfony_rust') || ($native && !function_exists('symfony_rust_request_replacements'))) {
    throw new LogicException('Unexpected replacement backend.');
}

$request = new Request(attributes: ['_format' => 'xml'], server: ['HTTP_X_PAGE' => 'original']);
$other = new class extends Request {
    public function getRequestFormat(?string $default = 'html'): ?string
    {
        return 'custom';
    }
};
for ($i = 0; $i < 4096; ++$i) {
    $attributes = match ($i % 3) {
        0 => [],
        1 => ['_format' => null],
        2 => ['_format' => 'json'],
    };
    $server = $i % 2 ? ['HTTP_X_PAGE' => (string) $i] : null;
    $copy = $request->duplicate(query: ['id' => $i], attributes: $attributes, server: $server);
    if ($copy->query->get('id') !== $i || $copy->attributes->all() !== $attributes + ['_format' => 'xml']
        || $copy->headers->get('x-page') !== ($server['HTTP_X_PAGE'] ?? 'original')
        || $copy->getRequestFormat(null) !== ($attributes['_format'] ?? 'xml')) {
        throw new LogicException('Unexpected duplicate at '.$i);
    }
    if (0 === $i % 8 && 'custom' !== $other->duplicate()->getRequestFormat()) {
        throw new LogicException('A subclass lost its format override.');
    }
    if ($native && (!symfony_rust_request_replacements($copy, null, null, null, null, null, null)
        || false !== symfony_rust_request_replacements($copy, null, [], false, null, null, null)
        || $copy->query->get('id') !== $i
        || null !== symfony_rust_request_inherit_format($other, $copy)
        || false !== symfony_rust_request_inherit_format($request, $copy))) {
        throw new LogicException('Unexpected replacement plan.');
    }
}

echo "Request replacements passed 4096 iterations.\n";
