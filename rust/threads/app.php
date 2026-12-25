<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\RustThreads;

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Controller\ArgumentResolver;
use Symfony\Component\HttpKernel\Controller\ControllerResolver;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\EventListener\RouterListener;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\HttpKernel;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor;
use Symfony\Component\Routing\Generator\CompiledUrlGenerator;
use Symfony\Component\Routing\Generator\Dumper\CompiledUrlGeneratorDumper;
use Symfony\Component\Routing\Matcher\CompiledUrlMatcher;
use Symfony\Component\Routing\Matcher\Dumper\CompiledUrlMatcherDumper;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactory;
use Symfony\Component\Serializer\Mapping\Loader\AttributeLoader;
use Symfony\Component\Serializer\Normalizer\ArrayDenormalizer;
use Symfony\Component\Serializer\Normalizer\DateTimeNormalizer;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;
use Symfony\Component\Serializer\Serializer;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Validation;
use Symfony\Component\Validator\Validator\ValidatorInterface;

require_once __DIR__.'/../test-runtime/vendor/autoload.php';

final class Price
{
    public function __construct(public readonly int $amount, public readonly string $currency)
    {
    }
}

final class Product
{
    /** @param string[] $tags */
    public function __construct(public readonly int $id, public readonly string $name, public readonly Price $price, public readonly \DateTimeImmutable $created, public readonly array $tags)
    {
    }
}

final class Line
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Length(max: 20)]
        public readonly string $sku,
        #[Assert\Positive]
        public readonly int $quantity,
    ) {
    }
}

final class Order
{
    /** @param Line[] $lines */
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Email]
        public readonly string $email,
        #[Assert\Valid]
        #[Assert\Count(min: 1)]
        public readonly array $lines,
    ) {
    }
}

final class Api
{
    public function __construct(private readonly Serializer $serializer, private readonly ValidatorInterface $validator, private readonly CompiledUrlGenerator $urls)
    {
    }

    public function list(Request $request): Response
    {
        $page = $request->query->getInt('page', 1);
        $products = array_map(self::product(...), range($page * 20, $page * 20 + 19));

        return self::json($this->serializer->serialize([
            'items' => $products,
            'next' => $this->urls->generate('products', ['page' => $page + 1, 'sort' => 'é '.$page]),
        ], 'json'));
    }

    public function show(int $id): Response
    {
        if (0 === $id % 7) {
            throw new NotFoundHttpException('No product '.$id);
        }

        return self::json($this->serializer->serialize(self::product($id), 'json'));
    }

    public function order(Request $request): Response
    {
        $data = $this->serializer->decode($request->getContent(), 'json');
        $order = new Order($data['email'], $this->serializer->denormalize($data['lines'], Line::class.'[]', 'json'));
        $errors = [];
        foreach ($this->validator->validate($order) as $violation) {
            $errors[] = $violation->getPropertyPath().': '.$violation->getMessage();
        }
        if ($errors) {
            return new JsonResponse(['errors' => $errors], 422);
        }

        return new JsonResponse(['email' => $order->email, 'lines' => \count($order->lines)], 201, ['Location' => $this->urls->generate('product', ['id' => $order->lines[0]->quantity])]);
    }

    private static function product(int $id): Product
    {
        return new Product($id, 'Product '.$id, new Price($id * 100, 'EUR'), new \DateTimeImmutable('@'.(1767225600 + $id * 3600)), ['tag'.$id, 'new']);
    }

    private static function json(string $content): Response
    {
        return new Response($content, 200, ['Content-Type' => 'application/json']);
    }
}

return (static function (): HttpKernel {
    $routes = new RouteCollection();
    $routes->add('products', new Route('/products', ['_controller' => 'api::list'], methods: 'GET'));
    $routes->add('product', new Route('/products/{id}', ['_controller' => 'api::show'], ['id' => '\d+'], methods: 'GET'));
    $routes->add('order', new Route('/orders', ['_controller' => 'api::order'], methods: 'POST'));

    $stack = new RequestStack();
    $context = new RequestContext();

    $builder = new ContainerBuilder();
    foreach (['serializer' => Serializer::class, 'validator' => ValidatorInterface::class, 'urls' => CompiledUrlGenerator::class, 'dispatcher' => EventDispatcher::class] as $id => $class) {
        $builder->register($id, $class)->setSynthetic(true)->setPublic(true);
    }
    $builder->register('api', Api::class)->setPublic(true)->setArguments([new Reference('serializer'), new Reference('validator'), new Reference('urls')]);
    $builder->compile();
    // Each thread builds its own container, whose class exists once per thread.
    if (!class_exists('SymfonyRustThreadsContainer', false)) {
        eval(substr((new PhpDumper($builder))->dump(['class' => 'SymfonyRustThreadsContainer']), 5));
    }
    $container = new \SymfonyRustThreadsContainer();

    $metadata = new ClassMetadataFactory(new AttributeLoader());
    $container->set('serializer', new Serializer([new DateTimeNormalizer(), new ArrayDenormalizer(), new ObjectNormalizer($metadata, null, null, new ReflectionExtractor())], [new JsonEncoder()]));
    $container->set('validator', Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator());
    $container->set('urls', new CompiledUrlGenerator((new CompiledUrlGeneratorDumper($routes))->getCompiledRoutes(), $context));

    $dispatcher = new EventDispatcher();
    $dispatcher->addSubscriber(new RouterListener(new CompiledUrlMatcher((new CompiledUrlMatcherDumper($routes))->getCompiledRoutes(), $context), $stack, $context));
    $dispatcher->addListener(KernelEvents::EXCEPTION, static function (ExceptionEvent $event) {
        $error = $event->getThrowable();
        $event->setResponse(new JsonResponse(['error' => $error->getMessage()], $error instanceof HttpExceptionInterface ? $error->getStatusCode() : 500));
    });

    $resolver = new class($container) extends ControllerResolver {
        public function __construct(private readonly object $container)
        {
            parent::__construct();
        }

        protected function instantiateController(string $class): object
        {
            return $this->container->get($class);
        }
    };

    return new HttpKernel($dispatcher, $resolver, $stack, new ArgumentResolver());
})();
