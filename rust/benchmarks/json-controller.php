<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Exception\JsonException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Controller\ControllerResolver;
use Symfony\Component\HttpKernel\EventListener\RouterListener;
use Symfony\Component\HttpKernel\HttpKernel;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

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

foreach ([EventDispatcher::class, Request::class, RequestStack::class, JsonResponse::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

final class JsonItemController
{
    public function __invoke(Request $request, string $id): JsonResponse
    {
        try {
            $data = $request->getPayload()->all();
        } catch (JsonException $error) {
            return new JsonResponse(['error' => $error->getCode()], 400);
        }

        return new JsonResponse([$id, $data['id'], $data['active'], count($data['items'])], 201);
    }
}

$builder = new ContainerBuilder();
$builder->register('dispatcher', EventDispatcher::class)->setPublic(true);
$builder->register('resolver', ControllerResolver::class);
$builder->register('stack', RequestStack::class)->setPublic(true);
$builder->register('kernel', HttpKernel::class)
    ->setArguments([new Reference('dispatcher'), new Reference('resolver'), new Reference('stack')])
    ->setPublic(true);
$builder->register('controller', JsonItemController::class)->setPublic(true);
$builder->compile();

$kernel = $builder->get('kernel');
$stack = $builder->get('stack');
$routes = new RouteCollection();
$routes->add('items', new Route('/items/{id}', ['_controller' => $builder->get('controller')], methods: ['POST']));
$builder->get('dispatcher')->addSubscriber(new RouterListener(new UrlMatcher($routes, new RequestContext()), $stack));

$cases = [
    'item' => ['{"id":12345678901234567890123,"active":true,"items":[{"name":"new","id":9}]}', 201, '["42","12345678901234567890123",true,1]'],
    'list' => ['{"id":9,"active":false,"items":['.implode(',', array_fill(0, 40, '{"name":"test","val":[1,2,3]}')).']}', 201, '["42",9,false,40]'],
    'float' => ['{"id":1.5,"active":true,"items":[]}', 201, '["42",1.5,true,0]'],
    'invalid' => ['{"id":1234,"active":', 400, '{"error":4}'],
];

$results = [];
foreach ($cases as $name => [$body, $status, $expected]) {
    for ($i = -100; $i < $iterations; ++$i) {
        if (0 === $i) {
            $start = hrtime(true);
        }
        $request = Request::create('/items/42', 'POST', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], content: $body);
        $response = $kernel->handle($request, catch: false);
        if ($status !== $response->getStatusCode() || $expected !== $response->getContent() || 'application/json' !== $response->headers->get('Content-Type') || null !== $stack->getCurrentRequest()) {
            throw new RuntimeException('Unexpected JSON response or stack state for '.$name);
        }
        $kernel->terminate($request, $response);
    }

    $results[$name] = (hrtime(true) - $start) / $iterations;
}

echo json_encode($results, \JSON_THROW_ON_ERROR);
