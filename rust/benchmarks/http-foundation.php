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
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\ExpressionLanguage\ExpressionLanguage;
use Symfony\Component\HttpFoundation\ParameterBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestMatcher\AttributesRequestMatcher;
use Symfony\Component\HttpFoundation\RequestMatcher\ExpressionRequestMatcher;
use Symfony\Component\HttpFoundation\RequestMatcher\HostRequestMatcher;
use Symfony\Component\HttpFoundation\RequestMatcher\PathRequestMatcher;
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

$host = new HostRequestMatcher('^example\.test$');
$otherHost = new HostRequestMatcher('example');
$path = new PathRequestMatcher('^/foo bar$');
$otherPath = new PathRequestMatcher('foo');
$rules = array_fill_keys(array_map(static fn ($n) => 'k'.$n, range(1, 32)), '^value$');
$single = new AttributesRequestMatcher(['k1' => '^value$']);
$many = new AttributesRequestMatcher($rules);
$actualRequest = Request::create('https://example.test/foo%20bar');
$actualRequest->attributes->replace(array_fill_keys(array_keys($rules), 'value'));
$expression = new ExpressionRequestMatcher(new class extends ExpressionLanguage {
    public function __construct()
    {
    }

    public function evaluate(Expression|string $expression, array $values = []): mixed
    {
        return '/foo bar' === $values['path'] && 'GET' === $values['method'] && 'example.test' === $values['host'] && 'value' === $values['attributes']['k1'];
    }
}, 'test');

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

// Isolate matcher overhead with virtual PHP getters as well as a real request.
$virtual = new class extends Request {
    public function __construct()
    {
        $this->attributes = new class extends ParameterBag {
            public function get(string $key, mixed $default = null): mixed
            {
                return 'value';
            }

            public function all(?string $key = null): array
            {
                return ['k1' => 'value'];
            }
        };
    }

    public function getMethod(): string
    {
        return 'GET';
    }

    public function getHost(): string
    {
        return 'example.test';
    }

    public function getPathInfo(): string
    {
        return '/foo%20bar';
    }

    public function getClientIp(): ?string
    {
        return '192.0.2.1';
    }
};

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
    'host' => [static fn () => $host->matches($actualRequest), true],
    'path' => [static fn () => $path->matches($actualRequest), true],
    'one attribute' => [static fn () => $single->matches($actualRequest), true],
    '32 attributes' => [static fn () => $many->matches($actualRequest), true],
    'expression context' => [static fn () => $expression->matches($actualRequest), true],
    'virtual host' => [static fn () => $host->matches($virtual), true],
    'virtual path' => [static fn () => $path->matches($virtual), true],
    'alternating hosts' => [static fn () => $host->matches($virtual) && $otherHost->matches($virtual), true],
    'alternating paths' => [static fn () => $path->matches($virtual) && $otherPath->matches($virtual), true],
    'virtual attribute' => [static fn () => $single->matches($virtual), true],
    'virtual 32 attributes' => [static fn () => $many->matches($virtual), true],
    'virtual expression' => [static fn () => $expression->matches($virtual), true],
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
