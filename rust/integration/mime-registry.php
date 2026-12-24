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

$request = new Request();
$child = new class extends Request {
    public static ?array $formats = [];
};
$read = Request::getMimeTypes(...);
$write = $request->setFormat(...);
$other = $child::getMimeTypes(...);

if ($native) {
    $request->setFormat('preserved', 'text/preserved');
    $unrelated = new class extends Request {
        public function setFormat(string $format, string|array $mimeTypes): void
        {
            if (symfony_rust_mime_write()) {
                throw new LogicException('An unrelated method wrote to the registry.');
            }
        }

        public static function getMimeTypes(string $format): array
        {
            if (false !== symfony_rust_mime_list()) {
                throw new LogicException('An unrelated method read the registry.');
            }

            return [];
        }
    };
    $unrelated->setFormat('preserved', 'text/unexpected');
    $unrelated::getMimeTypes('preserved');
    $bound = Closure::bind(fn ($key, $value) => $this === $request && symfony_rust_mime_write(), $request, Request::class);
    if ($bound('preserved', 'text/replaced') || symfony_rust_mime_write() || false !== symfony_rust_mime_list() || ['text/preserved'] !== $read('preserved')) {
        throw new LogicException('An unrelated caller reached the registry.');
    }
}

$stack = new RequestStack();
for ($i = 0; $i < 4096; ++$i) {
    $key = $i % 2 ? '-8' : "08\0\xFF";
    $value = "text/$i";
    $write(mimeTypes: $value, format: $key);
    $child->setFormat($key, "child/$i");
    $before = $read($key);
    $write($key, ['alias' => &$value]);
    $value = 'updated';
    if (["text/$i"] !== $before || ['alias' => 'updated'] !== $read($key) || ["child/$i"] !== $other($key)) {
        throw new LogicException('A write lost the key, row alias or late static registry.');
    }
    if (0 === $i % 8) {
        $stack->resetRequestFormats();
        if ([] !== $read($key) || ["child/$i"] !== $other($key)) {
            throw new LogicException('A read retained a stale registry after reset.');
        }
    }
}

echo "MIME registry passed 4096 iterations.\n";
