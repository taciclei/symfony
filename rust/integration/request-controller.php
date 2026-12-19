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
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Controller\ControllerResolver;
use Symfony\Component\HttpKernel\EventListener\RouterListener;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\HttpKernel;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

require dirname(__DIR__).'/test-runtime/vendor/autoload.php';

if (('rust' === $argv[1]) !== extension_loaded('symfony_rust')) {
    throw new LogicException('Unexpected extension state.');
}

final class RequestReaderController
{
    public function __construct(
        private RequestStack $stack,
        private HttpKernelInterface $kernel,
    ) {
    }

    public function __invoke(Request $request, string $id): JsonResponse
    {
        if ($request !== $this->stack->getCurrentRequest() || '/item/'.$id !== $request->getPathInfo()) {
            throw new LogicException('Unexpected current request or route parameter.');
        }
        if ($parent = $this->stack->getParentRequest()) {
            if ('43' !== $id || '/item/42' !== $parent->getPathInfo() || ['fr_CA', 'fr'] !== $parent->getLanguages()) {
                throw new LogicException('The child lost its parent request.');
            }

            return new JsonResponse([$request->getMethod(), $request->getLanguages(), $request->getAcceptableContentTypes()]);
        }

        $child = Request::create('/item/43', server: ['HTTP_ACCEPT_LANGUAGE' => 'en-US', 'HTTP_ACCEPT' => 'text/plain']);
        $response = $this->kernel->handle($child, HttpKernelInterface::SUB_REQUEST, false);
        if ($request !== $this->stack->getCurrentRequest() || ['GET', ['en_US'], ['text/plain']] !== json_decode($response->getContent(), true, flags: \JSON_THROW_ON_ERROR)) {
            throw new LogicException('The subrequest returned the wrong data or left the stack unbalanced.');
        }

        return new JsonResponse([
            $request->attributes->get('_route'), $id, $request->getRealMethod(), $request->getMethod(),
            $request->isMethod('patch'), $request->isMethodIdempotent(), $request->isMethodSafe(), $request->isMethodCacheable(),
            $request->getRequestUri(), $request->getPathInfo(), $request->getBasePath(),
            $request->getLanguages(), $request->getCharsets(), $request->getEncodings(), $request->getAcceptableContentTypes(),
        ]);
    }
}

$builder = new ContainerBuilder();
$builder->register('dispatcher', EventDispatcher::class)->setPublic(true);
$builder->register('stack', RequestStack::class)->setPublic(true);
$builder->register('resolver', ControllerResolver::class);
$builder->register('kernel', HttpKernel::class)
    ->setArguments([new Reference('dispatcher'), new Reference('resolver'), new Reference('stack')])
    ->setPublic(true);
$builder->register('controller', RequestReaderController::class)
    ->setArguments([new Reference('stack'), new Reference('kernel')])
    ->setPublic(true);
$builder->compile();

if (false === $file = tempnam(sys_get_temp_dir(), 'sf-request-')) {
    throw new RuntimeException('Cannot create a temporary container file.');
}
try {
    $php = (new PhpDumper($builder))->dump(['class' => 'RequestReaderContainer']);
    if (strlen($php) !== file_put_contents($file, $php)) {
        throw new RuntimeException('Cannot write the generated container.');
    }
    require $file;
} finally {
    unlink($file);
}

Request::enableHttpMethodParameterOverride();
foreach ([$builder, new RequestReaderContainer()] as $container) {
    $routes = new RouteCollection();
    foreach (['GET', 'PUT', 'PATCH', 'DELETE', 'QUERY'] as $name) {
        $routes->add('item_'.$name, new Route('/item/{id}', ['_controller' => $container->get('controller')], methods: [$name]));
    }
    $stack = $container->get('stack');
    $kernel = $container->get('kernel');
    $container->get('dispatcher')->addSubscriber(new RouterListener(new UrlMatcher($routes, new RequestContext()), $stack));

    foreach ([
        ['GET', null, null, 'GET'],
        ['post', 'put', 'patch', 'PUT'],
        ['POST', null, 'delete', 'DELETE'],
        ['POST', 'PATCH', 'delete', 'PATCH'],
        ['POST', 'query', null, 'QUERY'],
        ['POST', 'trace', 'put', 405],
        ['POST', 'connect', 'put', 405],
        ['POST', 'head', null, 405],
        ['POST', 'get', 'delete', 405],
        ['POST', 'bad!', null, 400],
        ['HEAD', null, null, 'HEAD'],
        ['DELETE', 'get', 'put', 'DELETE'],
        ['POST', '0', 'patch', 'PATCH'],
        ['POST', null, null, 405],
        ['GET', null, null, 'GET'],
    ] as [$verb, $override, $body, $expected]) {
        $server = [
            'HTTP_ACCEPT_LANGUAGE' => 'fr-CA, fr;q=0.8',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_ACCEPT_ENCODING' => 'br',
            'HTTP_ACCEPT_CHARSET' => 'utf-8',
        ];
        if (null !== $override) {
            $server['HTTP_X_HTTP_METHOD_OVERRIDE'] = $override;
        }
        $request = Request::create('/item/42', $verb, null === $body ? [] : ['_method' => $body], server: $server);
        try {
            $response = $kernel->handle($request, catch: false);
            $safe = in_array($expected, ['GET', 'HEAD', 'QUERY'], true);
            $payload = [
                'item_'.('HEAD' === $expected ? 'GET' : $expected), '42', strtoupper($verb), $expected,
                'PATCH' === $expected, 'PATCH' !== $expected, $safe, $safe,
                '/item/42', '/item/42', '', ['fr_CA', 'fr'], ['utf-8'], ['br'], ['application/json'],
            ];
            if (!is_string($expected) || 200 !== $response->getStatusCode() || $payload !== json_decode($response->getContent(), true, flags: \JSON_THROW_ON_ERROR)) {
                throw new LogicException('Unexpected controller response for '.$verb);
            }
        } catch (HttpExceptionInterface $e) {
            if ($e->getStatusCode() !== $expected || (405 === $expected && 'GET, PUT, PATCH, DELETE, QUERY' !== ($e->getHeaders()['Allow'] ?? null))) {
                throw $e;
            }
        }
        if (null !== $stack->getCurrentRequest()) {
            throw new LogicException('The kernel retained a request.');
        }
    }
}
