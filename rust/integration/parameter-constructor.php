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
use Symfony\Component\HttpFoundation\ParameterBag;
use Symfony\Component\HttpFoundation\ServerBag;

require dirname(__DIR__).'/test-runtime/vendor/autoload.php';

$native = 'rust' === $argv[1];
if ($native !== extension_loaded('symfony_rust')) {
    throw new LogicException('Unexpected extension state.');
}

$internal = $native && !\PHP_DEBUG && !ini_get('opcache.preload');
foreach ([ParameterBag::class, InputBag::class, ServerBag::class] as $class) {
    $constructor = new ReflectionMethod($class, '__construct');
    if ($constructor->isInternal() !== $internal || !$constructor->getParameters()[0]->isPromoted()) {
        throw new LogicException('Unexpected constructor for '.$class);
    }
}

require dirname(__DIR__, 2).'/src/Symfony/Component/HttpFoundation/Internal/ParameterBagConstructor.php';

for ($i = 0; $i < 4096; ++$i) {
    $value = $i;
    $source = ['value' => &$value, '01' => null];
    $input = new InputBag(parameters: $source);
    $server = new ServerBag($source);
    $parameters = new ParameterBag();
    $source['extra'] = true;
    ++$value;
    if (['value' => $i + 1, '01' => null] !== $input->all() || $input->all() !== $server->all() || [] !== $parameters->all()) {
        throw new LogicException('Unexpected initial parameters.');
    }

    $parameters->__construct($source);
    $input->__construct();
    if ($source !== $parameters->all() || [] !== $input->all()) {
        throw new LogicException('Unexpected replacement parameters.');
    }
}

echo "Parameter constructors passed 4096 iterations.\n";
