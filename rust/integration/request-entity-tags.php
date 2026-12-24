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

use function symfony_rust_etag_split_builtin as builtinSplit;
use function symfony_rust_request_etags as readETags;

require \dirname(__DIR__).'/test-runtime/vendor/autoload.php';

$native = 'rust' === $argv[1];
$early = 'early' === $argv[2];
if ($native !== \extension_loaded('symfony_rust') || ($native && (!\function_exists('symfony_rust_request_etags') || !builtinSplit()))) {
    throw new \LogicException('Unexpected entity tag backend.');
}

$request = new Request(server: ['HTTP_IF_NONE_MATCH' => '"a", W/"b"']);
$tags = ['"a"', 'W/"b"'];
if (!$early && $tags !== $request->getETags()) {
    throw new \LogicException('Unexpected initial split.');
}
if ($native) {
    $lazy = (new \ReflectionClass(Request::class))->newLazyGhost(static function () {
        throw new \LogicException('Unexpected initialization.');
    });
    if ($tags !== readETags($request) || null !== readETags($lazy) || null !== readETags(new class extends Request {}) || null !== readETags(null)) {
        throw new \LogicException('Unexpected native entity tag decision.');
    }
    foreach (["x,\vy", "\xff", str_repeat('a', 513)] as $value) {
        $request->headers->set('If-None-Match', $value);
        if (null !== readETags($request)) {
            throw new \LogicException('PCRE should handle this input.');
        }
    }
}

$shadow = 0;
eval(<<<'PHP'
    namespace Symfony\Component\HttpFoundation;
    function preg_split(...$args): array
    {
        ++$GLOBALS['shadow'];

        return $args;
    }
    PHP);
if ($native && builtinSplit()) {
    throw new \LogicException('Missing local split function.');
}
for ($i = 0; $i < 4096; ++$i) {
    $line = $i % 2 ? '"a", W/"b"' : " \t,c,\v";
    $request->headers->set('If-None-Match', $line);
    $expected = $early ? ['/\s*,\s*/', $line, -1, \PREG_SPLIT_NO_EMPTY] : ($i % 2 ? $tags : ['c']);
    if ($expected !== $request->getETags() || $shadow !== ($early ? $i + 1 : 0)) {
        throw new \LogicException('Unexpected split at iteration '.$i);
    }
}

echo "Entity tags passed 4096 iterations.\n";
