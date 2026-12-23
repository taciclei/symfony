<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\Request;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$loaded = extension_loaded('symfony_rust');
$compatible = defined('SYMFONY_RUST_ABI_1');
if ($loaded !== ('php' !== $argv[1]) || $compatible !== ('rust' === $argv[1])) {
    throw new LogicException('Unexpected runtime.');
}
if ('legacy' === $argv[1] && function_exists('symfony_rust_compiler_passes')) {
    throw new LogicException('Expected a missing compiler helper.');
}
if (!(new PassConfig())->getPasses()) {
    throw new LogicException('Missing passes.');
}
$builder = new ContainerBuilder();
$builder->register('example', stdClass::class)->setPublic(true);
$builder->compile();
if (!$builder->get('example') instanceof stdClass || ['"tag"'] !== Request::create('/', server: ['HTTP_IF_NONE_MATCH' => '"tag"'])->getETags()) {
    throw new LogicException('Unexpected compiler or request result.');
}

echo $argv[1];
