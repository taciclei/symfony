<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\DependencyInjection\Compiler\AutowirePass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\TypedReference;

require dirname(__DIR__).'/test-runtime/vendor/autoload.php';

[, $mode, $directory, $iterations] = $argv;
$iterations = (int) $iterations;
if (('rust' === $mode) !== extension_loaded('symfony_rust') || !(opcache_get_status(false)['opcache_enabled'] ?? false)) {
    throw new RuntimeException('Unexpected extension or OPcache state.');
}

if ('php' === $mode) {
    spl_autoload_register(static function (string $class) use ($directory): void {
        $prefix = 'Symfony\\Component\\';
        if (str_starts_with($class, $prefix)) {
            $file = $directory.'/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
            if (is_file($file)) {
                require $file;
            }
        }
    }, true, true);
}

foreach ([AutowirePass::class, ContainerBuilder::class, Target::class, TypedReference::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

interface AutowiringLeft
{
}

interface AutowiringRight
{
}

class AutowiringImplementation implements AutowiringLeft, AutowiringRight
{
}

class AutowiringConsumer
{
    public function __construct(public AutowiringLeft&AutowiringRight $client)
    {
    }
}

$results = [];
$cases = ['plain', 'words', 'binary', 'class', 'named', 'invalid', 'missing', 'union', 'intersection', 'nullable', 'target', 'chain', 'pass'];
$container = new ContainerBuilder();
$container->register('client', AutowiringImplementation::class);
$container->register('other', AutowiringImplementation::class);
foreach ([AutowiringLeft::class, AutowiringRight::class] as $interface) {
    $container->setAlias($interface, 'client');
    $container->setAlias($interface.' $specialClient', 'other');
}
$container->setAlias('level0', 'client');
for ($i = 1; $i <= 32; ++$i) {
    $container->setAlias('level'.$i, 'level'.($i - 1));
}
$pass = new AutowirePass();
(new ReflectionProperty(AutowirePass::class, 'container'))->setValue($pass, $container);
$lookup = new ReflectionMethod(AutowirePass::class, 'getAutowiredReference');
$index = new ReflectionMethod(AutowirePass::class, 'populateAutowiringAlias');
$aliases = new ReflectionProperty(AutowirePass::class, 'autowiringAliases');
$resolve = new ReflectionMethod(AutowirePass::class, 'resolveAlias');

foreach ($cases as $case) {
    $name = match ($case) {
        'plain' => 'specialClient',
        'words' => '  Special--client!',
        'binary' => "\xff_abc\x7f.Check",
        default => '',
    };
    $target = new Target($name);
    $type = match ($case) {
        'class' => AutowiringLeft::class,
        'named' => AutowirePass::class.' $specialClient',
        'invalid' => 'app.some_name',
        'missing' => 'NoSuch\\Type',
        'union' => 'AutowiringRight|AutowiringLeft',
        'intersection' => 'AutowiringRight&AutowiringLeft',
        default => 'null|AutowiringLeft|int|string',
    };
    $ref = new TypedReference($type, $type, ContainerInterface::EXCEPTION_ON_INVALID_REFERENCE, 'target' === $case ? 'special-client' : null);
    $aliases->setValue($pass, []);
    $parse = in_array($case, ['plain', 'words', 'binary'], true);
    $populate = in_array($case, ['class', 'named', 'invalid', 'missing'], true);
    $count = 'pass' === $case ? max(10, intdiv($iterations, 20)) : $iterations;
    $output = null;
    for ($i = -10; $i < $count; ++$i) {
        if (0 === $i) {
            $start = hrtime(true);
        }
        if ($parse) {
            $output = $target->getParsedName();
        } elseif ($populate) {
            $index->invoke($pass, $type);
        } elseif ('chain' === $case) {
            $output = $resolve->invoke($pass, 'level32');
        } elseif ('pass' === $case) {
            $builder = new ContainerBuilder();
            $builder->register('client', AutowiringImplementation::class);
            $builder->setAlias(AutowiringLeft::class, 'client');
            $builder->setAlias(AutowiringRight::class, 'client');
            $consumer = $builder->register('consumer', AutowiringConsumer::class)->setAutowired(true);
            (new AutowirePass())->process($builder);
            $output = (string) $consumer->getArgument(0);
        } else {
            $output = (string) $lookup->invoke($pass, $ref, true);
        }
    }
    $results['autowire '.$case] = (hrtime(true) - $start) / $count;
    if ($populate) {
        $output = $aliases->getValue($pass);
    }
    $expected = match ($case) {
        'plain', 'words' => 'specialClient',
        'binary' => "\xffAbc\x7fCheck",
        'class' => [AutowiringLeft::class => ['' => '']],
        'named' => [AutowirePass::class => ['specialClient' => 'specialClient']],
        'invalid', 'missing' => [],
        'target' => 'AutowiringLeft $specialClient',
        'nullable' => AutowiringLeft::class,
        default => 'client',
    };
    if ($output !== $expected) {
        throw new LogicException('Unexpected result for '.$case.': '.var_export($output, true));
    }
}
echo json_encode($results, \JSON_THROW_ON_ERROR);
