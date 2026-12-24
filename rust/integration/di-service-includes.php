<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace SymfonyRust\Integration\ServiceIncludes;

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;

use function symfony_rust_service_includes as serviceIncludes;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

$native = 'rust' === $argv[1];
if ($native !== \extension_loaded('symfony_rust') || $native !== \function_exists('symfony_rust_service_includes')) {
    throw new \LogicException('Unexpected include backend.');
}

$builder = new ContainerBuilder();
$builder->register('child', ChildService::class)->setPublic(true)->addTag('fast');
$builder->register('parent', ParentService::class)->setPublic(true);
$builder->compile();
$dumper = new PhpDumper($builder);
$options = ['file' => __FILE__, 'hot_path_tag' => 'fast', 'inline_class_loader' => true, 'build_time' => 1234567890];
$code = $dumper->dump($options);
if (1 !== substr_count($code, "di-service-includes.php';") || $code !== $dumper->dump($options)) {
    throw new \LogicException('Unexpected shared include.');
}

if ($native) {
    $files = ['child' => 'child', 'parent' => 'first', 'alias' => 'first', 'trait' => 'skip', 'zero' => '0'];
    unset($files['child']);
    $files['child'] = "last\0\xff";
    $required = ['skip' => true, 0 => null];
    $proxy = "include_once first;\ninclude_once last\0\xff;\n";
    if ($proxy !== serviceIncludes($files, $required, 'proxy')
        || [$proxy, ['first' => true, "last\0\xff" => true]] !== serviceIncludes($files, $required, 'inline_proxy')
        || "        include_once first;\n        include_once last\0\xff;\n" !== serviceIncludes($files, $required, 'service')
    ) {
        throw new \LogicException('Unexpected include order.');
    }
    $loader = "\n        \$this->privates['service_container'] = static function (\$container) {\n            include_once first;\n            include_once 0;\n            include_once last\0\xff;\n            include_once __DIR__.'/proxy-classes.php';\n        };\n";
    $seen = ['skip' => true, 0 => true, 'first' => true, "last\0\xff" => true];
    if ([$loader, $seen] !== serviceIncludes($files, $required, 'hot_proxy') || '' !== serviceIncludes($files, $seen, 'hot')
        || ['skip' => true, 0 => null] !== $required
    ) {
        throw new \LogicException('Unexpected hot include.');
    }

    $key = null;
    $references = ['last' => &$key];
    if (null !== serviceIncludes(['first', 'last'], $references, 'hot') || null !== $key || ['last' => null] !== $references
        || null !== serviceIncludes(['first', new \stdClass()], [], 'inline_proxy')
        || null !== serviceIncludes(['first', str_repeat('x', 1048576)], [], 'hot')
        || null !== serviceIncludes('bad', [], 'service') || null !== serviceIncludes([], [], 'unknown')
    ) {
        throw new \LogicException('Unsafe include batch accepted.');
    }
}

class ParentService
{
}

final class ChildService extends ParentService
{
}
