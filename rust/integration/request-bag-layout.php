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

if (!extension_loaded('symfony_rust')) {
    throw new LogicException('The extension is required.');
}

$reflection = new ReflectionClass(Request::class);
$publish = Closure::bind(static function (Request $request): bool {
    Request::$writingBags = true;
    try {
        return symfony_rust_request_bags($request, ['body' => 1], ['q' => 2], ['route' => 3], ['id' => 4], [], ['TEST' => 5]);
    } finally {
        Request::$writingBags = false;
    }
}, null, Request::class);

foreach ([false, true] as $warm) {
    $request = $reflection->newInstanceWithoutConstructor();
    if (!$publish($request) || ['body' => 1] !== $request->request->all() || ['q' => 2] !== $request->query->all()
        || ['route' => 3] !== $request->attributes->all() || ['id' => 4] !== $request->cookies->all()
        || [] !== $request->files->all() || ['TEST' => 5] !== $request->server->all()) {
        throw new LogicException('Unexpected request bags.');
    }
    if ($warm && $first->query === $request->query) {
        throw new LogicException('Two requests share the same query bag.');
    }
    $first = $request;
}

// Any initialized slot must reject the entire plan before the first write.
foreach (['request', 'query', 'attributes', 'cookies', 'files', 'server'] as $name) {
    $partial = $reflection->newInstanceWithoutConstructor();
    $reflection->getProperty($name)->setRawValue($partial, $first->$name);
    $before = (array) $partial;
    if ($publish($partial) || $before !== (array) $partial) {
        throw new LogicException('The binding changed a partially initialized request.');
    }
}

$ghost = $reflection->newLazyGhost(static function () {
    throw new LogicException('The binding initialized a lazy request.');
});
if ($publish($ghost) || !$reflection->isUninitializedLazyObject($ghost)) {
    throw new LogicException('The binding accepted a lazy request.');
}
