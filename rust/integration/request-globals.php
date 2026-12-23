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

use function array_keys as globalArrayKeys;
use function symfony_rust_empty_uploads as emptyUploads;
use function symfony_rust_parse_globals as parseGlobals;

require \dirname(__DIR__).'/test-runtime/vendor/autoload.php';

$native = 'rust' === $argv[1];
if ($native !== \extension_loaded('symfony_rust') || ($native && !\function_exists('symfony_rust_parse_globals'))) {
    throw new \LogicException('Unexpected request extension.');
}

function request_parse_body(): array
{
    ++$GLOBALS['reads'];
    if ($GLOBALS['fail']) {
        throw new \RequestParseBodyException('Invalid form.');
    }

    return [['body' => 'parsed'], ['missing' => $GLOBALS['upload']]];
}

$upload = ['error' => \UPLOAD_ERR_NO_FILE, 'name' => '', 'type' => '', 'tmp_name' => '', 'size' => 0];
$keys = 0;
$early = 'early' === ($argv[2] ?? '');
if (!$early) {
    if ($native && null !== emptyUploads(['missing' => $upload])) {
        throw new \LogicException('An external call claimed the FileBag site.');
    }
    new FileBag(['missing' => $upload]);
}

// Declaring a local function after the first upload must leave already
// resolved call sites alone. An early override must see both lookups.
if (isset($argv[1])) {
    function array_keys(array $values, mixed ...$args): array
    {
        if (isset($values['tmp_name'])) {
            ++$GLOBALS['keys'];
        }

        return globalArrayKeys($values, ...$args);
    }
}

$reads = $factories = 0;
$factory = static function (...$arguments) use (&$factories): Request {
    ++$factories;

    return new Request(...$arguments);
};
$_POST = ['body' => 'original'];
$_GET = ['q' => 'one'];
$_COOKIE = [];
$_FILES = ['original' => $upload];
$method = null;
$_SERVER = ['REQUEST_METHOD' => &$method];
$methods = ['PUT', 'DELETE', 'PATCH', 'QUERY', "PATCH\0", "PUT\xff", 'query', 'GET', 'POST', false, 0, [], null];
for ($i = 0; $i < 4096; ++$i) {
    $method = $methods[$i % \count($methods)];
    $parse = \in_array($method, ['PUT', 'DELETE', 'PATCH', 'QUERY'], true);
    $fail = 0 === $i % 3;
    $custom = 0 === $i % 5;
    Request::setFactory($custom ? $factory : null);
    if ($native && ($parse !== parseGlobals($_SERVER)
        || null !== parseGlobals(new \ArrayObject()))) {
        throw new \LogicException('Unexpected method decision.');
    }
    $before = [$reads, $factories, $keys];
    $request = Request::createFromGlobals();
    $parsed = $parse && !$fail;
    if ([$before[0] + (int) $parse, $before[1] + (int) $custom, $before[2] + ($early ? 2 : 0)] !== [$reads, $factories, $keys]
        || $request->request->all() !== ($parsed ? ['body' => 'parsed'] : $_POST)
        || $request->files->all() !== [($parsed ? 'missing' : 'original') => null]) {
        throw new \LogicException('Unexpected globals at iteration '.$i);
    }
}
Request::setFactory(null);

echo "Request globals passed 4096 iterations.\n";
