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
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpFoundation\StreamedJsonResponse;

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
    $event = new stdClass();
    $rows['singleListener'] = [static fn () => $standard->dispatch($event, 'item'), $event, $iterations];
    $rows['compiledListener'] = [static fn () => $compiled->dispatch($event, 'item'), $event, $iterations];
} elseif ('container' === $group) {
    $classes = [Container::class];
    $container = new Container();
    $service = new stdClass();
    $container->set('example', $service);
    $rows['sharedService'] = [static fn () => $container->get('example'), $service, $iterations];
} elseif ('foundation' === $group) {
    $classes = [Request::class, IpUtils::class, Session::class, StreamedJsonResponse::class];
    $session = new Session(new MockArraySessionStorage());
    $session->set('key', 42);
    $rows['sessionAttributeGet'] = [static fn () => $session->get('key'), 42, $iterations];
    $rows['ipSubnetHit'] = [static fn () => IpUtils::checkIp('192.168.1.1', '192.168.0.0/16'), true, $iterations];
    $rows['ipSubnetMiss'] = [static fn () => IpUtils::checkIp('192.168.1.1', '10.0.0.0/8'), false, $iterations];
    Request::setTrustedProxies(['private_ranges'], Request::HEADER_X_FORWARDED_FOR);
    $server = ['REMOTE_ADDR' => '10.0.0.5', 'HTTP_X_FORWARDED_FOR' => '203.0.113.7, 10.1.2.3'];
    $rows['privateRanges'] = [static fn () => Request::create('/', server: $server)->getClientIps(), ['203.0.113.7'], max(1, intdiv($iterations, 10))];
    $items = array_map(static fn ($i) => ['id' => $i, 'title' => 'book'], range(1, 1000));
    $rows['streamJson1000'] = [static function () use ($items) {
        ob_start();
        try {
            (new StreamedJsonResponse((static function () use ($items) { yield from $items; })()))->sendContent();

            return ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }, json_encode($items, \JSON_THROW_ON_ERROR), max(1, intdiv($iterations, 500))];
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
}
if ('dispatcher' === $group && 2 * ($iterations + 1) !== $service->calls) {
    throw new RuntimeException('Lost or doubled listener calls.');
}

echo json_encode($samples, \JSON_THROW_ON_ERROR);
