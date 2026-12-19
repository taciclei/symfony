<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\ExpressionLanguage\ExpressionLanguage;
use Symfony\Component\HttpFoundation\ParameterBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestMatcher\AttributesRequestMatcher;
use Symfony\Component\HttpFoundation\RequestMatcher\ExpressionRequestMatcher;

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

foreach ([Request::class, ParameterBag::class, AttributesRequestMatcher::class, ExpressionRequestMatcher::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected component source for '.$class);
    }
}

$attributes = ['_route' => 'api_product', 'id' => '142', 'flag' => false, 'name' => 'product 42'];
$request = Request::create('https://api.test/products/one%20two');
$request->attributes->replace($attributes);
$virtual = clone $request;
$virtual->attributes = new class($attributes) extends ParameterBag {
    public function get(string $key, mixed $default = null): mixed
    {
        return $this->parameters[$key] ?? $default;
    }
};
$route = new AttributesRequestMatcher(['_route' => '^api_product$']);
$prefix = new AttributesRequestMatcher(['_route' => '^api_']);
$id = new AttributesRequestMatcher(['id' => '^\d+$']);
$other = new AttributesRequestMatcher(['_route' => '^admin_product$']);
$missing = new AttributesRequestMatcher(['absent' => '.*']);
$scalar = new AttributesRequestMatcher(['flag' => '^0$']);
$name = new AttributesRequestMatcher(['name' => '^product 42$']);
$pair = new AttributesRequestMatcher(['_route' => '^api_product$', 'name' => '^product 42$']);
$mixed = new AttributesRequestMatcher(['_route' => '^api_product$', 'id' => '^[0-9]+$', 'name' => 'product']);
$group = new AttributesRequestMatcher(['_route' => '^api_(product|user)$']);
$early = new AttributesRequestMatcher(['_route' => '^admin$', 'id' => '^142$']);
$late = new AttributesRequestMatcher(['_route' => '^api_product$', 'id' => '^143$']);
$language = new class extends ExpressionLanguage {
    public function __construct()
    {
    }

    public function evaluate(Expression|string $expression, array $values = []): mixed
    {
        return 'GET' === $values['method'] && $values['path'] === $expression && 'api_product' === $values['attributes']['_route'];
    }
};
$expression = new ExpressionRequestMatcher($language, '/products/one two');
$plain = new ExpressionRequestMatcher($language, '/products/42');
$bytes = new ExpressionRequestMatcher($language, "/products/\xFF\0+%20");
$invalid = new ExpressionRequestMatcher($language, '/products/%%z1%2');
$plainRequest = Request::create('https://api.test/products/42');
$plainRequest->attributes->replace($attributes);
$binaryRequest = Request::create('https://api.test/products/%FF%00+%2520');
$binaryRequest->attributes->replace($attributes);
$malformed = Request::create('https://api.test/products/%%z1%2');
$malformed->attributes->replace($attributes);
$checks = [
    'matchRoute' => [static fn () => $route->matches($request), true],
    'matchPrefix' => [static fn () => $prefix->matches($request), true],
    'matchGroup' => [static fn () => $group->matches($request), true],
    'matchNumeric' => [static fn () => $id->matches($request), true],
    'matchMiss' => [static fn () => $other->matches($request), false],
    'matchMissing' => [static fn () => $missing->matches($request), false],
    'matchScalar' => [static fn () => $scalar->matches($request), false],
    'matchPair' => [static fn () => $pair->matches($request), true],
    'matchMixed' => [static fn () => $mixed->matches($request), true],
    'matchEarly' => [static fn () => $early->matches($request), false],
    'matchLate' => [static fn () => $late->matches($request), false],
    'matchAlternate' => [static fn () => $route->matches($request) && $name->matches($request), true],
    'matchSequence' => [static fn () => $route->matches($request) && $id->matches($request) && !$other->matches($request) && $mixed->matches($request), true],
    'matchOverride' => [static fn () => $route->matches($virtual), true],
    'matchOverrideMiss' => [static fn () => $other->matches($virtual), false],
    'matchOverrideMixed' => [static fn () => $mixed->matches($virtual), true],
    'matchOverrideNumeric' => [static fn () => $id->matches($virtual), true],
    'matchOverridePair' => [static fn () => $pair->matches($virtual), true],
    'matchOverrideAlternate' => [static fn () => $route->matches($virtual) && $name->matches($virtual), true],
    'matchEncoded' => [static fn () => $expression->matches($request), true],
    'matchPlain' => [static fn () => $plain->matches($plainRequest), true],
    'matchBinary' => [static fn () => $bytes->matches($binaryRequest), true],
    'matchMalformed' => [static fn () => $invalid->matches($malformed), true],
    'matchExpressions' => [static fn () => $expression->matches($request) && $plain->matches($plainRequest), true],
];

$measurements = [];
foreach ($checks as $case => [$call, $expected]) {
    for ($i = 0; $i < 100; ++$i) {
        if ($expected !== $call()) {
            throw new RuntimeException('Unexpected warmup result for '.$case);
        }
    }

    $start = hrtime(true);
    for ($i = 0; $i < $iterations; ++$i) {
        if ($expected !== $call()) {
            throw new RuntimeException('Unexpected result for '.$case);
        }
    }
    $measurements[$case] = (hrtime(true) - $start) / $iterations;
}

echo json_encode($measurements, \JSON_THROW_ON_ERROR);
