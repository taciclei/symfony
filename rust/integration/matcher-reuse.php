<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpFoundation\RequestMatcher;

use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\ExpressionLanguage\ExpressionLanguage;
use Symfony\Component\HttpFoundation\Request;

use function symfony_rust_matcher_direct as hasDirectReader;

require \dirname(__DIR__).'/test-runtime/vendor/autoload.php';

$native = 'rust' === $argv[1];
$early = 'early' === $argv[2];
if ($native !== \extension_loaded('symfony_rust')) {
    throw new \LogicException('Unexpected extension state.');
}

$request = new class extends Request {
    public string $path = '/%61';

    public function getPathInfo(): string
    {
        return $this->path;
    }
};
$language = new class extends ExpressionLanguage {
    public string $expected;

    public function __construct()
    {
    }

    public function evaluate(Expression|string $expression, array $values = []): mixed
    {
        return $this->expected === $values['path'] && $values['request']->attributes->all() === $values['attributes'];
    }
};
$matcher = new ExpressionRequestMatcher($language, 'test');
if ($native) {
    $reader = new \ReflectionFunction('symfony_rust_matcher_direct');
    $parameter = $reader->getParameters()[0];
    if (1 !== $reader->getNumberOfRequiredParameters() || 'bool' !== (string) $reader->getReturnType()
        || 'mixed' !== (string) $parameter->getType() || !$parameter->getAttributes(\SensitiveParameter::class)) {
        throw new \LogicException('Unexpected matcher reader signature.');
    }
    $call = $reader->getClosure();
    foreach ([null, false, 1, [], new \stdClass(), $request] as $input) {
        if (hasDirectReader($input) || $call(request: $input)) {
            throw new \LogicException('Unexpected direct reader before the first match.');
        }
    }
}

if (!$early) {
    $language->expected = '/a';
    if (!$matcher->matches($request)) {
        throw new \LogicException('Failed to bind the original decoder.');
    }
}

if ('early' === $argv[2] || 'late' === $argv[2]) {
    function rawurldecode(string $path): string
    {
        return 'override:'.$path;
    }
}

$paths = [
    ['/%00+%2B%ff', "/\0++\xff"],
    ['/%00+%2B%fe', "/\0++\xfe"],
    ['/%00+%2B%ff', "/\0++\xff"],
    ['/%%20', '/% '],
    ['/%2520', '/%20'],
    ['/%2', '/%2'],
    ['/plain', '/plain'],
];
for ($i = 0; $i < 4096; ++$i) {
    [$request->path, $decoded] = $paths[$i % \count($paths)];
    $request->attributes->set('iteration', $i);
    $language->expected = $early ? 'override:'.$request->path : $decoded;
    if (!$matcher->matches($request)) {
        throw new \LogicException('Matcher binding or path changed during warmup.');
    }
    if ($native && ($early === hasDirectReader($request) || $early === $call(request: $request))) {
        throw new \LogicException('Unexpected reader after the first match.');
    }
}
echo "Expression matchers passed 4096 iterations.\n";
