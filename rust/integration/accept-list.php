<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\HttpFoundation\AcceptHeader;
use Symfony\Component\HttpFoundation\Request;

require dirname(__DIR__).'/test-runtime/vendor/autoload.php';

$native = 'rust' === $argv[1];
if ($native !== extension_loaded('symfony_rust')) {
    throw new LogicException('Unexpected extension state.');
}

AcceptHeader::fromString('text/html');
$request = new Request();
for ($i = 0; $i < 4096; ++$i) {
    $fresh = 'application/x-dynamic-'.$i;
    $raw = $i % 2 ? $fresh.', text/plain, '.$fresh : 'text/plain, '.$fresh.';Z="a,b";A=x;q=0.1';
    $expected = ['text/plain', $i % 2 ? $fresh : $fresh.';a=x;z="a,b"'];
    $request->initialize(server: ['HTTP_ACCEPT' => $raw]);
    if ($native && $expected !== symfony_rust_accept_read($request, 'accept')) {
        throw new LogicException('Native list unavailable after warmup.');
    }
    $copy = $request->getAcceptableContentTypes();
    if ($expected !== $copy) {
        throw new LogicException('Unexpected quality or duplicate order.');
    }
    $copy[0] = 'changed';
    $request->headers->set('Accept', 'replaced');
    if ($expected !== $request->getAcceptableContentTypes()) {
        throw new LogicException('Request cache changed after a copy.');
    }
}

echo "Accept lists passed 4096 iterations.\n";
