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

if (('rust' === $argv[1]) !== extension_loaded('symfony_rust')) {
    throw new LogicException('Unexpected extension state.');
}

$internal = extension_loaded('symfony_rust') && !ini_get('opcache.preload');
foreach (['getClientIps', 'getContent', 'preferSafeContent'] as $name) {
    if ($internal !== new ReflectionMethod(Request::class, $name)->isInternal()) {
        throw new LogicException('Unexpected method binding for '.$name);
    }
}

// Exercise the actual namespaced input read, including a failed first load.
eval(<<<'PHP'
    namespace Symfony\Component\HttpFoundation;

    function file_get_contents($path)
    {
        if ('php://input' !== $path) {
            return \file_get_contents($path);
        }

        if (1 === ++$GLOBALS['inputReads']) {
            throw new \LogicException('First input read.');
        }

        return "input\0\xff";
    }
    PHP);

function exerciseRequestData(int $index): void
{
    global $inputReads;
    $inputReads = 0;
    $safe = (bool) ($index % 2);
    $server = ['HTTP_PREFER' => 'safe', 'HTTPS' => $safe ? 'on' : 'off'];
    $request = $index % 7 ? new Request(server: $server) : new class(server: $server) extends Request {};
    $reads = [];
    for ($i = 0; $i < 3; ++$i) {
        try {
            $reads[] = $request->getContent(asResource: false);
        } catch (LogicException $error) {
            $reads[] = $error->getMessage();
        }
        if ($request->preferSafeContent() !== $safe) {
            throw new RuntimeException('Unexpected preference at '.$index);
        }
        $request->headers->remove('Prefer');
        if ([$i ? '192.0.2.1' : null] !== $request->getClientIps()) {
            throw new RuntimeException('Unexpected address list at '.$index);
        }
        $request->server->set('REMOTE_ADDR', '192.0.2.1');
    }
    if (['First input read.', "input\0\xff", "input\0\xff"] !== $reads || 2 !== $inputReads) {
        throw new RuntimeException('The input wrapper was called out of order at '.$index);
    }

    $resource = $request->getContent(true);
    try {
        if ("input\0\xff" !== stream_get_contents($resource)) {
            throw new RuntimeException('Unexpected stream contents.');
        }
    } finally {
        fclose($resource);
    }
}

for ($index = 0; $index < 4096; ++$index) {
    exerciseRequestData($index);
}

echo "Request data checks passed 4096 iterations.\n";
