<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;
use Symfony\Component\DependencyInjection\ParameterBag\FrozenParameterBag;

require_once dirname(__DIR__, 2).'/vendor/autoload.php';

$native = 'rust' === $argv[1];
$phase = $argv[2] ?? 'roots';
if ($native !== extension_loaded('symfony_rust') || $native && !function_exists('symfony_rust_container_header')) {
    throw new LogicException('Unexpected container header backend.');
}
$template = <<<'PHP'
        private const DEPRECATED_PARAMETERS = [];

        private const NONEMPTY_PARAMETERS = [];

        protected $parameters = [];

        public function __construct()
        {

    PHP;
$render = Closure::bind(static function ($dumper, $files, $target) {
    $dumper->asFiles = $files;
    $dumper->targetDirRegex = $target ? '#^/app/#' : null;

    return $dumper->startClass('Catalog', 'Container', false);
}, null, PhpDumper::class);
$builder = new ContainerBuilder();
$builder->compile();
$dumper = new PhpDumper($builder);
$dumper->dump(['debug' => false, 'build_time' => 1]);
$slot = new ReflectionProperty(Container::class, 'parameterBag');
$original = $builder->getParameterBag();
$method = new ReflectionMethod(PhpDumper::class, 'startClass');
$slot->setValue($builder, new FrozenParameterBag([], ['z' => ['vendor/test', '1', '%s', 'z']], ['a' => 'first']));
if ($native) {
    $bound = $method->getStaticVariables()['bound'];
    if (!$bound || !is_int(symfony_rust_container_header($dumper, $template, $bound))) {
        throw new LogicException('The metadata must bind after the empty layout.');
    }
}
$expected = $render($dumper, true, true);
if (!str_contains($expected, "'a' => 'first'") || !str_contains($expected, 'protected $targetDir;')) {
    throw new LogicException('Missing container metadata.');
}
if ($native) {
    $bound = $method->getStaticVariables()['bound'];
    $header = symfony_rust_container_header($dumper, $template, $bound);
    if (!is_string($header) || '' === $header || !str_contains($expected, $header)
        || null !== symfony_rust_container_header($dumper, $template.'changed', $bound)
        || null !== symfony_rust_container_header($dumper, $template.$template, $bound)
        || null !== symfony_rust_container_header($dumper, str_repeat('x', 8193).$template, $bound)
        || null !== symfony_rust_container_header(new stdClass(), $template, $bound)
    ) {
        throw new LogicException('Unexpected template admission.');
    }
}

if ('roots' === $phase) {
    for ($i = 0; $i < 1024; ++$i) {
        $files = (bool) ($i & 1);
        $target = (bool) ($i & 2);
        $slot->setValue($builder, new FrozenParameterBag([], [], ['key' => "Line\n".$i.' __construct() $parameters = []']));
        $code = $render($dumper, $files, $target);
        if (!str_contains($code, ".\"\\n\".'".$i.' ')
            || ($files ? 2 : 0) !== substr_count($code, '__construct(private')
            || ($files && $target ? 2 : 0) !== substr_count($code, "\$targetDir;\n    protected")
        ) {
            throw new LogicException('Unexpected message substitution.');
        }
        if ($native) {
            $header = symfony_rust_container_header($dumper, $template, $method->getStaticVariables()['bound']);
            if (!is_string($header) || !str_contains($code, $header)) {
                throw new LogicException('The header does not match its current layout.');
            }
        }
    }
} elseif ('live' === $phase) {
    $label = 'first';
    $slot->setValue($builder, new FrozenParameterBag([], [], ['key' => &$label]));
    for ($i = 0; $i < 1024; ++$i) {
        $label = 'live '.$i;
        if (!str_contains($render($dumper, false, false), "'key' => '".$label."'")
            || $native && null !== symfony_rust_container_header($dumper, $template, $bound)
        ) {
            throw new LogicException('A referenced message was frozen.');
        }
    }
} elseif ('lifetime' === $phase) {
    for ($i = 0; $i < 1024; ++$i) {
        $object = new stdClass();
        $slot->setValue($builder, $bag = new FrozenParameterBag([], ['key' => [$object]]));
        $copy = clone $dumper;
        $refs = [WeakReference::create($object), WeakReference::create($bag), WeakReference::create($copy)];
        if ($native && null !== symfony_rust_container_header($copy, $template, $bound)) {
            throw new LogicException('Exported an application object.');
        }
        $render($copy, true, false);
        $slot->setValue($builder, $original);
        unset($object, $bag, $copy);
        foreach ($refs as $ref) {
            if ($ref->get()) {
                throw new LogicException('A temporary object survived the dump.');
            }
        }
    }
} else {
    throw new LogicException('Unknown container header phase.');
}

echo 'Container header checks passed ('.$phase.").\n";
