<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Psr\Container\ContainerInterface;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\EventDispatcher\CompiledEventDispatcher;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\EventStreamResponse;
use Symfony\Component\HttpFoundation\Exception\BadRequestException;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\ParameterBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpFoundation\ServerEvent;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpFoundation\StreamedJsonResponse;
use Symfony\Contracts\EventDispatcher\Event;

require dirname(__DIR__).'/test-runtime/vendor/autoload.php';

[, $mode, $directory, $group, $iterations] = $argv;
$iterations = (int) $iterations;
if (('rust' === $mode) !== extension_loaded('symfony_rust') || ('rust' === $mode) !== defined('SYMFONY_RUST_ABI_1') || !(opcache_get_status(false)['opcache_enabled'] ?? false)) {
    throw new RuntimeException('Unexpected extension or OPcache state.');
}
spl_autoload_register(static function (string $class) use ($directory): void {
    $prefix = 'Symfony\\Component\\';
    if (str_starts_with($class, $prefix)) {
        $file = $directory.'/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
        if (is_file($file)) {
            require $file;
        }
    }
}, true, true);

$rows = [];
if ('dispatcher' === $group) {
    $classes = [EventDispatcher::class, CompiledEventDispatcher::class];
    $service = new class {
        public int $calls = 0;

        public function handle(): void
        {
            ++$this->calls;
        }
    };
    $locator = new class($service) implements ContainerInterface {
        public function __construct(private object $service)
        {
        }

        public function get(string $id): object
        {
            return $this->service;
        }

        public function has(string $id): bool
        {
            return 'listener' === $id;
        }
    };
    $standard = new EventDispatcher();
    $standard->addListener('item', $service->handle(...));
    $compiled = new CompiledEventDispatcher(['item' => [[['listener', 'handle']]]], $locator);
    $chain = new CompiledEventDispatcher(['item' => [array_fill(0, 4, ['listener', 'handle'])]], $locator);
    $event = new stdClass();
    $stoppable = new Event();
    $stopped = new Event();
    $stopped->stopPropagation();
    $rows['singleListener'] = [static fn () => $standard->dispatch($event, 'item'), $event, $iterations];
    $rows['compiledListener'] = [static fn () => $compiled->dispatch($event, 'item'), $event, $iterations];
    $rows['compiledFourListeners'] = [static fn () => $chain->dispatch($event, 'item'), $event, $iterations];
    $rows['compiledStoppable'] = [static fn () => $compiled->dispatch($stoppable, 'item'), $stoppable, $iterations];
    $rows['compiledStopped'] = [static fn () => $compiled->dispatch($stopped, 'item'), $stopped, $iterations];
    $rows['compiledEmpty'] = [static fn () => $compiled->dispatch($event, 'absent'), $event, $iterations];
} elseif ('container' === $group) {
    $classes = [Container::class];
    $container = new Container();
    $service = new stdClass();
    $container->set('example', $service);
    $rows['sharedService'] = [static fn () => $container->get('example'), $service, $iterations];
} elseif ('foundation' === $group) {
    $classes = [Request::class, IpUtils::class, Session::class, StreamedJsonResponse::class, JsonResponse::class];
    $session = new Session(new MockArraySessionStorage());
    $session->set('key', 42);
    $rows['sessionAttributeGet'] = [static fn () => $session->get('key'), 42, $iterations];
    $rows['ipSubnetHit'] = [static fn () => IpUtils::checkIp('192.168.1.1', '192.168.0.0/16'), true, $iterations];
    $rows['ipSubnetMiss'] = [static fn () => IpUtils::checkIp('192.168.1.1', '10.0.0.0/8'), false, $iterations];
    Request::setTrustedProxies(['private_ranges'], Request::HEADER_X_FORWARDED_FOR);
    $server = ['REMOTE_ADDR' => '10.0.0.5', 'HTTP_X_FORWARDED_FOR' => '203.0.113.7, 10.1.2.3'];
    $rows['privateRanges'] = [static fn () => Request::create('/', server: $server)->getClientIps(), ['203.0.113.7'], max(1, intdiv($iterations, 10))];
    $numbers = range(1, 1000);
    $books = array_map(static fn ($i) => ['id' => $i, 'title' => 'book'], $numbers);
    foreach ([
        'streamJson1000' => $books,
        'streamJsonNumbers1000' => $numbers,
        'streamJsonStrings1000' => array_fill(0, 1000, 'Welcome'),
        'streamJsonEmptyArrays1000' => array_fill(0, 1000, []),
        'streamJsonNested1000' => array_map(static fn ($i) => ['id' => $i, 'data' => ['items' => [true, false, null, 3.21], 'title' => 'book']], $numbers),
        'streamJsonMap1000' => array_combine(array_map(static fn ($i) => 'k'.$i, $numbers), $books),
        'streamJsonText1000' => array_fill(0, 1000, ['description' => str_repeat('Léon ', 50)]),
        'streamJsonObjects1000' => array_map(static fn ($i) => ['id' => $i, 'title' => (object) ['name' => 'book']], $numbers),
    ] as $name => $items) {
        $rows[$name] = [static function () use ($items) {
            ob_start();
            try {
                (new StreamedJsonResponse((static function () use ($items) { yield from $items; })()))->sendContent();

                return ob_get_contents();
            } finally {
                ob_end_clean();
            }
        }, json_encode($items, JsonResponse::DEFAULT_ENCODING_OPTIONS | \JSON_THROW_ON_ERROR), max(1, intdiv($iterations, 500))];
    }

    array_push($classes, Response::class, ResponseHeaderBag::class, Cookie::class, EventStreamResponse::class, ServerEvent::class);
    $plain = new Response('test');
    $multi = new Response('test', 200, ['Content-Type' => 'text/plain', 'X-Count' => ['1', '2', '3'], 'X-Name' => 'ok']);
    $cookies = new Response('test');
    $cookies->headers->setCookie(Cookie::create('one', 'value'));
    $cookies->headers->setCookie(Cookie::create('two', 'another'));
    $rows['responseHeaders'] = [$plain->sendHeaders(...), $plain, $iterations];
    $rows['responseMultiHeaders'] = [$multi->sendHeaders(...), $multi, $iterations];
    $rows['responseCookies'] = [$cookies->sendHeaders(...), $cookies, $iterations];

    $empty = new EventStreamResponse(static fn () => []);
    $event = new ServerEvent('text', 'log', 12, 'id');
    $stream = new class(static fn () => [$event, $event, $event]) extends EventStreamResponse {
        public int $sent = 0;

        public function sendEvent(ServerEvent $event): static
        {
            ++$this->sent;

            return $this;
        }
    };
    $rows['eventStreamEmpty'] = [$empty->getCallback(), null, $iterations];
    $rows['eventStreamThree'] = [$stream->getCallback(), null, $iterations];

    $classes[] = ParameterBag::class;
    $hooked = new class extends ParameterBag {
        protected array $parameters {
            get {
                return ['row' => ['id' => 1], 'bad' => new stdClass()];
            }
        }
    };
    $rows['parameterHookedArray'] = [static fn () => $hooked->all('row'), ['id' => 1], $iterations];
    $rows['parameterHookedError'] = [static function () use ($hooked) {
        try {
            $hooked->all('bad');
        } catch (BadRequestException $error) {
            return $error->getMessage();
        }

        throw new LogicException('Expected an invalid array value.');
    }, 'Unexpected value for parameter "bad": expecting "array", got "stdClass".', $iterations];

    $subrequest = new class(attributes: ['_format' => 'xml']) extends Request {
    };
    $rows['duplicateSubclass'] = [static fn () => $subrequest->duplicate(query: ['page' => 2], attributes: [])->getRequestFormat(), 'xml', $iterations];
    $rows['duplicateFileError'] = [static function () use ($subrequest) {
        try {
            $subrequest->duplicate(files: ['invalid' => false]);
        } catch (InvalidArgumentException $error) {
            return $error->getMessage();
        }

        throw new LogicException('Expected file replacement to fail.');
    }, 'An uploaded file must be an array or an instance of UploadedFile.', $iterations];
} else {
    throw new InvalidArgumentException('Unknown workload.');
}

foreach ($classes as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}
$samples = [];
foreach ($rows as $key => [$call, $expected, $count]) {
    $before = 'dispatcher' === $group ? $service->calls : 0;
    if ($expected !== $call()) {
        throw new RuntimeException('Unexpected result for '.$key);
    }
    $start = hrtime(true);
    for ($i = 0; $i < $count; ++$i) {
        $last = $call();
    }
    $samples[$key] = (hrtime(true) - $start) / $count;
    if ($last !== $expected) {
        throw new RuntimeException('Unexpected final result for '.$key);
    }
    if ('dispatcher' === $group) {
        $perDispatch = match ($key) {
            'compiledFourListeners' => 4,
            'compiledStopped', 'compiledEmpty' => 0,
            default => 1,
        };
        if ($perDispatch * ($count + 1) !== $service->calls - $before) {
            throw new RuntimeException('Lost or doubled listener calls for '.$key);
        }
    }
}

if ('foundation' === $group) {
    if (headers_sent()) {
        throw new RuntimeException('Output started before the header measurements finished.');
    }
    if (3 * ($iterations + 1) !== $stream->sent) {
        throw new RuntimeException('Unexpected server event count.');
    }
}

echo json_encode($samples, \JSON_THROW_ON_ERROR);
