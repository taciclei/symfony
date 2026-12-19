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
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\UrlHelper;

require dirname(__DIR__).'/test-runtime/vendor/autoload.php';

$native = 'rust' === $argv[1];
if ($native !== extension_loaded('symfony_rust')) {
    throw new LogicException('Unexpected extension state.');
}

if ($native) {
    $directory = new ReflectionFunction('symfony_rust_url_directory');
    $suffix = new ReflectionFunction('symfony_rust_url_suffix');
    foreach ([[$directory, ['prefix', 'path', 'operations']], [$suffix, ['uri', 'info', 'path']]] as [$function, $names]) {
        if (3 !== $function->getNumberOfRequiredParameters() || 'mixed' !== (string) $function->getReturnType()) {
            throw new LogicException('Unexpected signature for '.$function->getName());
        }
        foreach ($function->getParameters() as $index => $parameter) {
            $type = 'operations' === $names[$index] ? 'array' : 'mixed';
            if ($names[$index] !== $parameter->getName() || $type !== (string) $parameter->getType()
                || !$parameter->getAttributes(SensitiveParameter::class)) {
                throw new LogicException('Unexpected parameter for '.$function->getName());
            }
        }
    }

    $directory = $directory->getClosure();
    $suffix = $suffix->getClosure();
    $operations = [[], true, true, true, true, true];
    foreach ([false, true] as $direct) {
        try {
            $direct ? symfony_rust_url_directory('/a', 'b', false) : $directory('/a', 'b', false);
            throw new LogicException('Invalid URL operations were accepted.');
        } catch (TypeError $exception) {
            if ('Invalid value given for argument `operations`.' !== $exception->getMessage()) {
                throw $exception;
            }
        }
        try {
            $direct ? symfony_rust_url_suffix('/', [], '') : $suffix('/', [], '');
            throw new LogicException('Invalid URL component was accepted.');
        } catch (Exception $exception) {
            if (Exception::class !== $exception::class || 'Expected a URL component.' !== $exception->getMessage()) {
                throw $exception;
            }
        }
    }

    $failure = new LogicException('Position lookup failed.');
    $hooks = ['position' => static function () use ($failure, $operations) {
        if ('/a/b' !== symfony_rust_url_directory('/a/x', 'b', $operations)) {
            throw new LogicException('Reentrant URL lookup failed.');
        }

        throw $failure;
    }];
    try {
        symfony_rust_url_directory('/dir/page', 'item', [$hooks, true, true, true, false, true]);
        throw new LogicException('A URL callback failure was lost.');
    } catch (LogicException $exception) {
        if ($exception !== $failure) {
            throw $exception;
        }
    }
}

$request = new class extends Request {
    public string $info = '';
    public string $uri = '';

    public function &getRequestUri(): string
    {
        return $this->uri;
    }

    public function &getPathInfo(): string
    {
        $this->uri = '/changed?later';

        return $this->info;
    }

    public function getBaseUrl(): string
    {
        return '/base';
    }

    public function getSchemeAndHttpHost(): string
    {
        return 'https://example.test';
    }

    public function getUriForPath(string $path): string
    {
        return 'https://example.test/base'.$path;
    }
};
$helper = new UrlHelper(new RequestStack([$request]));
for ($i = 0; $i < 4096; ++$i) {
    $dir = '/'.str_repeat("a\0\xff", $i % 97).'/';
    $item = 'item'.$i;
    $info = $request->info = $dir.($i & 1 ? 'page' : '');
    if ('https://example.test/base'.$dir.$item !== $helper->getAbsoluteUrl($item)) {
        throw new LogicException('Sibling URL mismatch at iteration '.$i);
    }

    $front = 0 === $i % 7;
    $request->info = $front ? '/' : $info;
    $query = ['', '?', '?0', "?a=\0\xff?b"][$i % 4];
    $uri = $request->uri = '/base'.($front ? '' : $info).$query;
    $path = ['', '#id', '?new=1'][$i % 3];
    $tail = ('?new=1' === $path ? '' : $query).$path;
    if ('https://example.test/base'.($front ? '' : $info).$tail !== $helper->getAbsoluteUrl($path)) {
        throw new LogicException('Current URL mismatch at iteration '.$i);
    }

    if ($native) {
        $expected = $front ? [$tail] : $info.$tail;
        if ($dir.$item !== symfony_rust_url_directory($info, $item, $operations)
            || $dir.$item !== $directory(operations: $operations, path: $item, prefix: $info)
            || $expected !== symfony_rust_url_suffix($uri, $request->info, $path)
            || $expected !== $suffix(path: $path, uri: $uri, info: $request->info)) {
            throw new LogicException('URL operation mismatch at iteration '.$i);
        }
    }
}

echo "URL parts passed 4096 iterations.\n";
