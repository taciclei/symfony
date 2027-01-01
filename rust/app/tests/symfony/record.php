<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

// Writes the responses that the tests expect, with the original Symfony:
// CACHE=<directory> php record.php <src of Symfony> <vendor/autoload.php> <cases.json> <responses.json>
// The second argument gives the packages that are not in Symfony, such as psr/log.
use Symfony\Component\HttpFoundation\Request;

[, $source, $vendor, $cases, $responses] = $argv;
if (extension_loaded('symfony_rust')) {
    exit("Run this without the extension.\n");
}
$loader = require $vendor;
spl_autoload_register(static function (string $class) use ($source): void {
    if (preg_match('/^Symfony\\\\(Component|Bundle)\\\\/', $class) && is_file($file = $source.'/'.strtr($class, '\\', '/').'.php')) {
        require $file;
    }
}, true, true);
require __DIR__.'/app.php';

$kernel = new Shop\Kernel('record', false);
$output = [];
foreach (json_decode(file_get_contents($cases), true, 512, \JSON_THROW_ON_ERROR) as $name => $case) {
    // The defaults of Request::create() belong to a browser.
    $server = ['HTTP_ACCEPT' => null, 'HTTP_ACCEPT_LANGUAGE' => null, 'HTTP_ACCEPT_CHARSET' => null, 'HTTP_USER_AGENT' => null, 'CONTENT_TYPE' => null];
    foreach ($case['headers'] ?? [] as $header => $value) {
        $key = strtoupper(strtr($header, '-', '_'));
        $server['CONTENT_TYPE' === $key ? $key : 'HTTP_'.$key] = $value;
    }
    $body = $case['body'] ?? '';
    $form = [];
    if (str_starts_with($server['CONTENT_TYPE'] ?? '', 'application/x-www-form-urlencoded')) {
        parse_str($body, $form);
    }
    $request = Request::create('http://localhost'.$case['uri'], $case['method'] ?? 'GET', $form, [], [], $server, $body);
    foreach ($server as $key => $value) {
        if (null === $value) {
            $request->server->remove($key);
            $request->headers->remove(preg_replace('/^HTTP_/', '', $key));
        }
    }
    $response = $kernel->handle($request);
    $kernel->terminate($request, $response);
    $headers = array_map(static fn ($values) => implode(', ', $values), $response->headers->all());
    unset($headers['date']);
    $output[$name] = ['status' => $response->getStatusCode(), 'headers' => $headers, 'body' => $response->getContent()];
}
file_put_contents($responses, json_encode($output, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR)."\n");
