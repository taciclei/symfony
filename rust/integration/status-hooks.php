<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\HttpFoundation\Response;

require dirname(__DIR__).'/test-runtime/vendor/autoload.php';

if (('rust' === $argv[1]) !== extension_loaded('symfony_rust')) {
    throw new LogicException('Unexpected extension state.');
}
$response = new class extends Response {
    public array $values;
    protected int $statusCode {
        get {
            $value = array_shift($this->values);

            return $value instanceof Throwable ? throw $value : $value;
        }
    }

    public function __construct()
    {
    }
};
$error = new RuntimeException('Status changed.');
for ($i = 0; $i < 4096; ++$i) {
    $response->values = [199, 201, $error, $error, 200, 201];
    if ($response->isSuccessful()) {
        throw new LogicException('The first read must short-circuit.');
    }
    for ($j = 0; $j < 2; ++$j) {
        try {
            $response->isSuccessful();
            throw new LogicException('The status hook must throw.');
        } catch (RuntimeException $e) {
            if ($e !== $error) {
                throw $e;
            }
        }
    }
    if (!$response->isSuccessful() || $response->values) {
        throw new LogicException('Status reads did not recover.');
    }
}

echo "Status hooks passed 4096 iterations.\n";
