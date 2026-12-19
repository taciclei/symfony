<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\UrlHelper;

use function symfony_rust_url_plan as planUrl;

require dirname(__DIR__).'/test-runtime/vendor/autoload.php';

$native = 'rust' === $argv[1];
if ($native !== extension_loaded('symfony_rust')) {
    throw new LogicException('Unexpected extension state.');
}

$request = Request::create('https://example.test/dir/page');
$helper = new UrlHelper(new RequestStack([$request]));
$helper->getRelativePath('/dir/warm');
$helper->getAbsoluteUrl('/warm');
if ($native) {
    $plan = new ReflectionFunction('symfony_rust_url_plan');
    if (2 !== $plan->getNumberOfRequiredParameters() || '?int' !== (string) $plan->getReturnType()) {
        throw new LogicException('Unexpected URL planner signature.');
    }
    foreach ($plan->getParameters() as $parameter) {
        if ('mixed' !== (string) $parameter->getType() || !$parameter->getAttributes(SensitiveParameter::class)) {
            throw new LogicException('Unexpected URL planner parameter.');
        }
    }
    $call = $plan->getClosure();
    foreach ([[[], '/'], [$helper, []], [null, new stdClass()], [null, str_repeat('a', 4097)]] as [$owner, $path]) {
        if (null !== planUrl($owner, $path) || null !== $call($owner, $path)) {
            throw new LogicException('Unsupported input must retain PHP dispatch.');
        }
    }
    foreach (['//host', 'a://b', '/dir/next', 'x:y', '?a', '#b', 'next', "a\0b"] as $path) {
        foreach ([$helper, null] as $owner) {
            $expected = symfony_rust_url_route($helper, $path, null !== $owner);
            if ($expected !== planUrl($owner, $path) || $expected !== $call(path: $path, helper: $owner)) {
                throw new LogicException('The URL planners disagree.');
            }
        }
    }
}

for ($i = 0; $i < 4096; ++$i) {
    $external = '//host/'.$i;
    $local = '/dir/'.$i;
    if ($external !== $helper->getAbsoluteUrl($external) || $external !== $helper->getRelativePath($external)
        || (string) $i !== $helper->getRelativePath($local) || 'https://example.test'.$local !== $helper->getAbsoluteUrl($local)) {
        throw new LogicException('URL resolution changed during warmup.');
    }
}
echo "URL plans passed 4096 iterations.\n";
