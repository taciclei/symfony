<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\UriSigner;
use Symfony\Component\HttpFoundation\UrlHelper;
use Symfony\Component\Routing\RequestContext;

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

$request = Request::create('https://example.test/dir/page?a=1');
$stack = new RequestStack([$request]);
$helper = new UrlHelper($stack);
$empty = new RequestStack();
$context = new UrlHelper($empty, new RequestContext('/base', 'GET', 'example.test', 'https', 80, 443, '/dir/page', 'a=1'));

$signer = new UriSigner(['new', 'old'], clock: new class implements ClockInterface {
    public function now(): DateTimeImmutable
    {
        return DateTimeImmutable::createFromTimestamp(100);
    }
});
$uri = 'https://example.test/items/42?b=two&a=one';
$signed = 'https://example.test/items/42?_expiration=200&_hash=NAq4DhWMkdUAYE38RuryZCafHaqwzkCA6Cb2e6U-n8A&a=one&b=two';
$rotated = 'https://example.test/items/42?_expiration=200&_hash=1vjNHh9y7AmdpMZIiIZOfqhuw2KtSHkXFUiH6I9CDgo&a=one&b=two';

foreach (get_declared_classes() as $class) {
    if (str_starts_with($class, 'Symfony\\Component\\HttpFoundation\\') && !str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected component source for '.$class);
    }
}

$fixed = new UrlHelper(new class extends RequestStack {
    private Request $fixed;

    public function __construct()
    {
        $this->fixed = new class extends Request {
            public function __construct()
            {
            }

            public function getRequestUri(): string
            {
                return '/dir/page?a=1';
            }

            public function getPathInfo(): string
            {
                return '/dir/page';
            }

            public function getBaseUrl(): string
            {
                return '';
            }

            public function getSchemeAndHttpHost(): string
            {
                return 'https://example.test';
            }

            public function getUriForPath(string $path): string
            {
                return 'https://example.test'.$path;
            }

            public function getRelativeUriForPath(string $path): string
            {
                return 'rel:'.$path;
            }
        };
    }

    public function getMainRequest(): ?Request
    {
        return $this->fixed;
    }
});

$cases = [
    'stack main' => [static fn () => $stack->getMainRequest(), $request],
    'stack empty' => [static fn () => $empty->getMainRequest(), null],
    'early' => [static fn () => $helper->getAbsoluteUrl('//cdn.test'), '//cdn.test'],
    'absolute' => [static fn () => $helper->getAbsoluteUrl('/img'), 'https://example.test/img'],
    'sibling' => [static fn () => $helper->getAbsoluteUrl('item'), 'https://example.test/dir/item'],
    'fragment' => [static fn () => $helper->getAbsoluteUrl('#id'), 'https://example.test/dir/page?a=1#id'],
    'relative' => [static fn () => $helper->getRelativePath('/dir/img'), 'img'],
    'context' => [static fn () => $context->getAbsoluteUrl('img'), 'https://example.test/base/img'],
    'context fragment' => [static fn () => $context->getAbsoluteUrl('#id'), 'https://example.test/base/dir/page?a=1#id'],
    'fixed root' => [static fn () => $fixed->getAbsoluteUrl('/img'), 'https://example.test/img'],
    'fixed sibling' => [static fn () => $fixed->getAbsoluteUrl('item'), 'https://example.test/dir/item'],
    'fixed fragment' => [static fn () => $fixed->getAbsoluteUrl('#id'), 'https://example.test/dir/page?a=1#id'],
    'fixed relative' => [static fn () => $fixed->getRelativePath('/dir/img'), 'rel:/dir/img'],
    'sign' => [static fn () => $signer->sign($uri, 200, 'v'), $signed],
    'check' => [static fn () => $signer->check($signed, 'v'), true],
    'rotated' => [static fn () => $signer->check($rotated, 'v'), true],
    'missing' => [static fn () => $signer->check($uri, 'v'), false],
    'wrong version' => [static fn () => $signer->check($signed, 'different'), false],
];

$measurements = [];
foreach ($cases as $name => [$call, $expected]) {
    for ($i = 0; $i < 100; ++$i) {
        if ($call() !== $expected) {
            throw new RuntimeException('Wrong result for '.$name);
        }
    }

    $start = hrtime(true);
    for ($i = 0; $i < $iterations; ++$i) {
        $actual = $call();
    }
    $measurements[$name] = (hrtime(true) - $start) / $iterations;
    if ($actual !== $expected) {
        throw new RuntimeException('Changed result for '.$name);
    }
}

echo json_encode($measurements, \JSON_THROW_ON_ERROR);
