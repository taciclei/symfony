<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use App\Entity\Category;
use App\Entity\Product;
use App\Kernel;
use App\Products;
use Composer\InstalledVersions;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Component\DependencyInjection\Compiler\AbstractRecursivePass;
use Symfony\Component\DependencyInjection\Compiler\AutowireRequiredMethodsPass;
use Symfony\Component\DependencyInjection\Compiler\AutowireRequiredPropertiesPass;
use Symfony\Component\HttpFoundation\Request;

$fpm = 'fpm-fcgi' === \PHP_SAPI;
if ($fpm) {
    $mode = $_SERVER['BENCH_BACKEND'];
    $phase = 'warm';
    $preload = $_SERVER['BENCH_PRELOAD'];
    $iterations = $_SERVER['BENCH_ITERATIONS'];
} else {
    [, $mode, $phase, $preload, $iterations] = $argv;
}
$iterations = (int) $iterations;
$native = 'rust' === $mode;
if ($native && (!function_exists('symfony_rust_required_members') || !function_exists('symfony_rust_required_walk') || !function_exists('symfony_rust_tagged_reset'))) {
    throw new LogicException('Missing native DI support.');
}
if ($native !== extension_loaded('symfony_rust') || $iterations < 1 || !(opcache_get_status(false)['opcache_enabled'] ?? false)) {
    throw new LogicException('Unexpected benchmark configuration.');
}
$passes = [AbstractRecursivePass::class => 'required', AutowireRequiredMethodsPass::class => 'enabled', AutowireRequiredPropertiesPass::class => 'enabled'];
if ('preload' === $preload) {
    $expected = $fpm ? [Request::class, Symfony\Component\DependencyInjection\ServicesResetter::class] : [Request::class, ...array_keys($passes)];
    foreach ($expected as $class) {
        if (!class_exists($class, false)) {
            throw new LogicException('Missing preloaded class '.$class);
        }
    }
}

$app = __DIR__;
require $app.'/vendor/autoload.php';

if (InstalledVersions::isInstalled('symfony/symfony') || !str_starts_with((new ReflectionClass(Kernel::class))->getFileName(), $app.'/src/')) {
    throw new LogicException('Unexpected application source.');
}
$kernel = new Kernel('prod', false);
$cold = 'cold' === $phase;
$cache = $kernel->getCacheDir().'/App_KernelProdContainer.php';
if ($cold === is_file($cache)) {
    throw new LogicException('Unexpected initial container state.');
}
$start = hrtime(true);
$kernel->boot();
$boot = hrtime(true) - $start;
if ($cold && $native) {
    foreach ($passes as $class => $flag) {
        $method = new ReflectionMethod($class, 'processValue');
        if (true !== ($method->getStaticVariables()[$flag] ?? null) || !str_starts_with($method->getFileName(), $app.'/vendor/symfony/dependency-injection/')) {
            throw new LogicException('Missing native execution for '.$class);
        }
    }
}

$em = $kernel->getContainer()->get('doctrine')->getManager();
if ($em !== $kernel->getContainer()->get(Products::class)->em) {
    throw new LogicException('The controller and registry must use the same entity manager.');
}
(new SchemaTool($em))->createSchema([$em->getClassMetadata(Category::class), $em->getClassMetadata(Product::class)]);
$results = hash_init('sha256');
$total = 0;
$iterations = $cold ? 1 : $iterations;
$warmups = $cold ? 0 : 3;
for ($id = 1; $id <= $iterations + $warmups; ++$id) {
    $item = '/products/'.$id;
    $transcript = [];
    $elapsed = 0;
    $previous = null;
    foreach ([
        ['GET', '/products', '', 200, 'empty'],
        ['POST', '/products', '', 422, 'invalid'],
        ['POST', '/products', 'A&B <1>', 303, $item],
        ['GET', $item, '', 200, '<p>BOOKS · A&amp;B &lt;1&gt;</p>'],
        ['PUT', $item, 'updated', 200, '<p>BOOKS · updated</p>'],
        ['GET', '/products', '', 200, '<p>BOOKS · updated</p>'],
        ['DELETE', $item, '', 204, ''],
        ['GET', '/products', '', 200, 'empty'],
        ['GET', $item, '', 404, null],
        ['PATCH', $item, '', 405, null],
    ] as [$method, $path, $name, $status, $body]) {
        $start = hrtime(true);
        $request = Request::create($path, $method, ['name' => $name]);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);
        $elapsed += hrtime(true) - $start;
        $actual = $response->isRedirect() ? $response->headers->get('Location') : trim($response->getContent());
        if ($response->getStatusCode() !== $status || (null !== $body && $actual !== $body)) {
            throw new LogicException($method.' '.$path.' returned '.$response->getStatusCode().' '.substr($actual, 0, 80));
        }
        if (303 === $status) {
            $previous = $em->find(Product::class, $id);
            if (!$previous) {
                throw new LogicException('Missing persisted product.');
            }
        } elseif (null !== $previous) {
            $current = $em->find(Product::class, $id);
            if (!$current || $previous === $current || $em->contains($previous) || $em->isUninitializedObject($current->category)) {
                throw new LogicException('Expected a fresh product and a rendered category after service reset.');
            }
            $previous = null;
        }
        $transcript[] = [$status, $response->headers->get('Allow'), $response->headers->get('Content-Type'), null !== $body ? $actual : null];
    }
    if (0 !== $em->getRepository(Product::class)->count([]) || $id !== $em->getRepository(Category::class)->count([])) {
        throw new LogicException('Unexpected database state.');
    }
    hash_update($results, json_encode($transcript, \JSON_THROW_ON_ERROR));
    if ($id > $warmups) {
        $total += $elapsed;
    }
}
$kernel->shutdown();
if ($fpm) {
    header('Content-Type: application/json');
}
echo json_encode([getmypid(), $boot, $total / $iterations, hash_final($results)], \JSON_THROW_ON_ERROR);
