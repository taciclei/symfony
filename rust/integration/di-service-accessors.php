<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\DependencyInjection\Dumper;

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

use function symfony_rust_service_accessor as serviceAccessor;
use function var_export as exportValue;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

$native = 'rust' === $argv[1];
if ($native !== \extension_loaded('symfony_rust') || $native !== \function_exists('symfony_rust_service_accessor')) {
    throw new \LogicException('Unexpected accessor backend.');
}

$builder = new ContainerBuilder();
$builder->compile();
$dumper = new PhpDumper($builder);
$definitions = new \ReflectionProperty(ContainerBuilder::class, 'definitions');
$page = new Definition();
$definitions->setValue($builder, ['page' => $page, "a\nb" => $page, "a\0b" => $page, 'custom' => new class extends Definition {}]);
$read = new \ReflectionMethod($dumper, 'getServiceAccessor');
if ($native) {
    if (false !== serviceAccessor($dumper, 'page', false)
        || false !== serviceAccessor($dumper, 'page', false, 'abc')
        || null !== serviceAccessor($dumper, 'missing', true)
        || null !== serviceAccessor($dumper, 'custom', true)
        || null !== serviceAccessor($dumper, "a\nb", false)
        || null !== serviceAccessor($dumper, "a\0b", true)
        || null !== serviceAccessor($dumper, 'page', 1)
        || null !== serviceAccessor($dumper, 'page', true, [])
        || null !== serviceAccessor($dumper, 'page', true, str_repeat('a', 1048576))
    ) {
        throw new \LogicException('Unexpected lookup decision.');
    }

    for ($i = 0; $i < 512; ++$i) {
        $page->setPublic(0 === $i % 2);
        $slot = $page->isPublic() ? "\$container->services['page']" : "\$container->privates['page']";
        $body = "a$i\n0\n\n\xFF\0\n";
        $guard = "        try {\n    a$i\n0\n\n    \xFF\0\n        } catch (\\Throwable \$e) {\n            unset($slot);\n\n            throw \$e;\n        }\n";
        if ($slot !== serviceAccessor($dumper, 'page', true)
            || $guard !== serviceAccessor($dumper, 'page', true, $body)
        ) {
            throw new \LogicException('Incorrect private or public cleanup.');
        }
    }
}

// The multiline export calls var_export inside a separate closure. It cannot
// bind the ordinary export on behalf of the next ID.
if ("\$container->privates['a'.\"\\n\".'b']" !== $read->invoke($dumper, "a\nb")) {
    throw new \LogicException('Incorrect line break.');
}
if (!\function_exists(__NAMESPACE__.'\var_export')) {
    function var_export(mixed $value, bool $return): string
    {
        return exportValue('local-'.$value, $return);
    }
}
foreach ([true, false, true] as $public) {
    $page->setPublic($public);
    $slot = $public ? 'services' : 'privates';
    if ("\$container->{$slot}['local-page']" !== $read->invoke($dumper, 'page')) {
        throw new \LogicException('Lost a late export override.');
    }
}
