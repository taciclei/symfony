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
use Symfony\Component\HttpFoundation\ServerBag;

$loader = require dirname(__DIR__, 2).'/vendor/autoload.php';
header('Content-Type: application/json');
$case = (int) $_SERVER['HTTP_X_CASE'];
if (3 === $case) {
    $_SERVER['IIS_WasUrlRewritten'] = 1;
    $_SERVER['UNENCODED_URL'] = '/edge//item';
} elseif (4 === $case || 5 === $case) {
    Request::setTrustedProxies(['REMOTE_ADDR'], Request::HEADER_X_FORWARDED_PREFIX);
} elseif (6 === $case) {
    unset($_SERVER['REQUEST_URI']);
    $_SERVER['ORIG_PATH_INFO'] = '/legacy/item';
}
Request::setFactory(static fn (...$arguments) => new class(...$arguments) extends Request {
    public array $frames = [];

    public function getRequestUri(): string
    {
        $this->frames = array_merge($this->frames, array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'));

        return parent::getRequestUri();
    }

    public function getQueryString(): ?string
    {
        $this->frames = array_merge($this->frames, array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'));

        return parent::getQueryString();
    }
});
$request = Request::createFromGlobals();
Request::setFactory(null);
$server = new class($request->server->all()) extends ServerBag {
    public array $frames = [];

    public function get(string $key, mixed $default = null): mixed
    {
        $this->frames = array_merge($this->frames, array_column(debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS), 'function'));

        return parent::get($key, $default);
    }
};
(new ReflectionProperty(Request::class, 'server'))->setRawValue($request, $server);
$values = [$request->getRequestUri(), $request->getBaseUrl(), $request->getBasePath(), $request->getPathInfo(), $request->getUri(), $request->getRelativeUriForPath('/other/file:part')];
$paths = [];
foreach (['prepare_uri', 'iis', 'prepare_base', 'prepare_path', 'assemble_uri'] as $operation) {
    $paths[$operation] = in_array('symfony_rust_request_'.$operation, [...$server->frames, ...$request->frames], true);
}
echo json_encode([
    'pid' => getmypid(), 'native' => extension_loaded('symfony_rust'), 'paths' => $paths,
    'authoritative' => $loader->isClassMapAuthoritative(), 'values' => $values,
    'remaining' => array_intersect_key($server->all(), array_flip(['IIS_WasUrlRewritten', 'UNENCODED_URL', 'ORIG_PATH_INFO'])),
], \JSON_THROW_ON_ERROR);
