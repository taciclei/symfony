<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\HttpFoundation\InputBag;

require dirname(__DIR__).'/test-runtime/vendor/autoload.php';

$native = 'rust' === $argv[1];
$method = new ReflectionMethod(InputBag::class, 'getString');
if ($native !== extension_loaded('symfony_rust') || $method->isInternal() !== ($native && !ini_get('opcache.preload'))
    || 1 !== $method->getNumberOfRequiredParameters() || 'string' !== (string) $method->getReturnType()
    || '' !== $method->getParameters()[1]->getDefaultValue()) {
    throw new LogicException('Unexpected InputBag string reader.');
}

$bag = new InputBag(['key' => 'stored']);
for ($i = 0; $i < 4096; ++$i) {
    $value = [null, true, false, -$i, $i / 10, "a\0\xff"][$i % 6];
    $bag->set('key', $value);
    if ((string) $value !== $bag->getString('key', 'other') || '' !== $bag->getString('missing')
        || 'x' !== $bag->getString(default: 'x', key: 'missing')) {
        throw new LogicException('String reads lost the input value or the default.');
    }
}
