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

use Symfony\Component\HttpFoundation\Request;

use function symfony_rust_matcher_path as matchPath;

require \dirname(__DIR__).'/test-runtime/vendor/autoload.php';

$native = 'rust' === $argv[1];
$early = 'early' === $argv[2];
if ($native !== \extension_loaded('symfony_rust')) {
    throw new \LogicException('Unexpected extension state.');
}

if ($native) {
    $method = new \ReflectionFunction('symfony_rust_matcher_path');
    if (2 !== $method->getNumberOfRequiredParameters()) {
        throw new \LogicException('Expected two path matcher arguments.');
    }
    foreach ($method->getParameters() as $arg) {
        if ('mixed' !== (string) $arg->getType() || !$arg->getAttributes(\SensitiveParameter::class)) {
            throw new \LogicException('Unexpected path matcher signature.');
        }
    }
    $call = $method->getClosure();
    foreach ([null, false, 1, [], new \stdClass()] as $value) {
        if (null !== matchPath($value, '/') || null !== $call(pattern: '^/', path: $value)) {
            throw new \LogicException('Expected a string pattern and a string path.');
        }
    }
    if ("/a+\0%20" !== $call('[', '/%61+%00%2520')) {
        throw new \LogicException('The unmatched pattern lost the decoded subject.');
    }
}

$request = new class extends Request {
    public int $calls = 0;
    public string $path = '/%61';

    public function getPathInfo(): string
    {
        ++$this->calls;

        return $this->path;
    }
};
$matcher = new PathRequestMatcher('^/a$');
if (!$early && !$matcher->matches($request)) {
    throw new \LogicException('Failed to bind the original functions.');
}

if ('early' === $argv[2] || 'late' === $argv[2]) {
    function rawurldecode(string $path): string
    {
        return 'override:'.$path;
    }
}

if ('late' === $argv[2]) {
    function preg_match(string $pattern, string $path): never
    {
        throw new \LogicException('The previous call already bound the global matcher.');
    }
}

for ($i = 0; $i < 4096; ++$i) {
    $letter = $i % 2 ? 'b' : 'a';
    $request->path = '/%'.bin2hex($letter);
    $matcher->__construct($early ? '^override:/%'.bin2hex($letter).'$' : '^/'.$letter.'$');
    if (!$matcher->matches($request)) {
        throw new \LogicException('Incorrect decoder binding.');
    }
    $matcher->__construct('^/a{2}$');
    if ($matcher->matches($request)) {
        throw new \LogicException('Unexpected path match.');
    }
}
if ($request->calls !== 8192 + (int) !$early) {
    throw new \LogicException('Expected one getter call per match.');
}

echo "Path matchers passed 4096 iterations.\n";
