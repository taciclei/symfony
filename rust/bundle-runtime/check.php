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

if ('preload' === ($argv[2] ?? null)) {
    foreach ([AbstractRecursivePass::class, AutowireRequiredMethodsPass::class, AutowireRequiredPropertiesPass::class] as $class) {
        if (!class_exists($class, false)) {
            throw new LogicException('Missing preloaded class '.$class);
        }
    }
}

require __DIR__.'/vendor/autoload.php';

$native = 'rust' === $argv[1];
if ($native !== extension_loaded('symfony_rust') || InstalledVersions::isInstalled('symfony/symfony')) {
    throw new LogicException('Unexpected installed backend.');
}
if (!class_exists(Products::class)) {
    throw new LogicException('The installed autoloader did not find the controller.');
}
if ($native && (!function_exists('symfony_rust_required_members') || !function_exists('symfony_rust_required_walk')
    || ['setView'] !== symfony_rust_required_members(Products::class, true) || ['em'] !== symfony_rust_required_members(Products::class, false))) {
    throw new LogicException('Missing native selection.');
}
$kernel = new Kernel('prod', false);
$cold = !is_file($kernel->getCacheDir().'/App_KernelProdContainer.php');
$kernel->boot();
if ($native && $cold) {
    foreach ([AbstractRecursivePass::class => 'required', AutowireRequiredMethodsPass::class => 'enabled', AutowireRequiredPropertiesPass::class => 'enabled'] as $class => $flag) {
        $method = new ReflectionMethod($class, 'processValue');
        if (true !== ($method->getStaticVariables()[$flag] ?? null) || !str_starts_with($method->getFileName(), __DIR__.'/vendor/symfony/dependency-injection/')) {
            throw new LogicException('Missing native execution for '.$class);
        }
    }
}

$em = $kernel->getContainer()->get(Products::class)->em;
(new SchemaTool($em))->createSchema([$em->getClassMetadata(Category::class), $em->getClassMetadata(Product::class)]);

$em->beginTransaction();
try {
    $em->persist(new Category('not committed'));
    $em->flush();
} finally {
    $em->rollback();
    $em->clear();
}
if (0 !== $em->getRepository(Category::class)->count([])) {
    throw new LogicException('An entity survived rollback.');
}

foreach ([
    ['GET', '/products', '', 200, 'empty', 0],
    ['POST', '/products', '', 422, 'invalid', 0],
    ['POST', '/products', 'A&B <1>', 303, '/products/1', 1],
    ['GET', '/products/1', '', 200, '<p>BOOKS · A&amp;B &lt;1&gt;</p>', 1],
    ['PUT', '/products/1', 'updated', 200, '<p>BOOKS · updated</p>', 1],
    ['GET', '/products', '', 200, '<p>BOOKS · updated</p>', 1],
    ['DELETE', '/products/1', '', 204, '', 0],
    ['GET', '/products', '', 200, 'empty', 0],
    ['GET', '/products/1', '', 404, null, 0],
    ['PATCH', '/products/1', '', 405, null, 0],
] as [$method, $uri, $name, $expected, $body, $count]) {
    $category = null;
    if ('GET' === $method && '/products/1' === $uri && 200 === $expected) {
        $category = $em->find(Product::class, 1)->category;
        if (!$em->isUninitializedObject($category)) {
            throw new LogicException('The relation was loaded before rendering.');
        }
    }
    $request = Request::create($uri, $method, ['name' => $name]);
    $response = $kernel->handle($request);
    $actual = $response->isRedirect() ? $response->headers->get('Location') : trim($response->getContent());
    if ($category && $em->isUninitializedObject($category)) {
        throw new LogicException('Twig did not load the related category.');
    }
    $kernel->terminate($request, $response);
    $em->clear();
    $rows = $em->getRepository(Product::class)->count([]);
    if ($response->getStatusCode() !== $expected || (null !== $body && $actual !== $body) || $rows !== $count) {
        throw new LogicException($method.' '.$uri.' returned '.$response->getStatusCode().' with '.$rows.' rows.');
    }
    echo json_encode([$method, $uri, $response->getStatusCode(), $response->headers->get('Allow'), $response->headers->get('Content-Type'), null !== $body ? $actual : null, $rows], \JSON_THROW_ON_ERROR), "\n";
}
$kernel->shutdown();
