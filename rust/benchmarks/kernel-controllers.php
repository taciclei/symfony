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
use Symfony\Component\HttpKernel\Controller\ControllerResolver;

require dirname(__DIR__).'/test-runtime/vendor/autoload.php';

[, $mode, $directory, $iterations] = $argv;
$iterations = (int) $iterations;
if (('rust' === $mode) !== extension_loaded('symfony_rust') || !(opcache_get_status(false)['opcache_enabled'] ?? false)) {
    throw new RuntimeException('Unexpected extension or OPcache state.');
}

if ('php' === $mode) {
    spl_autoload_register(static function (string $class) use ($directory): void {
        $prefix = 'Symfony\\Component\\';
        if (str_starts_with($class, $prefix)) {
            $file = $directory.'/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
            if (is_file($file)) {
                require $file;
            }
        }
    }, true, true);
}

foreach ([Request::class, ControllerResolver::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

final class ControllerCandidate
{
    public function __invoke(): string
    {
        return 'invoked';
    }

    public function view(): string
    {
        return 'rendered';
    }
}

$resolver = new ControllerResolver();
$object = new ControllerCandidate();
$closure = static fn () => 'called';
$results = [];
$cases = [
    'missing' => [[], false],
    'null' => [['_controller' => null], false],
    'closure' => [['_controller' => $closure], $closure],
    'flag false' => [['_controller' => $closure, '_check_controller_is_allowed' => false], $closure],
    'invokable' => [['_controller' => $object], $object],
    'pair' => [['_controller' => [$object, 'view']], [$object, 'view']],
    'function' => [['_controller' => 'strlen'], 'strlen'],
    'class' => [['_controller' => ControllerCandidate::class], 'invoked'],
    'method' => [['_controller' => ControllerCandidate::class.'::view'], 'rendered'],
    'class pair' => [['_controller' => [ControllerCandidate::class, 'view']], 'rendered'],
    'allowed' => [['_controller' => [$object, 'view'], '_check_controller_is_allowed' => true], [$object, 'view']],
];
$resolver->allowControllers([ControllerCandidate::class]);
foreach ($cases as $name => [$attributes, $expected]) {
    $request = new Request(attributes: $attributes);
    for ($i = -100; $i < $iterations; ++$i) {
        if (0 === $i) {
            $start = hrtime(true);
        }
        $result = $resolver->getController($request);
    }
    $results[$name] = (hrtime(true) - $start) / $iterations;
    if (in_array($name, ['class', 'method', 'class pair'], true)) {
        $result = $result();
    }
    if ($expected !== $result) {
        throw new RuntimeException('Unexpected controller.');
    }
}

echo json_encode($results, \JSON_THROW_ON_ERROR);
