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
use Symfony\Component\DependencyInjection\Compiler\ResolveInstanceofConditionalsPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;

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

foreach ([ResolveInstanceofConditionalsPass::class, ContainerBuilder::class, ChildDefinition::class] as $class) {
    if (!str_starts_with((new ReflectionClass($class))->getFileName(), $directory.'/')) {
        throw new RuntimeException('Unexpected source for '.$class);
    }
}

interface AutoconfigurationBase
{
}

interface AutoconfigurationLeft extends AutoconfigurationBase
{
}

interface AutoconfigurationRight extends AutoconfigurationBase
{
}

class AutoconfigurationParent implements AutoconfigurationLeft
{
}

class AutoconfigurationClient extends AutoconfigurationParent implements AutoconfigurationRight
{
}

class AutoconfigurationOther
{
}

class_alias(AutoconfigurationLeft::class, 'AutoconfigurationAlias');

$results = [];
$cases = ['empty', 'one', 'unrelated', 'inherited', 'alias', 'many', 'unresolved', 'wrap', 'group', 'explicit', 'pass'];
$builder = new ContainerBuilder();
$pass = new ResolveInstanceofConditionalsPass();
$cached = new ReflectionProperty($pass, 'matchingRules');
$loaded = new ReflectionProperty($pass, 'loadedRuleTypes');
$unresolved = new ReflectionProperty($pass, 'unresolvedRuleTypes');
$filter = new ReflectionMethod($pass, 'filterAutoconfigured');
$merge = new ReflectionMethod($pass, 'mergeConditionals');
$matching = [AutoconfigurationRight::class, AutoconfigurationParent::class, AutoconfigurationBase::class, AutoconfigurationLeft::class];
$unrelated = [Traversable::class, Iterator::class, Stringable::class, Countable::class];
foreach ($cases as $case) {
    $class = 'unrelated' === $case ? AutoconfigurationOther::class : AutoconfigurationClient::class;
    $names = match ($case) {
        'empty' => [],
        'one', 'wrap' => [AutoconfigurationLeft::class],
        'alias' => [...$matching, 'AutoconfigurationAlias', 'autoconfigurationleft', 'AUTOCONFIGURATIONBASE'],
        'many' => array_merge($unrelated, $matching, [AutoconfigurationClient::class, 'autoconfigurationparent', 'AUTOCONFIGURATIONLEFT', 'AutoconfigurationAlias', 'autoconfigurationright', 'autoconfigurationbase', 'AUTOCONFIGURATIONPARENT']),
        'unresolved' => ['PendingInterface', ...$matching, 'AnotherPendingInterface'],
        default => array_merge($matching, $unrelated),
    };
    $types = $pending = $rules = $expect = $local = [];
    $group = in_array($case, ['empty', 'wrap', 'group', 'explicit'], true);
    foreach ($names as $name) {
        $rules[$name] = new ChildDefinition('');
        if (!class_exists($name, false) && !interface_exists($name, false)) {
            $pending[$name] = true;
        } else {
            $types[strtolower((new ReflectionClass($name))->name)][] = $name;
        }
        if ($group) {
            $expect[$name] = [$rules[$name]];
        } elseif (isset($pending[$name]) || $class === $name || is_subclass_of($class, $name)) {
            $expect[$name] = $rules[$name];
        }
    }
    if ('explicit' === $case) {
        foreach ([AutoconfigurationLeft::class, AutoconfigurationOther::class] as $name) {
            $local[$name] = new ChildDefinition('');
            $expect[$name][] = $local[$name];
        }
    }
    $loaded->setValue($pass, $types);
    $unresolved->setValue($pass, $pending);
    $count = 'pass' === $case ? max(10, intdiv($iterations, 40)) : $iterations;
    for ($i = -10; $i < $count; ++$i) {
        if (0 === $i) {
            $start = hrtime(true);
        }
        if ($group) {
            $output = $merge->invoke($pass, $rules, $local, $builder);
        } elseif ('pass' === $case) {
            $container = new ContainerBuilder();
            foreach ($names as $name) {
                $container->registerForAutoconfiguration($name)->addTag('match', ['type' => $name]);
            }
            $container->register('client', $class)->setAutoconfigured(true);
            $container->register('other', AutoconfigurationOther::class)->setAutoconfigured(true);
            (new ResolveInstanceofConditionalsPass())->process($container);
        } else {
            $cached->setValue($pass, []);
            $output = $filter->invoke($pass, $builder, $class, $rules);
        }
    }
    $results['autoconfigure '.$case] = (hrtime(true) - $start) / $count;
    if ('pass' === $case) {
        $output = array_column($container->getDefinition('client')->getTag('match'), 'type');
        // Tags follow specificity and reverse registration order at equal depth.
        $expect = [AutoconfigurationParent::class, AutoconfigurationLeft::class, AutoconfigurationRight::class, AutoconfigurationBase::class];
    }
    if ($output !== $expect) {
        throw new LogicException('Unexpected result for '.$case.'.');
    }
}
echo json_encode($results, \JSON_THROW_ON_ERROR);
