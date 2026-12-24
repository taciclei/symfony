<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpKernel\Controller\ArgumentResolver;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

[, $hook, $timing] = $argv;
$reader = new RequestAttributeValueResolver();
$request = new Request(attributes: ['id' => '07', 'flag' => 'no']);
$id = new ArgumentMetadata('id', 'int', false, false, null);
$flag = new ArgumentMetadata('flag', 'bool', false, false, null);
$read = static fn () => [$reader->resolve($request, $id), $reader->resolve($request, $flag)];

if ('late' === $timing && [[7], [false]] !== $read()) {
    throw new \RuntimeException('Unexpected initial argument conversion.');
}
if ('integer' === $timing && [7] !== $reader->resolve($request, $id)) {
    throw new \RuntimeException('Unexpected integer argument.');
}
if ('contains' === $hook) {
    function str_contains(string $haystack, string $needle): bool
    {
        return true;
    }

    $expected = 'early' === $timing ? [['07'], ['no']] : [[7], [false]];
} else {
    function filter_var(mixed $value, int $filter, array $options): bool
    {
        return true;
    }

    $expected = [[7], ['late' !== $timing]];
}

if ($read() !== $expected || $read() !== $expected) {
    throw new \RuntimeException('A controller resolver changed a previously resolved function.');
}
