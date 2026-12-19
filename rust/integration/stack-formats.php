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

require dirname(__DIR__).'/test-runtime/vendor/autoload.php';

$native = 'rust' === $argv[1];
if ($native !== extension_loaded('symfony_rust') || !(opcache_get_status(false)['jit']['on'] ?? false)) {
    throw new LogicException('Unexpected extension or tracing JIT state.');
}

$stack = new class extends RequestStack {};
$stack->resetRequestFormats();
$request = new Request();
$formats = new ReflectionProperty(Request::class, 'formats');
if ($native) {
    $request->setFormat('preserved', 'application/preserved');
    $other = new class extends RequestStack {
        public function resetRequestFormats(): void
        {
            if (symfony_rust_stack_reset()) {
                throw new LogicException('A different scope reached the registry.');
            }
        }
    };
    $other->resetRequestFormats();
    if (symfony_rust_stack_reset() || 'application/preserved' !== $request->getMimeType('preserved')) {
        throw new LogicException('An unrelated caller reset the registry.');
    }
    $argument = (new ReflectionFunction('symfony_rust_mime_row'))->getParameters()[0];
    if (!$argument->getAttributes(SensitiveParameter::class)) {
        throw new LogicException('Missing sensitive parameter attribute.');
    }
}

$reset = $stack->resetRequestFormats(...);
for ($i = 0; $i < 4096; ++$i) {
    $key = $i % 2 ? '0' : "a\0\xFE";
    $value = "text/$i";
    $request->setFormat($key, $value);
    $before = $formats->getValue();
    $request->setFormat($key, ['alias' => &$value]);
    $value = 'changed';
    if (["text/$i"] !== $before[$key] || ['alias' => 'changed'] !== $formats->getValue()[$key]) {
        throw new LogicException('A format write lost a reference or overwrote a snapshot.');
    }

    if ($i % 3) {
        $reset();
    } else {
        $stack->resetRequestFormats();
    }
    if (null !== $formats->getValue()) {
        throw new LogicException('The format registry survived a reset.');
    }
}

echo "Stack formats passed 4096 iterations.\n";
