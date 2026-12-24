<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\AttributeAutoconfigurationPass;
use Symfony\Component\DependencyInjection\Compiler\RegisterAutoconfigureAttributesPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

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

foreach ([AttributeAutoconfigurationPass::class, RegisterAutoconfigureAttributesPass::class, ChildDefinition::class, ContainerBuilder::class, Definition::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

#[Attribute(Attribute::TARGET_ALL)]
class SampleHint
{
}

#[Attribute(Attribute::TARGET_ALL)]
class InheritedHint extends SampleHint
{
}

#[Attribute(Attribute::TARGET_ALL)]
class LeafHint extends InheritedHint
{
}

class_alias(LeafHint::class, 'AliasedHint');

#[AliasedHint]
class ConfiguredSample
{
    #[SampleHint]
    public string $name;

    #[LeafHint]
    public function setName(#[InheritedHint] string $name)
    {
    }
}

$results = [];
$cases = ['disabled', 'match', 'ignore', 'parent', 'alias', 'none', 'class', 'union', 'all', 'recursive', 'pass'];
$enabled = (new Definition(ConfiguredSample::class))->setAutoconfigured(true);
$ignored = (clone $enabled)->addTag('container.ignore_attributes');
$disabled = new Definition(ConfiguredSample::class);
$registration = new RegisterAutoconfigureAttributesPass();
$pass = new AttributeAutoconfigurationPass();
$find = new ReflectionMethod($pass, 'findConfigurators');
$classOnly = static function (ChildDefinition $rule, SampleHint $hint, ReflectionClass $site) {
    $rule->addTag('where', ['name' => $site->getName()]);
};
$union = static function (ChildDefinition $rule, SampleHint $hint, ReflectionMethod|ReflectionParameter $site) {
    $rule->addTag('where', ['name' => $site->getName()]);
};
$all = static function (ChildDefinition $rule, SampleHint $hint, Reflector $site) {
    $rule->addTag('where', ['name' => $site->getName()]);
};
foreach ($cases as $case) {
    $accept = in_array($case, ['disabled', 'match', 'ignore'], true);
    $lookup = in_array($case, ['parent', 'alias', 'none'], true);
    $definition = match ($case) {
        'disabled' => $disabled,
        'ignore' => $ignored,
        default => $enabled,
    };
    $key = 'alias' === $case ? 'AliasedHint' : LeafHint::class;
    $initial = 'none' === $case ? [] : [SampleHint::class => [$all]];
    $builder = new ContainerBuilder();
    $callback = match ($case) {
        'class' => $classOnly,
        'union' => $union,
        default => $all,
    };
    $builder->registerAttributeForAutoconfiguration(SampleHint::class, $callback);
    if ('recursive' === $case) {
        foreach (range(1, 32) as $index) {
            $builder->setDefinition('skip.'.$index, clone $ignored);
        }
    }
    $count = match ($case) {
        'pass', 'recursive' => max(10, intdiv($iterations, 20)),
        default => $iterations,
    };
    $output = null;
    for ($i = -10; $i < $count; ++$i) {
        if (0 === $i) {
            $start = hrtime(true);
        }
        if ($accept) {
            $output = $registration->accept($definition);
        } elseif ($lookup) {
            $map = $initial;
            $output = $find->invokeArgs($pass, [&$map, $key]);
        } elseif ('pass' === $case) {
            $container = new ContainerBuilder();
            $container->registerAttributeForAutoconfiguration(SampleHint::class, $callback);
            $client = $container->register('client', ConfiguredSample::class)->setAutoconfigured(true);
            (new AttributeAutoconfigurationPass())->process($container);
        } else {
            $probe = new AttributeAutoconfigurationPass();
            $probe->process($builder);
        }
    }
    $results['attributes '.$case] = (hrtime(true) - $start) / $count;
    if ($accept) {
        $correct = $output === ('match' === $case);
    } elseif ($lookup) {
        $correct = $output === ('none' === $case ? [] : [$all]) && $map[$key] === $output;
    } elseif ('pass' === $case) {
        $rule = $client->getInstanceofConditionals()[ConfiguredSample::class];
        $correct = [ConfiguredSample::class, 'setName', 'name', 'name'] === array_column($rule->getTag('where'), 'name');
    } else {
        $targets = [];
        foreach (['class', 'method', 'property', 'parameter'] as $kind) {
            $property = new ReflectionProperty($probe, $kind.'AttributeConfigurators');
            if ([$callback] === ($property->getValue($probe)[SampleHint::class] ?? [])) {
                $targets[] = $kind;
            }
        }
        $correct = $targets === match ($case) {
            'class' => ['class'],
            'union' => ['method', 'parameter'],
            default => ['class', 'method', 'property', 'parameter'],
        };
    }
    if (!$correct) {
        throw new LogicException('Unexpected outcome for '.$case.'.');
    }
}
echo json_encode($results, \JSON_THROW_ON_ERROR);
