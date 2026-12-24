<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace SymfonyRust\Integration\DumperText;

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;

use function symfony_rust_dumper_text as dumperText;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

$native = 'rust' === $argv[1];
if ($native !== \extension_loaded('symfony_rust') || $native !== \function_exists('symfony_rust_dumper_text')) {
    throw new \LogicException('Unexpected dumper backend.');
}

if ($native) {
    if (!dumperText() || 'name' !== dumperText('%name%') || false !== dumperText('%name% extra')
        || "'item'" !== dumperText("'item'", true) || "'100%'" !== dumperText("'100%%'", true)
        || ["'", 'a', '%b% ', 'c', "'"] !== dumperText("'%a%%b% %c%'", true)
    ) {
        throw new \LogicException('Unexpected dumper text plan.');
    }

    $limit = str_repeat('x%a%', 128);
    if (257 !== \count(dumperText($limit, true)) || null !== dumperText($limit.'x%a%', true)
        || null !== dumperText(str_repeat('a', 65537)) || null !== dumperText([], true)
    ) {
        throw new \LogicException('Unexpected dumper limits.');
    }

    preg_match('//u', "\xff");
    $result = dumperText('%name%');
    if (null !== $result || \PREG_BAD_UTF8_ERROR !== preg_last_error()) {
        throw new \LogicException('A prior pattern error must reach PHP.');
    }
    preg_match('//', '');
}

$builder = new ContainerBuilder();
$builder->setParameter('label', 'shop');
$builder->setParameter('count', 7);
$builder->setParameter('enabled', true);
$definition = $builder->register('catalog', \ArrayObject::class)->setPublic(true);
$builder->compile();

// Change the arguments after compilation so that the dumper receives the placeholders.
$definition->setArguments([['%enabled%', '%count%', '%label% items', '100%%', '%label%%count%']]);
$dumper = new PhpDumper($builder);
$options = ['class' => 'CatalogTextContainer', 'build_time' => 1234567890];
$code = $dumper->dump($options);
if ($code !== $dumper->dump($options)) {
    throw new \LogicException('Inconsistent generated text.');
}

eval(substr($code, 5));
$services = new \CatalogTextContainer();
if ([true, 7, 'shop items', '100%', 'shop%count%'] !== $services->get('catalog')->getArrayCopy()) {
    throw new \LogicException('Unexpected catalog values.');
}
