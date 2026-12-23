<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\ContainerBuilder;

require_once dirname(__DIR__, 2).'/vendor/autoload.php';

final class ConstructorKeyProbe
{
    public array $values;

    public function __construct(...$values)
    {
        $this->values = $values;
    }
}

$native = 'rust' === $argv[1];
$phase = $argv[2] ?? 'roots';
if ($native !== extension_loaded('symfony_rust') || $native && !function_exists('symfony_rust_constructor_keys')) {
    throw new LogicException('Unexpected constructor key support.');
}

$builder = new ContainerBuilder();
$definition = $builder->register('probe', ConstructorKeyProbe::class)->setShared(false)->setArguments(['$start' => 1]);
if (['start' => 1] !== $builder->get('probe')->values) {
    throw new LogicException('Unexpected first service.');
}

if ('roots' === $phase) {
    $value = new stdClass();
    $source = [1, 2, 3, 'plain' => 'before', 'T $plain' => &$value, 'int $-7' => &$value, 'end$' => false];
    unset($source[0], $source[2]);
    $expected = [1 => 2, 'plain' => &$value, -7 => &$value, '' => false];
    $result = $native ? symfony_rust_constructor_keys($builder, $source) : array_combine(array_map(static fn ($key) => preg_replace('/^.*\\$/', '', $key), array_keys($source)), $source);
    if ($result !== $expected) {
        throw new LogicException('Unexpected duplicate order.');
    }
    $result['plain'] = 42;
    if (42 !== $value || 42 !== $result[-7] || 42 !== $source['T $plain']) {
        throw new LogicException('Argument reference was detached.');
    }
    if ($native && (null !== symfony_rust_constructor_keys(new class extends ContainerBuilder {}, $source)
        || null !== symfony_rust_constructor_keys($builder, false)
        || null !== symfony_rust_constructor_keys($builder, ['a' => 1, "inner\n\$name" => 2]))) {
        throw new LogicException('Expected PHP fallback.');
    }
} elseif ('live' === $phase) {
    $builder->setParameter('name', 'first');
    $definition->setArguments(['int $%name%' => 2]);
    foreach (['first', 'second'] as $name) {
        $builder->setParameter('name', $name);
        preg_match('//u', "\xff");
        if (\PREG_BAD_UTF8_ERROR !== preg_last_error() || $native && null !== symfony_rust_constructor_keys($builder, ['$name' => 2])) {
            throw new LogicException('Previous PCRE error was hidden.');
        }
        if ([$name => 2] !== $builder->get('probe')->values || \PREG_NO_ERROR !== preg_last_error()) {
            throw new LogicException('Expected fresh parameter and PCRE state.');
        }
    }
    $limit = ini_set('pcre.backtrack_limit', '128');
    try {
        if ($native && null !== symfony_rust_constructor_keys($builder, ['$name' => 2])) {
            throw new LogicException('PCRE settings were ignored.');
        }
    } finally {
        ini_set('pcre.backtrack_limit', $limit);
    }
} elseif ('lifetime' === $phase) {
    for ($mask = 0; $mask < 4096; ++$mask) {
        $object = new stdClass();
        $weak = WeakReference::create($object);
        $source = $expected = [];
        for ($i = 0; $i < 12; ++$i) {
            $name = $mask & (1 << $i) ? 'common' : 'key'.$i;
            $source['type'.$i.'$$'.$name] = $expected[$name] = 0 === $i ? $object : $i;
        }
        if ($native && $expected !== symfony_rust_constructor_keys($builder, $source)) {
            throw new LogicException('Unexpected native duplicate order.');
        }
        $definition->setArguments($source);
        $item = $builder->get('probe');
        if ($expected !== $item->values) {
            throw new LogicException('Unexpected service arguments.');
        }
        $definition->setArguments([]);
        unset($item, $object, $source, $expected);
        if (null !== $weak->get()) {
            throw new LogicException('Leaked constructor argument.');
        }
    }
} else {
    throw new InvalidArgumentException('Unknown constructor key phase.');
}

echo "Constructor key checks passed ($phase).\n";
