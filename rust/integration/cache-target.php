<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpFoundation;

use function symfony_rust_cache_target as cacheTargetHeader;

require \dirname(__DIR__).'/test-runtime/vendor/autoload.php';

$native = 'rust' === $argv[1];
$early = 'early' === $argv[2];
if ($native !== \extension_loaded('symfony_rust') || (bool) \ini_get('opcache.preload') !== class_exists(TargetedCacheControl::class, false)) {
    throw new \LogicException('Unexpected extension or preload state.');
}

$response = new Response();
$property = new \ReflectionProperty(TargetedCacheControl::class, 'header');
if (!$early) {
    if ($native) {
        $helper = new \ReflectionFunction('symfony_rust_cache_target');
        $parameter = $helper->getParameters()[0];
        if (1 !== $helper->getNumberOfRequiredParameters() || '?string' !== (string) $helper->getReturnType()
            || 'mixed' !== (string) $parameter->getType() || 'target' !== $parameter->getName()
            || !$parameter->getAttributes(\SensitiveParameter::class)) {
            throw new \LogicException('Unexpected cache target signature.');
        }
        $call = $helper->getClosure();
        foreach ([null, false, 1, [], new \stdClass(), '', "CDN\n", 'A:B', str_repeat('a', 8193)] as $invalid) {
            if (null !== $call($invalid) || null !== cacheTargetHeader($invalid)) {
                throw new \LogicException('Unexpected cache target result.');
            }
        }
        // Builds without the optional PCRE headers always use the PHP path.
        if (null !== symfony_rust_header_utils_join(['public' => true], ',')
            && ('CDN-Cache-Control' !== $call('CDN') || 'Edge+0-Cache-Control' !== cacheTargetHeader('Edge+0'))) {
            throw new \LogicException('Invalid native cache field.');
        }
    }

    for ($i = 0; $i < 4096; ++$i) {
        $target = $i % 2 ? 'Edge+'.$i : 'CDN';
        if ($target.'-Cache-Control' !== $property->getValue($response->cacheControl($target))) {
            throw new \LogicException('Unexpected cache field under JIT.');
        }
    }
}

// Install the override in this process only, before or after PHP binds the call.
if ('early' === $argv[2] || 'late' === $argv[2]) {
    function preg_match(string $pattern, string &$subject): int
    {
        if ('throw' === $subject) {
            throw new \DomainException('Cache target override.');
        }
        $subject = 'custom';

        return 1;
    }
}

foreach (['CDN', 'Edge', 'Edge+0'] as $target) {
    $expected = $early ? 'custom' : $target;
    if ($expected.'-Cache-Control' !== $property->getValue($response->cacheControl($target))) {
        throw new \LogicException('Unexpected cache target binding.');
    }
}
if ($early) {
    try {
        $response->cacheControl('throw');
        throw new \LogicException('Expected an exception from the override.');
    } catch (\DomainException) {
    }
} else {
    echo "Cache targets passed 4096 iterations.\n";
}
