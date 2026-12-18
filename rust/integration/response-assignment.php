<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

require dirname(__DIR__).'/test-runtime/vendor/autoload.php';

$native = 'rust' === $argv[1];
if ($native !== extension_loaded('symfony_rust')) {
    throw new LogicException('Unexpected extension state.');
}
foreach (['setStatusCode', 'getStatusCode'] as $name) {
    $method = new ReflectionMethod(Response::class, $name);
    if ($method->isInternal() !== ($native && !ini_get('opcache.preload'))) {
        throw new LogicException('Unexpected implementation of '.$name);
    }
}

$validated = new class extends Response {
    public int $calls = 0;

    public function isInvalid(): bool
    {
        ++$this->calls;

        return parent::isInvalid();
    }
};
$hooked = new class extends Response {
    protected string $statusText {
        set => '['.$value.']';
    }
};
$reflection = new ReflectionClass(Response::class);
$proxy = $reflection->newLazyProxy(static fn () => new Response());
$responses = [new Response(), new JsonResponse(), new RedirectResponse('/'), new StreamedResponse(), $validated, $hooked, $proxy, new class extends Response {}];
$phrase = $reflection->getProperty('statusText');
$reason = 'initial';
Response::$statusTexts[299] = &$reason;
for ($i = 0; $i < 4096; ++$i) {
    $response = $responses[$i % count($responses)];
    $reason = "reason\0".$i;
    $text = $i & 8 ? 'custom'.$i : null;
    $expected = $text ?? $reason;
    if ($hooked === $response) {
        $expected = '['.$expected.']';
    }
    if ($response !== $response->setStatusCode(text: $text, code: 299)
        || 299 !== $response->getStatusCode() || $expected !== $phrase->getValue($response)) {
        throw new LogicException('Incorrect status assignment at iteration '.$i);
    }
}
if (513 !== $validated->calls) {
    throw new LogicException('Inherited setter skipped validation.');
}

echo "Response status passed 4096 iterations.\n";
