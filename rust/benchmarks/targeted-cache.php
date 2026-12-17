<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\HttpFoundation\HeaderBag;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpFoundation\TargetedCacheControl;

require dirname(__DIR__).'/test-runtime/vendor/autoload.php';

[, $mode, $directory, $iterations] = $argv;
$iterations = (int) $iterations;
if (('rust' === $mode) !== extension_loaded('symfony_rust') || !(opcache_get_status(false)['opcache_enabled'] ?? false)) {
    throw new RuntimeException('Unexpected extension or OPcache state.');
}

if ('php' === $mode) {
    // Prepend only the pinned component. Both backends use the same dependencies.
    spl_autoload_register(static function (string $class) use ($directory): void {
        $prefix = 'Symfony\\Component\\HttpFoundation\\';
        if (str_starts_with($class, $prefix)) {
            $file = $directory.'/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
            if (is_file($file)) {
                require $file;
            }
        }
    }, true, true);
}

foreach ([Response::class, HeaderBag::class, HeaderUtils::class, ResponseHeaderBag::class, TargetedCacheControl::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected component source for '.$class);
    }
}

$header = 'max-age=300, public, stale-if-error=75';
$values = ['max-age' => '300', 'public' => true, 'stale-if-error' => '75'];
$parts = [['max-age', '300'], ['public'], ['stale-if-error', '75']];
$response = new Response();
$response->headers->set('CDN-Cache-Control', $header);
$response->headers->set('Edge-Cache-Control', ['max-age=300, public', 'stale-if-error=75']);
$response->headers->set('Proxy-Cache-Control', 'x-note="a,b", private');
$cdn = $response->cacheControl('CDN');
$edge = $response->cacheControl('Edge');
$proxy = $response->cacheControl('Proxy');
$empty = $response->cacheControl('Other');
$changing = $response->cacheControl('Changing')->setMaxAge(0);
$cases = [
    // The constructor stays in PHP and serves as a control.
    'target create' => [static fn () => $response->cacheControl('CDN') instanceof TargetedCacheControl, true],
    'target empty' => [static fn () => $empty->all(), []],
    'target all' => [static fn () => $cdn->all(), $values],
    'target multiple' => [static fn () => $edge->all(), $values],
    'target quoted' => [static fn () => $proxy->get('X-Note'), 'a,b'],
    'target get' => [static fn () => $cdn->get('Max-Age'), '300'],
    'target has' => [static fn () => $cdn->has('PUBLIC'), true],
    'target alternate' => [static function () use ($cdn, $edge) {
        static $next = false;
        $next = !$next;

        return ($next ? $cdn : $edge)->all();
    }, $values],
    'target set' => [static fn () => $cdn->setMaxAge(300) === $cdn, true],
    'target pair' => [static fn () => $cdn->setPrivate()->setPublic() === $cdn, true],
    'target remove' => [static fn () => $cdn->setNoStore()->remove('no-store') === $cdn, true],
    'target varying age' => [static function () use ($changing) {
        static $age = 0;

        return $changing->setMaxAge(++$age)->get('max-age') === (string) $age;
    }, true],
    'header split' => [static fn () => HeaderUtils::split($header, ',='), $parts],
    'header combine' => [static fn () => HeaderUtils::combine($parts), $values],
    'header render' => [static fn () => HeaderUtils::toString($values, ','), $header],
    'header render quoted' => [static fn () => HeaderUtils::toString(['x' => 'a,b', 'y' => 'c"d'], ','), 'x="a,b", y="c\\"d"'],
];

$measurements = [];
foreach ($cases as $name => [$operation, $expected]) {
    for ($i = 0; $i < 100; ++$i) {
        if ($operation() !== $expected) {
            throw new LogicException('Unexpected warmup result for '.$name);
        }
    }
    $start = hrtime(true);
    for ($i = 0; $i < $iterations; ++$i) {
        if ($operation() !== $expected) {
            throw new LogicException('Unexpected result for '.$name);
        }
    }
    $measurements[$name] = (hrtime(true) - $start) / $iterations;
    if ($cdn->all() !== $values || $response->headers->get('CDN-Cache-Control') !== $header) {
        throw new LogicException('Unexpected cache directives after '.$name);
    }
}

echo json_encode($measurements, \JSON_THROW_ON_ERROR);
