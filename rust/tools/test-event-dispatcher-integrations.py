#!/usr/bin/env python3

import argparse
import json
import os
from pathlib import Path
import subprocess
import sys
import tempfile
import xml.etree.ElementTree as ET


# These skips are in the pinned upstream suite, not introduced by the native runner.
DI_SKIPS = {
    ("Symfony\\Component\\DependencyInjection\\Tests\\Compiler\\IntegrationTest", name)
    for name in ("testNestedLocatorConfiguredViaAttribute", "testSubscribedServiceWithAutowireLocatorAttribute")
} | {
    ("Symfony\\Component\\DependencyInjection\\Tests\\Loader\\IniFileLoaderTest", f"testTypeConversionsWithNativePhp with data set #{index}")
    for index in (12, 15, 19, 21, 22, 23, 24, 25)
}


def read_results(path, expected_skips):
    cases = ET.parse(path).getroot().findall(".//testcase")
    if not cases:
        raise RuntimeError("No integration tests executed: " + str(path))
    result, skipped = [], set()
    for case in cases:
        identity = (case.attrib.get("class", case.attrib.get("classname", "")), case.attrib["name"])
        if case.find("failure") is not None or case.find("error") is not None:
            raise RuntimeError("Integration test failed: " + repr(identity))
        is_skipped = case.find("skipped") is not None
        if is_skipped:
            skipped.add(identity)
        result.append((*identity, case.attrib.get("assertions", ""), is_skipped))
    if skipped != expected_skips:
        raise RuntimeError(f"Upstream skip inventory changed: extra={skipped - expected_skips!r}; missing={expected_skips - skipped!r}")
    return sorted(result)


def integration_php(php, root, preload, routing=False, config=False, autowiring=False):
    command = [php]
    if routing:
        # The unchanged compiled generator test creates more than 32,000 routes.
        command += ["-d", "memory_limit=512M"]
    if preload:
        script = "route-trace-preload.php" if routing else "core-preload.php"
        if config:
            script = "config-resource-preload.php"
        if autowiring:
            script = "dumper-names-preload.php"
        # AbstractKernelTest rewrites and backdates bundles.php at the same path.
        command += ["-d", "opcache.enable_cli=1", "-d", "opcache.validate_timestamps=1",
                    "-d", "opcache.revalidate_freq=0", "-d", "opcache.file_update_protection=2",
                    "-d", "opcache.preload=" + str(root / "rust/integration" / script)]
    return command


def check_backend(php, root, env, native, preload, kernel=False, containers=None, autowiring=False):
    probe = r"""
        echo json_encode([
            extension_loaded('symfony_rust'),
            class_exists(Symfony\Component\EventDispatcher\EventDispatcher::class, false),
            class_exists(Symfony\Component\DependencyInjection\ContainerBuilder::class, false),
            class_exists(Symfony\Component\HttpKernel\HttpKernel::class, false),
        ]);
    """
    state = json.loads(subprocess.check_output([*php, "-r", probe], cwd=root, env=env, text=True))
    if not isinstance(state, list) or len(state) != 4 or state[0] is not native or (preload and not all(state[1:])):
        raise RuntimeError(f"Unexpected extension or preload state: {state!r}")
    if native and preload:
        # A preloaded PHP trait must still select the native dispatch path.
        probe = r"""
            $dispatcher = new Symfony\Component\EventDispatcher\EventDispatcher();
            $name = Symfony\Component\HttpKernel\KernelEvents::REQUEST;
            $before = symfony_rust_kernel_event_required($dispatcher, $name);
            $dispatcher->addListener($name, static fn () => null);
            echo json_encode([$before, symfony_rust_kernel_event_required($dispatcher, $name)]);
        """
        state = json.loads(subprocess.check_output([*php, "-r", probe], cwd=root, env=env, text=True))
        if state != [False, True]:
            raise RuntimeError(f"Native kernel dispatch selection is inactive: {state!r}")
    if autowiring:
        for phase in ("early", "late", "builtin"):
            command = [*php, "rust/integration/autowiring-functions.php", phase]
            output = subprocess.check_output(command, cwd=root, env=env, text=True)
            loaded, observations = json.loads(output)
            expected = [[i + 1 if phase == "early" else 0] * 3
                        + [4 if i == 2 else 0, 0, "helloWorld", "stdClass"] for i in range(6)]
            if loaded is not preload or observations != expected:
                raise RuntimeError(f"Autowiring overrides mismatch after {phase}: {output!r}")
            command = [*php, "rust/integration/autoconfiguration-functions.php", phase]
            output = subprocess.check_output(command, cwd=root, env=env, text=True)
            loaded, observations = json.loads(output)
            calls = [3, 3, 4, 1, 1] if phase == "early" else [0] * 5
            if loaded is not preload or observations != [[*calls, ["RuleSource", "RuleContract"]]] * 4:
                raise RuntimeError(f"Autoconfiguration overrides mismatch after {phase}: {output!r}")
        for phase in ("builtin", "early", "late", "alias", "partial"):
            command = [*php, "rust/integration/attribute-target-functions.php", phase]
            output = subprocess.check_output(command, cwd=root, env=env, text=True)
            loaded, observations = json.loads(output)
            expected = []
            for index in range(4):
                trace = []
                if phase == "early":
                    trace = ["Class", "Method", "exists AttributeAlias", "exists AttributeLeaf",
                             "parent AttributeLeaf", "exists AttributeParent", "parent AttributeParent"]
                elif phase == "alias" and index:
                    trace = ["parent AttributeLeaf", "parent AttributeParent"]
                elif phase == "partial" and index:
                    trace = ["Class", "Method"]
                if phase == "alias" and not index:
                    expected.append([trace, ["AttributeBase", "AttributeLeaf", "AttributeAlias"], []])
                else:
                    expected.append([trace, ["AttributeBase", "AttributeParent", "AttributeLeaf", "AttributeAlias"],
                                     ["configured"]])
            if loaded is not preload or observations != expected:
                raise RuntimeError(f"Attribute overrides mismatch after {phase}: {output!r}")
        probe = r"""
            use Symfony\Component\DependencyInjection\ChildDefinition;
            use Symfony\Component\DependencyInjection\Compiler\CheckDefinitionValidityPass;
            use Symfony\Component\DependencyInjection\Definition;
            use Symfony\Component\DependencyInjection\Reference;

            $loaded = class_exists(CheckDefinitionValidityPass::class, false);
            require 'vendor/autoload.php';
            $available = function_exists('symfony_rust_definition_visibility');
            if ($available) {
                $d = new Definition();
                $state = [
                    symfony_rust_definition_visibility(null),
                    symfony_rust_definition_visibility(new ChildDefinition('base')),
                    symfony_rust_definition_visibility(new class extends Definition {}),
                    symfony_rust_definition_visibility($d),
                    symfony_rust_definition_visibility($d->setClass('Example')),
                    symfony_rust_definition_visibility($d->addTag('test', ['k' => [42, null, false, 1.5]])->setPublic(true)),
                    symfony_rust_definition_visibility($d->addTag('test', ['k' => new Reference('child')])),
                    symfony_rust_definition_visibility($d->addError('deferred')),
                ];
                $fired = false;
                $ghost = (new ReflectionClass(Definition::class))->newLazyGhost(static function () use (&$fired) {
                    $fired = true;
                });
                $state[] = symfony_rust_definition_visibility($ghost);
                $state[] = $fired;
                foreach ([null, '', '0', '00', '0.0', 'Example'] as $class) {
                    for ($flag = 0; $flag < 32; ++$flag) {
                        $d = (new Definition($class))->setSynthetic((bool) ($flag & 1))
                            ->setPublic((bool) ($flag & 2))->setAbstract((bool) ($flag & 4));
                        if ($flag & 8) {
                            $d->addTag('container.service_locator');
                        }
                        if ($flag & 16) {
                            $d->addError('deferred');
                        }
                        $state[] = symfony_rust_definition_visibility($d);
                    }
                }
            }
            echo json_encode([$loaded, $available, $state ?? []]);
        """
        loaded, available, actions = json.loads(subprocess.check_output([*php, "-r", probe], cwd=root, env=env, text=True))
        expected = []
        if native:
            expected = [None, None, None, None, False, True, None, False, None, False]
            for has_class in (False, False, False, True, True, True):
                for flags in range(32):
                    synthetic, public, abstract, locator, errors = (bool(flags & bit) for bit in (1, 2, 4, 8, 16))
                    if errors:
                        expected.append(False)
                    elif (synthetic and not public) or not (abstract or synthetic or has_class or locator):
                        expected.append(None)
                    else:
                        expected.append(public)
        if loaded is not preload or available is not native or actions != expected:
            raise RuntimeError(f"Unexpected definition validation: {loaded!r} {available!r} {actions!r}")
        probe = r"""
            use Symfony\Component\DependencyInjection\Compiler\CheckReferenceValidityPass;
            use Symfony\Component\DependencyInjection\ContainerBuilder;
            use Symfony\Component\DependencyInjection\Definition;
            use Symfony\Component\DependencyInjection\Reference;
            use Symfony\Component\DependencyInjection\TypedReference;

            $loaded = class_exists(CheckReferenceValidityPass::class, false);
            require 'vendor/autoload.php';
            $available = function_exists('symfony_rust_checked_references');
            if ($available) {
                $builder = new ContainerBuilder();
                $target = $builder->register('item');
                $ref = new Reference('item');
                $value = [[new TypedReference('item', 'Item'), $ref, 42]];
                $source = (new Definition())->setArguments($value);
                $state = [
                    symfony_rust_checked_references(null, $source, true),
                    symfony_rust_checked_references($builder, $value, true),
                    symfony_rust_checked_references($builder, $value, false),
                    symfony_rust_checked_references($builder, $source, true),
                    symfony_rust_checked_references($builder, new Reference('missing'), false),
                    symfony_rust_checked_references($builder, new class('item') extends Reference {}, false),
                    symfony_rust_checked_references($builder, [&$ref], false),
                ];
                $target->setAbstract(true);
                $state[] = symfony_rust_checked_references($builder, $source, true);
                $state[] = symfony_rust_checked_references($builder, $source->setSynthetic(true), true);
                $state[] = symfony_rust_checked_references($builder, $source, false);
                $target->setAbstract(false);
                $state[] = symfony_rust_checked_references($builder, $source, false);
                $state[] = symfony_rust_checked_references($builder, $source->addMethodCall('run'), false);
                $state[] = symfony_rust_checked_references($builder, (new Definition())->setFactory([$ref, 'create']), true);
                $initialized = false;
                $ghost = (new ReflectionClass(Definition::class))->newLazyGhost(static function () use (&$initialized) {
                    $initialized = true;
                });
                $state[] = symfony_rust_checked_references($builder, $ghost, true);
                $state[] = $initialized;
                $nested = $ref;
                for ($i = 1; $i <= 33; ++$i) {
                    $nested = [$nested];
                    $state[] = symfony_rust_checked_references($builder, $nested, false);
                }
            }
            echo json_encode([$loaded, $available, $state ?? []]);
        """
        loaded, available, actions = json.loads(subprocess.check_output([*php, "-r", probe], cwd=root, env=env, text=True))
        expected = []
        if native:
            expected = [False, False, True, True, True, False, False, False, True, False, True, False, False, False, False]
            expected += [True] * 32 + [False]
        if loaded is not preload or available is not native or actions != expected:
            raise RuntimeError(f"Unexpected reference validation: {loaded!r} {available!r} {actions!r}")
        probe = r"""
            use Symfony\Component\DependencyInjection\Compiler\CheckArgumentsValidityPass;
            use Symfony\Component\DependencyInjection\Definition;

            $loaded = class_exists(CheckArgumentsValidityPass::class, false);
            require 'vendor/autoload.php';
            $available = function_exists('symfony_rust_checked_arguments');
            if ($available) {
                $definition = new Definition();
                $initialized = false;
                $ghost = (new ReflectionClass(Definition::class))->newLazyGhost(static function () use (&$initialized) {
                    $initialized = true;
                });
                $state = [
                    symfony_rust_checked_arguments(null),
                    symfony_rust_checked_arguments(new class extends Definition {}),
                    symfony_rust_checked_arguments($ghost),
                    $initialized,
                    symfony_rust_checked_arguments($definition),
                    symfony_rust_checked_arguments($definition->setArguments([0, 1, 'name' => 2])),
                    symfony_rust_checked_arguments($definition->setArguments(['a' => 1, 2])),
                    symfony_rust_checked_arguments($definition->setArguments([1 => 1])),
                    symfony_rust_checked_arguments($definition->setArguments(["\xff" => true])),
                    symfony_rust_checked_arguments($definition->addMethodCall('run', [1, '_x' => true])),
                    symfony_rust_checked_arguments($definition->addMethodCall('later', ['bad-key' => true])),
                ];
                $definition->setMethodCalls([]);
                preg_match('//u', "\xff");
                $state[] = symfony_rust_checked_arguments($definition);
                $state[] = PREG_BAD_UTF8_ERROR === preg_last_error();
            }
            echo json_encode([$loaded, $available, $state ?? []]);
        """
        loaded, available, actions = json.loads(subprocess.check_output([*php, "-r", probe], cwd=root, env=env, text=True))
        expected = [False, False, False, False, True, True, False, False, True, True, False, False, True] if native else []
        if loaded is not preload or available is not native or actions != expected:
            raise RuntimeError(f"Unexpected argument validation: {loaded!r} {available!r} {actions!r}")
        probe = r"""
            use Symfony\Component\DependencyInjection\Compiler\PassConfig;

            $loaded = class_exists(PassConfig::class, false);
            require 'vendor/autoload.php';
            $available = function_exists('symfony_rust_compiler_passes');
            if ($available) {
                $config = new PassConfig();
                $merge = $config->getMergePass();
                $first = clone $merge;
                $second = clone $merge;
                $initialized = false;
                $ghost = (new ReflectionClass(PassConfig::class))->newLazyGhost(static function () use (&$initialized) {
                    $initialized = true;
                });
                $expected = $config->getPasses();
                $state = [
                    null === symfony_rust_compiler_passes(null),
                    null === symfony_rust_compiler_passes(new class extends PassConfig {}),
                    null === symfony_rust_compiler_passes($ghost),
                    !$initialized,
                    $expected === symfony_rust_compiler_passes($config),
                    [$first, $first, $second] === symfony_rust_compiler_passes([-1 => [$second], 1 => [$first, $first]]),
                    [] === symfony_rust_compiler_passes([]),
                    null === symfony_rust_compiler_passes(['name' => [$first]]),
                    null === symfony_rust_compiler_passes([[$first], false]),
                ];
                $config->addPass($first, PassConfig::TYPE_OPTIMIZE, 10);
                $state[] = $config->getPasses() === symfony_rust_compiler_passes($config);
                $config->setMergePass($second);
                $state[] = $merge === $expected[0] && $second === symfony_rust_compiler_passes($config)[0];
            }
            echo json_encode([$loaded, $available, $state ?? []]);
        """
        loaded, available, actions = json.loads(subprocess.check_output([*php, "-r", probe], cwd=root, env=env, text=True))
        expected = [True] * 11 if native else []
        if loaded is not preload or available is not native or actions != expected:
            raise RuntimeError(f"Unexpected compiler order: {loaded!r} {available!r} {actions!r}")
        probe = r"""
            use Symfony\Component\Config\Resource\FileResource;
            use Symfony\Component\DependencyInjection\Compiler\AnalyzeServiceReferencesPass;
            use Symfony\Component\DependencyInjection\Compiler\ResolveClassPass;

            require 'vendor/autoload.php';
            $available = function_exists('symfony_rust_pass_resource_plan') && function_exists('symfony_rust_reusable_pass_resource');
            if ($available) {
                $a = new ResolveClassPass();
                $b = new AnalyzeServiceReferencesPass();
                $external = new class extends ResolveClassPass {};
                $ghost = (new ReflectionClass(AnalyzeServiceReferencesPass::class))->newLazyGhost(static function () {
                    throw new LogicException('Unexpected lazy initialization.');
                });
                $ref = [&$a];
                $file = new FileResource('composer.json');
                $state = [
                    null === symfony_rust_pass_resource_plan(null),
                    null === symfony_rust_pass_resource_plan(['key' => $a]),
                    null === symfony_rust_pass_resource_plan($ref),
                    null === symfony_rust_pass_resource_plan([$a, 1]),
                    [0, 1, 1, 3, 1, 0] === symfony_rust_pass_resource_plan([$a, $b, $a, $b, $b, $a]),
                    [0, 0, 0, 0, 0] === symfony_rust_pass_resource_plan([$b, $b, $external, $b, $b]),
                    [0, 0, 0] === symfony_rust_pass_resource_plan([$b, $ghost, $b]),
                    (new ReflectionClass($ghost))->isUninitializedLazyObject($ghost),
                    !symfony_rust_reusable_pass_resource($a),
                    symfony_rust_reusable_pass_resource($file),
                ];
            }
            echo json_encode([$available, $state ?? []]);
        """
        available, actions = json.loads(subprocess.check_output([*php, "-r", probe], cwd=root, env=env, text=True))
        if available is not native or actions != ([True] * 10 if native else []):
            raise RuntimeError(f"Unexpected compiler resource plan {available!r} {actions!r}")
        probe = r"""
            namespace Symfony\Component\DependencyInjection;
            use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;

            require 'vendor/autoload.php';
            $target = (new \ReflectionClass(CompilerPassInterface::class))->getFileName();
            $hits = 0;
            function file_exists($file) {
                global $target, $hits;
                if ($file === $target && 8 === ++$hits) {
                    throw new \LogicException('interface callback');
                }

                return \file_exists($file);
            }
            $builder = new ContainerBuilder();
            try {
                $builder->compile();
                throw new \RuntimeException('The file check was lost.');
            } catch (\LogicException $e) {
                echo json_encode([$hits, $e->getMessage()]);
            }
        """
        actions = json.loads(subprocess.check_output([*php, "-r", probe], cwd=root, env=env, text=True))
        if actions != [8, "interface callback"]:
            raise RuntimeError(f"Unexpected compiler resource callback {actions!r}")
        probe = r"""
            use Symfony\Component\DependencyInjection\Compiler\RemoveBuildParametersPass;
            use Symfony\Component\DependencyInjection\ContainerBuilder;
            use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;

            $loaded = class_exists(RemoveBuildParametersPass::class, false);
            require 'vendor/autoload.php';
            $available = function_exists('symfony_rust_build_parameters') && function_exists('symfony_rust_plain_log');
            if ($available) {
                $bag = new ParameterBag(['foo' => 1, '.a' => [], ".\0" => false, '.' => null, 'a.b' => 1]);
                $initialized = false;
                $ghost = (new ReflectionClass(ParameterBag::class))->newLazyGhost(static function () use (&$initialized) {
                    $initialized = true;
                });
                $builder = new ContainerBuilder();
                $builder->setParameter('.option', 1);
                $builder->log(new RemoveBuildParametersPass(), str_repeat('text', 10));
                $state = [
                    null === symfony_rust_build_parameters(null),
                    null === symfony_rust_build_parameters($ghost),
                    !$initialized,
                    null === symfony_rust_build_parameters(new class extends ParameterBag {}),
                    [] === symfony_rust_build_parameters(new ParameterBag()),
                    ['.a', ".\0", '.'] === symfony_rust_build_parameters($bag),
                    ['.option'] === symfony_rust_build_parameters($builder->getParameterBag()),
                    symfony_rust_plain_log('short'),
                    symfony_rust_plain_log(str_repeat('x_y_', 10)),
                    !symfony_rust_plain_log(str_repeat('x', 38).'EnV_'),
                ];
                $bag->clear();
                $state[] = [] === symfony_rust_build_parameters($bag);
            }
            echo json_encode([$loaded, $available, $state ?? []]);
        """
        loaded, available, actions = json.loads(subprocess.check_output([*php, "-r", probe], cwd=root, env=env, text=True))
        expected = [True] * 11 if native else []
        if loaded is not preload or available is not native or actions != expected:
            raise RuntimeError(f"Unexpected build parameters: {loaded!r} {available!r} {actions!r}")
        probe = r"""
            use Symfony\Component\DependencyInjection\ChildDefinition;
            use Symfony\Component\DependencyInjection\Compiler\ResolveClassPass;
            use Symfony\Component\DependencyInjection\Definition;

            $loaded = class_exists(ResolveClassPass::class, false);
            require 'vendor/autoload.php';
            $available = function_exists('symfony_rust_class_resolution');
            if ($available) {
                $initialized = false;
                $ghost = (new ReflectionClass(Definition::class))->newLazyGhost(static function () use (&$initialized) {
                    $initialized = true;
                });
                $definition = new Definition();
                $state = [
                    null === symfony_rust_class_resolution(null),
                    null === symfony_rust_class_resolution($ghost),
                    !$initialized,
                    true === symfony_rust_class_resolution(new ChildDefinition('parent')),
                    true === symfony_rust_class_resolution(new class extends Definition {}),
                    true === symfony_rust_class_resolution(new class extends Definition {
                        private ?string $class = 'shadowed';
                        private bool $synthetic = true;
                        private array $errors = ['other'];
                    }),
                    null === symfony_rust_class_resolution(new class extends Definition {
                        public function isSynthetic(): bool { throw new LogicException(); }
                    }),
                    null === symfony_rust_class_resolution(new class extends Definition {
                        public function hasErrors(): bool { throw new LogicException(); }
                    }),
                    null === symfony_rust_class_resolution(new class extends ChildDefinition {
                        public function __construct() { parent::__construct('parent'); }
                        public function getClass(): ?string { throw new LogicException(); }
                    }),
                    true === symfony_rust_class_resolution($definition),
                    false === symfony_rust_class_resolution($definition->setClass('')),
                    false === symfony_rust_class_resolution($definition->setClass('0')),
                    true === symfony_rust_class_resolution($definition->setClass(null)),
                    false === symfony_rust_class_resolution($definition->setSynthetic(true)),
                    false === symfony_rust_class_resolution($definition->setSynthetic(false)->addError('deferred')),
                ];
                $unset = Closure::bind(static function (Definition $d) { unset($d->class); }, null, Definition::class);
                $unset($definition);
                $state[] = null === symfony_rust_class_resolution($definition);
            }
            echo json_encode([$loaded, $available, $state ?? []]);
        """
        loaded, available, actions = json.loads(subprocess.check_output([*php, "-r", probe], cwd=root, env=env, text=True))
        expected = [True] * 16 if native else []
        if loaded is not preload or available is not native or actions != expected:
            raise RuntimeError(f"Unexpected class resolution: {loaded!r} {available!r} {actions!r}")
        probe = r"""
            use Symfony\Component\DependencyInjection\ChildDefinition;
            use Symfony\Component\DependencyInjection\Compiler\ResolveFactoryClassPass;
            use Symfony\Component\DependencyInjection\Definition;
            use Symfony\Component\DependencyInjection\Reference;
            use Symfony\Component\DependencyInjection\TypedReference;

            $loaded = class_exists(ResolveFactoryClassPass::class, false);
            require 'vendor/autoload.php';
            $available = function_exists('symfony_rust_factory_class');
            if ($available) {
                $item = (new Definition('Item'))->setFactory([null, 'make']);
                $ref = new TypedReference('repo', 'Repository');
                $child = (new ChildDefinition('base'))->setClass('0')->setFactory([null, 'create']);
                $nested = (new Definition('Node'))->setFactory([null, 'open']);
                $ghost = (new ReflectionClass(Definition::class))->newLazyGhost(static function () {
                    throw new LogicException('Unexpected initialization.');
                });
                $method = 'byReference';
                $state = [
                    null === symfony_rust_factory_class(null),
                    null === symfony_rust_factory_class($ghost),
                    null === symfony_rust_factory_class(new class extends Definition {}),
                    true === symfony_rust_factory_class(new Definition()),
                    ['Item', 'make'] === symfony_rust_factory_class($item),
                    [null, 'make'] === $item->getFactory(),
                    ['0', 'create'] === symfony_rust_factory_class($child),
                    null === symfony_rust_factory_class($item->setClass(null)),
                    ['', 'make'] === symfony_rust_factory_class($item->setClass('')),
                    true === symfony_rust_factory_class($item->setFactory([$ref, 'get'])),
                    true === symfony_rust_factory_class($item->addMethodCall('run', [[$ref]], true)),
                    true === symfony_rust_factory_class($item->setConfigurator([new Reference('service'), 'configure'])),
                    null === symfony_rust_factory_class($item->setFactory([null, &$method])),
                    null === symfony_rust_factory_class($item->setFactory([1 => 'open'])),
                    null === symfony_rust_factory_class($item->setFactory('strlen')),
                    null === symfony_rust_factory_class($item->setFactory([$nested, 'get'])),
                    null === symfony_rust_factory_class($item->setFactory(null)->setArguments([['child' => $nested]])),
                    null === symfony_rust_factory_class($item->setArguments([])->setProperties(['key' => $nested])),
                    null === symfony_rust_factory_class($item->setProperties([])->removeMethodCall('run')),
                    null === symfony_rust_factory_class($child->setChanges(['factory' => false])),
                ];
            }
            echo json_encode([$loaded, $available, $state ?? []]);
        """
        loaded, available, actions = json.loads(subprocess.check_output([*php, "-r", probe], cwd=root, env=env, text=True))
        expected = [True] * 20 if native else []
        if loaded is not preload or available is not native or actions != expected:
            raise RuntimeError(f"Unexpected factory targets: {loaded!r} {available!r} {actions!r}")
        probe = r"""
            use Symfony\Component\DependencyInjection\Argument\AbstractArgument;
            use Symfony\Component\DependencyInjection\ChildDefinition;
            use Symfony\Component\DependencyInjection\Compiler\ResolveNamedArgumentsPass;
            use Symfony\Component\DependencyInjection\Definition;
            use Symfony\Component\DependencyInjection\Reference;

            final class BindingProbe {
                public function bind($id, $name, ...$items) {}
            }
            $loaded = class_exists(ResolveNamedArgumentsPass::class, false);
            require 'vendor/autoload.php';
            $available = function_exists('symfony_rust_definition_arguments') && function_exists('symfony_rust_positional_definition');
            if ($available) {
                $r = new ReflectionMethod(BindingProbe::class, 'bind');
                $ref = new Reference('repo');
                $item = new Definition('Shop', [$ref, ['key' => 1]]);
                $child = new ChildDefinition('base');
                $id = 42;
                $state = [
                    symfony_rust_positional_definition($item),
                    symfony_rust_positional_definition($child->addMethodCall('add', [$ref])),
                    !symfony_rust_positional_definition($child->addMethodCall('extra', ['$a' => 2])),
                    !symfony_rust_positional_definition($item->setArguments(['$id' => $ref])),
                    !symfony_rust_positional_definition($item->setArguments([new AbstractArgument()])),
                    !symfony_rust_positional_definition($item->setArguments([&$id])),
                    !symfony_rust_positional_definition($item->setArguments([NAN])),
                    !symfony_rust_positional_definition($item->setArguments([[$child]])),
                    !symfony_rust_positional_definition(new class extends Definition {}),
                    !symfony_rust_positional_definition($item->setArguments([])->setProperty('n', $child)),
                    [[1 => 'name', 0 => 'id'], [1 => 'x', 0 => $ref]] === symfony_rust_definition_arguments($r, ['$name' => 'x', '$id' => $ref]),
                    [[0 => 0], [0 => 2]] === symfony_rust_definition_arguments($r, ['$id' => 1, 0 => 2]),
                    [[2 => 2, 3 => 3], [2 => 'x', 3 => null]] === symfony_rust_definition_arguments($r, ['$items' => ['b' => 'x', 10 => null]]),
                    [[], []] === symfony_rust_definition_arguments($r, ['$items' => []]),
                    [[2 => 'items'], [2 => false]] === symfony_rust_definition_arguments($r, ['$items' => false]),
                    null === symfony_rust_definition_arguments($r, ['$id' => &$id]),
                    null === symfony_rust_definition_arguments($r, ['$id' => new AbstractArgument()]),
                    null === symfony_rust_definition_arguments($r, ['Service' => $ref]),
                    null === symfony_rust_definition_arguments($r, ['$missing' => true]),
                    null === symfony_rust_definition_arguments(null, ['$id' => $ref]),
                ];
            }
            echo json_encode([$loaded, $available, $state ?? []]);
        """
        loaded, available, actions = json.loads(subprocess.check_output([*php, "-r", probe], cwd=root, env=env, text=True))
        expected = [True] * 20 if native else []
        if loaded is not preload or available is not native or actions != expected:
            raise RuntimeError(f"Unexpected service arguments: {loaded!r} {available!r} {actions!r}")
        probe = r"""
            use Symfony\Component\DependencyInjection\Argument\AbstractArgument;
            use Symfony\Component\DependencyInjection\Argument\BoundArgument;
            use Symfony\Component\DependencyInjection\ChildDefinition;
            use Symfony\Component\DependencyInjection\Compiler\ResolveBindingsPass;
            use Symfony\Component\DependencyInjection\Definition;
            use Symfony\Component\DependencyInjection\Reference;
            use Symfony\Component\DependencyInjection\TypedReference;

            $loaded = class_exists(ResolveBindingsPass::class, false);
            require 'vendor/autoload.php';
            $available = function_exists('symfony_rust_service_binding') && function_exists('symfony_rust_binding_leaf');
            if ($available) {
                $ref = new Reference('repo');
                $typed = new TypedReference('Repo', 'Repo');
                $item = new Definition('Shop', [$ref, ['key' => 1]]);
                $child = new ChildDefinition('base');
                $id = 42;
                $both = new BoundArgument(null);
                $name = new BoundArgument('name');
                $type = new BoundArgument('type');
                $map = ['Repo' => $type, '$label' => $name, 'Repo $displayName' => $both];
                $state = [
                    symfony_rust_binding_leaf($item),
                    symfony_rust_binding_leaf($child->addMethodCall('add', [$ref])),
                    !symfony_rust_binding_leaf($child->addMethodCall('extra', [[$typed]])),
                    !symfony_rust_binding_leaf($item->setArguments([new AbstractArgument()])),
                    !symfony_rust_binding_leaf($item->setArguments([&$id])),
                    !symfony_rust_binding_leaf($item->setArguments([[NAN]])),
                    !symfony_rust_binding_leaf($item->setArguments([[$typed]])),
                    !symfony_rust_binding_leaf($item->setArguments([[$child]])),
                    !symfony_rust_binding_leaf(new class extends Definition {}),
                    !symfony_rust_binding_leaf($item->setArguments([])->setProperty('n', $typed)),
                    !symfony_rust_binding_leaf((new Definition())->setFactory([$typed, 'get'])),
                    !symfony_rust_binding_leaf((new Definition())->setConfigurator([$typed, 'configure'])),
                    $both === symfony_rust_service_binding($map, '\\Repo', 'display_name', 'displayName', 'label'),
                    $name === symfony_rust_service_binding($map, '\\Repo', 'other', 'other', 'label'),
                    $type === symfony_rust_service_binding($map, '\\Repo', 'other', 'other', 'other'),
                    $name === symfony_rust_service_binding($map, '', 'label', 'label', 'label'),
                    $both === symfony_rust_service_binding(['(A&B)|C $n' => $both], '(\\A&\\B)|\\C', 'n', 'n', 'n'),
                    $name === symfony_rust_service_binding(["$\xFF\0" => $name], 'string', "\xFF\0", '', 'n'),
                    false === symfony_rust_service_binding($map, 'Repo', 'n', 'n', 'n'),
                    null === symfony_rust_service_binding(['$x' => null], '', 'x', 'x', 'x'),
                    null === symfony_rust_service_binding(null, 'string', 'x', 'x', 'x'),
                ];
            }
            echo json_encode([$loaded, $available, $state ?? []]);
        """
        loaded, available, actions = json.loads(subprocess.check_output([*php, "-r", probe], cwd=root, env=env, text=True))
        expected = [True] * 21 if native else []
        if loaded is not preload or available is not native or actions != expected:
            raise RuntimeError(f"Unexpected service bindings: {loaded!r} {available!r} {actions!r}")
        probe = r"""
            use Symfony\Component\DependencyInjection\Argument\ServiceClosureArgument;
            use Symfony\Component\DependencyInjection\Argument\ServiceLocatorArgument;
            use Symfony\Component\DependencyInjection\ChildDefinition;
            use Symfony\Component\DependencyInjection\Compiler\ServiceLocatorTagPass;
            use Symfony\Component\DependencyInjection\Definition;
            use Symfony\Component\DependencyInjection\Reference;
            use Symfony\Component\DependencyInjection\TypedReference;

            $loaded = class_exists(ServiceLocatorTagPass::class, false);
            require 'vendor/autoload.php';
            $available = function_exists('symfony_rust_locator_keys') && function_exists('symfony_rust_locator_leaf');
            if ($available) {
                $ref = new Reference('repo');
                $typed = new TypedReference('catalog', 'Catalog');
                $item = new Definition('Shop', [$ref, ['key' => 1]]);
                $child = new ChildDefinition('base');
                $nested = new ServiceLocatorArgument(['db' => $ref]);
                $wrapped = new ServiceClosureArgument($ref);
                $custom = new class('other') extends Reference {};
                $alias = $ref;
                $state = [
                    symfony_rust_locator_leaf($item),
                    symfony_rust_locator_leaf($child->addMethodCall('add', [$typed])),
                    !symfony_rust_locator_leaf($child->addMethodCall('extra', [[$nested]])),
                    !symfony_rust_locator_leaf($item->addTag('container.service_locator')),
                    !symfony_rust_locator_leaf((new Definition())->setBindings(['$db' => $ref])),
                    !symfony_rust_locator_leaf((new Definition())->setProperty('n', $nested)),
                    !symfony_rust_locator_leaf(new class extends Definition {}),
                    symfony_rust_locator_leaf([[$typed, $ref], 3, 'a']),
                    !symfony_rust_locator_leaf([[$nested]]),
                    !symfony_rust_locator_leaf([&$alias]),
                    !symfony_rust_locator_leaf([NAN]),
                    [['repo', 'catalog'], 2] === symfony_rust_locator_keys([$ref, $typed]),
                    [['key', 'repo', 'other', 'catalog'], 2] === symfony_rust_locator_keys(['key' => $typed, $ref, 'other' => null, $typed]),
                    [['repo', 3, 1], null] === symfony_rust_locator_keys([$ref, 3 => $typed, 1 => $ref]),
                    [['repo', 'repo'], 2] === symfony_rust_locator_keys([$ref, $ref]),
                    [[0, 'catalog', '7'], 3] === symfony_rust_locator_keys([false, $typed, new Reference('7')]),
                    [["n\0\xff", 'repo'], 1] === symfony_rust_locator_keys(["n\0\xff" => 1, $ref]),
                    [[-1, 0], null] === symfony_rust_locator_keys([-1 => $ref, 0 => $typed]),
                    [[], 0] === symfony_rust_locator_keys([]),
                    null === symfony_rust_locator_keys([$wrapped]),
                    null === symfony_rust_locator_keys([$custom]),
                    null === symfony_rust_locator_keys([&$alias]),
                    null === symfony_rust_locator_keys([$nested]),
                    null === symfony_rust_locator_keys(null),
                ];
            }
            echo json_encode([$loaded, $available, $state ?? []]);
        """
        loaded, available, actions = json.loads(subprocess.check_output([*php, "-r", probe], cwd=root, env=env, text=True))
        expected = [True] * 24 if native else []
        if loaded is not preload or available is not native or actions != expected:
            raise RuntimeError(f"Unexpected locator keys: {loaded!r} {available!r} {actions!r}")
        probe = r"""
            use Symfony\Component\DependencyInjection\ChildDefinition;
            use Symfony\Component\DependencyInjection\Compiler\DecoratorServicePass;
            use Symfony\Component\DependencyInjection\ContainerBuilder;
            use Symfony\Component\DependencyInjection\Definition;
            use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;

            use Symfony\Component\DependencyInjection\Reference;

            $loaded = class_exists(DecoratorServicePass::class, false);
            require 'vendor/autoload.php';
            $available = function_exists('symfony_rust_decorator_order') && function_exists('symfony_rust_decorator_arguments');
            if ($available) {
                $builder = new ContainerBuilder();
                $state = [
                    null === symfony_rust_decorator_order(null),
                    null === symfony_rust_decorator_order(new class extends ContainerBuilder {}),
                    null === symfony_rust_decorator_order(new ContainerBuilder(new class extends ParameterBag {})),
                    [] === symfony_rust_decorator_order($builder),
                ];
                $builder->register('target')->addTag('role');
                $builder->register('gap');
                $first = $builder->register('z')->setDecoratedService('target', null, PHP_INT_MAX);
                $builder->removeDefinition('gap');
                $last = $builder->register("a\xff")->setDecoratedService('target', null, PHP_INT_MIN);
                $child = new ChildDefinition('base');
                $builder->setDefinition('child', $child)->setDecoratedService('target', null, PHP_INT_MAX);
                $order = [['z', $first], ['child', $child], ["a\xff", $last]];
                $state[] = $order === symfony_rust_decorator_order($builder);
                $state[] = ['target', null, PHP_INT_MIN] === $last->getDecoratedService();
                $state[] = $builder->getDefinition('target')->hasTag('role');
                $wrapper = $builder->register('wrap')->setDecoratedService('z', null, PHP_INT_MAX);
                $state[] = [...$order, ['wrap', $wrapper]] === symfony_rust_decorator_order($builder);
                $wrapper->addTag('container.decoration_order', ['around' => ['child']]);
                $state[] = null === symfony_rust_decorator_order($builder);
                $state[] = $wrapper->hasTag('container.decoration_order');
                $wrapper->clearTag('container.decoration_order');
                $builder->removeDefinition('target');
                $state[] = null === symfony_rust_decorator_order($builder);
                $builder->removeDefinition('wrap');
                $state[] = $order === symfony_rust_decorator_order($builder);
                $builder->setParameter('container.behavior_describing_tags', []);
                $state[] = null === symfony_rust_decorator_order($builder);
                $builder = new ContainerBuilder();
                $builder->setDefinition('custom', new class extends Definition {});
                $state[] = null === symfony_rust_decorator_order($builder);
                $class = new ReflectionClass(Definition::class);
                $lazy = $class->newLazyGhost(static function () { throw new LogicException('Unexpected read.'); });
                $builder->setDefinition('custom', $lazy);
                $state[] = null === symfony_rust_decorator_order($builder);
                $state[] = $class->isUninitializedLazyObject($lazy);
                $builder->removeDefinition('custom');
                $one = $builder->register('one')->setDecoratedService('two');
                $two = $builder->register('two')->setDecoratedService('one');
                $state[] = [['one', $one], ['two', $two]] === symfony_rust_decorator_order($builder);
                $builder->register('7')->setDecoratedService('one');
                $state[] = null === symfony_rust_decorator_order($builder);
                $inner = new Reference('.inner', 2);
                $ordinary = new Reference('inner', 3);
                $item = new Definition('Page', [$inner, ['nested' => $ordinary]]);
                $state[] = true === symfony_rust_decorator_arguments(new Definition());
                $state[] = 2 === symfony_rust_decorator_arguments($item);
                $state[] = $inner === $item->getArgument(0);
                $state[] = true === symfony_rust_decorator_arguments(new Definition(null, [$ordinary]));
                $state[] = false === symfony_rust_decorator_arguments(new Definition(null, [[$inner]]));
                $state[] = false === symfony_rust_decorator_arguments(new Definition(null, [$inner, $inner]));
                $state[] = false === symfony_rust_decorator_arguments(new Definition(null, ['name' => $inner]));
                $state[] = false === symfony_rust_decorator_arguments((new Definition())->setProperty('child', $inner));
                $state[] = false === symfony_rust_decorator_arguments((new Definition())->addMethodCall('load', [$inner]));
                $state[] = false === symfony_rust_decorator_arguments(new Definition(null, [NAN]));
                $state[] = false === symfony_rust_decorator_arguments(new Definition(null, [&$ordinary]));
                $state[] = false === symfony_rust_decorator_arguments(new class extends Definition {});
                $state[] = false === symfony_rust_decorator_arguments($lazy);
                $state[] = $class->isUninitializedLazyObject($lazy);
                $state[] = false === symfony_rust_decorator_arguments(null);
            }
            echo json_encode([$loaded, $available, $state ?? []]);
        """
        loaded, available, actions = json.loads(subprocess.check_output([*php, "-r", probe], cwd=root, env=env, text=True))
        expected = [True] * 33 if native else []
        if loaded is not preload or available is not native or actions != expected:
            raise RuntimeError(f"Unexpected decorator order: {loaded!r} {available!r} {actions!r}")
        probe = r"""
            use Symfony\Component\DependencyInjection\ContainerBuilder;
            use Symfony\Component\DependencyInjection\Definition;
            use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;

            $loaded = class_exists(ContainerBuilder::class, false);
            require 'vendor/autoload.php';
            $available = function_exists('symfony_rust_tagged_services') && function_exists('symfony_rust_tagged_resources');
            if ($available) {
                $builder = new ContainerBuilder();
                $state = [
                    null === symfony_rust_tagged_services(null, 't', false),
                    null === symfony_rust_tagged_services($builder, 1, false),
                    null === symfony_rust_tagged_services($builder, 't', null),
                    null === symfony_rust_tagged_services(new class extends ContainerBuilder {}, 't', false),
                    [] === symfony_rust_tagged_services($builder, 't', false),
                    [] === symfony_rust_tagged_resources($builder, 't', true),
                ];
                $builder->setDefinitions([]);
                $tag = "t\0\xff";
                $builder->register('0')->addTag($tag);
                $builder->register('1')->addTag($tag);
                $builder->register('2')->addTag($tag, ['n' => 2])->addTag($tag);
                $builder->removeDefinition('1');
                $expected = [0 => [[]], 2 => [['n' => 2], []]];
                $state[] = $expected === symfony_rust_tagged_services($builder, $tag, true);
                $builder->register('07')->addTag('1')->addTag('01', ['n' => '01']);
                $state[] = ['07' => [[]]] === symfony_rust_tagged_services($builder, '1', false);
                $state[] = ['07' => [['n' => '01']]] === symfony_rust_tagged_services($builder, '01', false);
                $builder->register('unused');
                $child = $builder->registerChild('child', 'parent')->setTags([$tag => []])->setAbstract(true);
                $builder->removeDefinition('unused');
                $state[] = null === symfony_rust_tagged_services($builder, $tag, true);
                $state[] = $expected + ['child' => []] === symfony_rust_tagged_services($builder, $tag, false);
                $child->addTag('container.excluded');
                $state[] = $expected === symfony_rust_tagged_services($builder, $tag, true);
                $state[] = null === symfony_rust_tagged_resources($builder, $tag, false);
                $resource = $builder->register('file', 'Entity')->addResourceTag('map');
                $state[] = ['file' => [[]]] === symfony_rust_tagged_resources($builder, 'map', true);
                $state[] = [] === symfony_rust_tagged_services($builder, 'map', false);
                $resource->setAbstract(true);
                $state[] = null === symfony_rust_tagged_resources($builder, 'map', true);
                $state[] = ['file' => [[]]] === symfony_rust_tagged_resources($builder, 'map', false);
                $resource->setAbstract(false);
                foreach (['%type%', '%%', '', '0', null] as $name) {
                    $resource->setClass($name);
                    $state[] = null === symfony_rust_tagged_resources($builder, 'map', true);
                }
                $resource->setClass('Entity');
                $custom = new ContainerBuilder(new class extends ParameterBag {});
                $custom->setDefinition('file', $resource);
                $state[] = null === symfony_rust_tagged_resources($custom, 'map', true);
                $state[] = [] === symfony_rust_tagged_resources($custom, 'none', true);
                $builder->register('invalid')->setTags(['test' => 42]);
                $state[] = null === symfony_rust_tagged_services($builder, 'test', false);
                $builder->setDefinition('custom', new class extends Definition {});
                $state[] = null === symfony_rust_tagged_services($builder, $tag, false);
                $builder->removeDefinition('custom');
                $class = new ReflectionClass(Definition::class);
                $lazy = $class->newLazyGhost(static function () { throw new LogicException(); });
                $builder->setDefinition('lazy', $lazy);
                $state[] = null === symfony_rust_tagged_services($builder, $tag, false);
                $state[] = $class->isUninitializedLazyObject($lazy);
            }
            echo json_encode([$loaded, $available, $state ?? []]);
        """
        loaded, available, actions = json.loads(subprocess.check_output([*php, "-r", probe], cwd=root, env=env, text=True))
        expected = [True] * 28 if native else []
        if loaded is not preload or available is not native or actions != expected:
            raise RuntimeError(f"Unexpected tagged services: {loaded!r} {available!r} {actions!r}")
        # An empty search must not bind ParameterBag's str_contains call.
        override = r"""
            namespace Symfony\Component\DependencyInjection\ParameterBag;

            use Symfony\Component\DependencyInjection\ContainerBuilder;

            require 'vendor/autoload.php';
            $builder = new ContainerBuilder();
            $builder->register('first', 'First')->addResourceTag('role');
            $later = $builder->register('later', 'Later');
            if ('early' !== $argv[1]) {
                $builder->findTaggedResourceIds('late' === $argv[1] ? 'role' : 'absent');
            }
            if ('builtin' !== $argv[1]) {
                function str_contains(string $value, string $part): bool
                {
                    if ('First' === $value) {
                        $GLOBALS['later']->addResourceTag('role');
                    }

                    return \str_contains($value, $part);
                }
            }
            echo json_encode(array_keys($builder->findTaggedResourceIds('role')));
        """
        for phase in ("early", "late", "miss", "builtin"):
            result = subprocess.check_output([*php, "-r", override, phase], cwd=root, env=env, text=True)
            expected = ["first"] if phase in ("late", "builtin") else ["first", "later"]
            if json.loads(result) != expected:
                raise RuntimeError(f"Unexpected resource tag lookup after {phase}: {result!r}")
        probe = r"""
            use Symfony\Component\DependencyInjection\Compiler\PriorityTaggedServiceTrait;

            $loaded = trait_exists(PriorityTaggedServiceTrait::class, false);
            require 'vendor/autoload.php';
            $available = function_exists('symfony_rust_tagged_order') && function_exists('symfony_rust_tagged_entry');
            if ($available) {
                $row = static fn ($id, $priority, $position = 0) => [$priority, $position, null, $id, null, [], $priority];
                $low = $row('low', PHP_INT_MIN);
                $high = $row("high\xff", PHP_INT_MAX);
                $late = $row('late', PHP_INT_MAX, 1);
                $next = $row('next', PHP_INT_MAX);
                $rows = [$low, $late, $high, $next];
                $state = [
                    [] === symfony_rust_tagged_order([]),
                    [[9, 0, null, 'immutable', null, [], 9]] === symfony_rust_tagged_order([[9, 0, null, 'immutable', null, [], 9]]),
                    [$high] === symfony_rust_tagged_order([$high]),
                    [2 => $high, 3 => $next, 1 => $late, 0 => $low] === symfony_rust_tagged_order($rows),
                    [$low, $late, $high, $next] === $rows,
                    [$high, $next, $late] === symfony_rust_tagged_order([$high, $next, $late]),
                    null === symfony_rust_tagged_order(null),
                    null === symfony_rust_tagged_order([2 => $low]),
                    null === symfony_rust_tagged_order([$low, []]),
                    [$row('number', '4')] === symfony_rust_tagged_order([$row('number', '4')]),
                    null === symfony_rust_tagged_order([$row('big', '9223372036854775808')]),
                    null === symfony_rust_tagged_order([$row('float', '1e5')]),
                    null === symfony_rust_tagged_order([$row('float', '1.0')]),
                    null === symfony_rust_tagged_order([$row('other', 'App')]),
                    [1 => $row('a', '+02'), 0 => $row('b', '-0')] === symfony_rust_tagged_order([$row('b', '-0'), $row('a', '+02')]),
                    null === symfony_rust_tagged_order([$row('float', 2.5)]),
                    null === symfony_rust_tagged_order([$row('offset', 0, null)]),
                    null === symfony_rust_tagged_order([&$low]),
                    [0, 0, null, 'plain', null, [], null] === symfony_rust_tagged_entry([[]], 'plain', false),
                    $high === symfony_rust_tagged_entry([['priority' => PHP_INT_MAX], ['priority' => -1]], "high\xff", true),
                    $row(7, 0) === symfony_rust_tagged_entry([['priority' => 0]], 7, true),
                    null === symfony_rust_tagged_entry([], 'none', false),
                    null === symfony_rust_tagged_entry([[]], 'default', true),
                    $row('numeric', '10') === symfony_rust_tagged_entry([['priority' => '10']], 'numeric', false),
                    null === symfony_rust_tagged_entry([['before' => 'one']], 'a', false),
                    null === symfony_rust_tagged_entry([['after' => 'two']], 'b', false),
                    null === symfony_rust_tagged_entry([false], 'invalid', false),
                    null === symfony_rust_tagged_entry([[]], [], true),
                    null === symfony_rust_tagged_entry(null, 'invalid', false),
                    null === symfony_rust_tagged_entry([[]], 'invalid', 1),
                ];
                $rows = [];
                for ($i = 0; $i < 257; ++$i) {
                    $rows[] = $row((string) $i, $i % 7, $i % 3);
                }
                $actual = symfony_rust_tagged_order($rows);
                uasort($rows, static fn ($a, $b) => $b[0] <=> $a[0] ?: $a[1] <=> $b[1]);
                $state[] = $actual === $rows;
                $actual[0][3] = 'changed';
                $state[] = '0' === $rows[0][3];
                $priority = 9;
                $rows[0][0] = &$priority;
                $state[] = null === symfony_rust_tagged_order(array_values($rows));
                $state[] = null === symfony_rust_tagged_entry([['priority' => &$priority]], 'a', false);
            }
            echo json_encode([$loaded, $available, $state ?? []]);
        """
        loaded, available, actions = json.loads(subprocess.check_output([*php, "-r", probe], cwd=root, env=env, text=True))
        expected = [True] * 34 if native else []
        if loaded is not preload or available is not native or actions != expected:
            raise RuntimeError(f"Unexpected tag order: {loaded!r} {available!r} {actions!r}")
        override = r"""
            namespace Symfony\Component\DependencyInjection\Compiler;

            use Symfony\Component\DependencyInjection\ContainerBuilder;

            require 'vendor/autoload.php';
            $sorter = new class {
                use PriorityTaggedServiceTrait { findAndSortTaggedServices as public sort; }
            };
            $builder = new ContainerBuilder();
            $builder->register('a')->addTag('role');
            $builder->register('b')->addTag('role', ['priority' => 4]);
            if ('early' !== $argv[1]) {
                $sorter->sort('empty' === $argv[1] ? 'empty' : 'role', $builder);
            }
            if ('builtin' !== $argv[1]) {
                function uasort(array &$rows, callable $compare): bool
                {
                    $GLOBALS['seen'][] = count($rows);

                    return true;
                }
            }
            echo json_encode([array_map('strval', $sorter->sort('role', $builder)), $GLOBALS['seen'] ?? []]);
        """
        for phase in ("early", "late", "empty", "builtin"):
            result = subprocess.check_output([*php, "-r", override, phase], cwd=root, env=env, text=True)
            expected = [["a", "b"], [2]] if phase == "early" else [["b", "a"], []]
            if json.loads(result) != expected:
                raise RuntimeError(f"Unexpected tag comparator after {phase}: {result!r}")
        command = [*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                   "-d", "opcache.jit=tracing", "rust/integration/tagged-order-constraints.php"]
        if subprocess.check_output(command, cwd=root, env=env, text=True, timeout=30) != "64 chains\n":
            raise RuntimeError("Unexpected priority propagation")
        probe = r"""
            use Symfony\Component\DependencyInjection\Compiler\BeforeAfterSorter;

            $loaded = class_exists(BeforeAfterSorter::class, false);
            require 'vendor/autoload.php';
            $available = function_exists('symfony_rust_order_constraints');
            $state = [];
            if ($available) {
                $order = static fn ($seed, $edges, $aliases = [], $priority = true) =>
                    symfony_rust_order_constraints($seed, $edges, $aliases, 'before', 'after', $priority);
                $free = ['first' => null, 'second' => null, 'third' => PHP_INT_MAX];
                $ids = array_keys($free);
                $edges = ['first' => ['after' => ['second'], 'before' => ['third']]];
                $cycle = ['third' => ['before' => ['second']]] + $edges;
                $conflict = ['second' => -1] + $free;
                $positive = array_fill_keys(['second', 'first', 'third'], PHP_INT_MAX);
                $negative = ['second' => PHP_INT_MIN, 'first' => null, 'third' => null];
                $alias = "group\0\xff";
                $state = [
                    [] === $order([], []),
                    [] === $order([], $edges),
                    null === $order($ids, [], [], false),
                    ['second', 'first', 'third'] === $order($ids, $edges, [], false),
                    ['third', 'second', 'first'] === $order($ids, ['first' => ['after' => [$alias]]],
                        [$alias => ['third', 'second', 'first', 'unknown']], false),
                    $positive === $order($free, $edges),
                    array_fill_keys(array_keys($positive), PHP_INT_MIN) === $order($negative, $edges),
                    ['third' => PHP_INT_MAX, 'first' => 0, 'second' => 0] === $order($free, []),
                    ['a' => 7, 'b' => 7, 'c' => 7] === symfony_rust_order_constraints(
                        ['c' => 7, 'b' => null, 'a' => null],
                        ['c' => ['around' => ['b']], 'a' => ['within' => ['b']]], [], 'within', 'around', true),
                    null === $order($ids, $cycle, [], false),
                    null === $order($free, $cycle),
                    null === $order($conflict, $edges),
                    null === $order(['a' => 1, 'b' => 7], ['a' => ['before' => ['b']]]),
                    null === $order(['a' => '1'], []),
                    null === $order(['a' => 1.5], $edges),
                    null === $order(['a' => &$ids], []),
                    null === $order([1 => 4], $edges),
                    null === $order(['a', 'a'], $edges, [], false),
                    null === $order(['0', '1'], $edges, [], false),
                    null === $order($free, ['first' => ['before' => ['second' => 1]]]),
                    null === $order($free, $edges, ['third' => 'first']),
                    null === $order($free, $edges, ['third' => [&$ids]]),
                    null === $order($free, ['first' => ['before' => new ArrayIterator(['second'])]]),
                    null === $order($free, ['first' => new stdClass()]),
                    null === $order(null, $edges),
                    null === $order($free, false),
                    null === $order($free, $edges, null),
                    null === $order($free, $edges, [], 'yes'),
                    null === symfony_rust_order_constraints($free, $edges, [], false, 'after', true),
                    null === symfony_rust_order_constraints($free, $edges, [], 'same', 'same', true),
                ];
                $found = $order($free, $edges);
                $found['first'] = -1;
                $state[] = $positive === $order($free, $edges) && null === $free['first'];
                $state[] = ['first' => 0, 'second' => 0, 'third' => 0] === $order(array_fill_keys($ids, 0), []);
            }
            echo json_encode([$loaded, $available, $state]);
        """
        loaded, available, outcomes = json.loads(subprocess.check_output(
            [*php, "-r", probe], cwd=root, env=env, text=True,
        ))
        if loaded is not preload or available is not native or outcomes != ([True] * 32 if native else []):
            raise RuntimeError(f"Unexpected order constraint results: {loaded}, {available}, {outcomes}")
        override = r"""
            namespace Symfony\Component\DependencyInjection\Compiler;
            require 'vendor/autoload.php';
            $edges = ['a' => ['after' => ['b']]];
            $fixed = ['a' => 1, 'b' => 2];
            if ('early' !== $argv[1]) {
                BeforeAfterSorter::sortWithPriorities('free' === $argv[1] ? ['a' => null, 'b' => -2] : $fixed, $edges);
            }
            if ($argv[1]) {
                function array_fill_keys($keys, $value) {
                    $GLOBALS['calls'][] = ['fill', $keys];

                    return \array_fill_keys($keys, $value);
                }
                function usort(&$keys, $compare) {
                    $GLOBALS['calls'][] = ['sort', $keys];

                    return \usort($keys, $compare);
                }
                function max($left, $right) {
                    $GLOBALS['calls'][] = ['max', $right];

                    return -4;
                }
            }
            if ('early' === $argv[1]) {
                $result = BeforeAfterSorter::sortWithPriorities($fixed, $edges);
            } else {
                $result = BeforeAfterSorter::sortWithPriorities(['a' => null, 'b' => -2], $edges);
            }
            echo json_encode([$result, $GLOBALS['calls'] ?? []]);
        """
        for phase, expected in (
            ("early", [{"b": 2, "a": 1}, [["sort", ["a", "b"]], ["fill", ["b", "a"]],
                                         ["sort", ["b", "a"]], ["fill", ["b", "a"]]]]),
            ("fixed", [{"b": -2, "a": -4}, [["max", 0]]]),
            ("free", [{"b": -2, "a": -2}, []]),
        ):
            result = subprocess.check_output([*php, "-r", override, phase], cwd=root, env=env, text=True)
            if json.loads(result) != expected:
                raise RuntimeError(f"Unexpected {phase} constraint override: {result!r}")
        probe = r"""
            use Symfony\Component\DependencyInjection\Dumper\PhpDumper;

            $loaded = class_exists(PhpDumper::class, false);
            require 'vendor/autoload.php';
            $available = function_exists('symfony_rust_dumper_method') && function_exists('symfony_rust_dumper_variable');
            $state = [];
            if ($available) {
                $value = false;
                $used = ['getpageservice' => &$value, 'getpage2service' => true, 'getpage3service' => null];
                $word = 'aa';
                $state = [
                    'getPage3Service' === symfony_rust_dumper_method('Shop\Page', $used),
                    'getFoo_BarService' === symfony_rust_dumper_method('foo.bar', []),
                    'getFooBarService' === symfony_rust_dumper_method('foo_bar', []),
                    'getFooBarService' === symfony_rust_dumper_method("foo\tbar", []),
                    'getFoobarService' === symfony_rust_dumper_method('foo-bar', []),
                    'getA_B_Service' === symfony_rust_dumper_method('A\\B\\', []),
                    "getA\xff\x7fService" === symfony_rust_dumper_method("a\xff\0\x7f", []),
                    'get2Service' === symfony_rust_dumper_method('', ['getservice' => true]),
                    'getService' === symfony_rust_dumper_method('!', []),
                    null === symfony_rust_dumper_method(42, []),
                    null === symfony_rust_dumper_method('x', null),
                    null === symfony_rust_dumper_method(new stdClass(), []),
                    'a' === symfony_rust_dumper_variable(0, []),
                    'aa' === symfony_rust_dumper_variable(26, []),
                    'z_' === symfony_rust_dumper_variable(987, []),
                    'aaa' === symfony_rust_dumper_variable(988, []),
                    ['ca', 29] === symfony_rust_dumper_variable(25, ['z', &$word, 'ba']),
                    ['uhis', 685173] === symfony_rust_dumper_variable(685171, ['this']),
                    'a' === symfony_rust_dumper_variable(0, [true, 0, null, new stdClass()]),
                    null === symfony_rust_dumper_variable(-1, []),
                    null === symfony_rust_dumper_variable(PHP_INT_MAX, []),
                    null === symfony_rust_dumper_variable('0', []),
                    null === symfony_rust_dumper_variable(0, [1 => 'a']),
                    null === symfony_rust_dumper_variable(0, 'a'),
                ];
                $value = null;
                $state[] = 'getPageService' === symfony_rust_dumper_method('Page', $used);
                preg_match('/./u', "\xff");
                $state[] = null === symfony_rust_dumper_method('Page', $used) && PREG_BAD_UTF8_ERROR === preg_last_error();
            }
            echo json_encode([$loaded, $available, $state]);
        """
        loaded, available, outcomes = json.loads(subprocess.check_output(
            [*php, "-r", probe], cwd=root, env=env, text=True,
        ))
        if loaded is not preload or available is not native or outcomes != ([True] * 26 if native else []):
            raise RuntimeError(f"Unexpected dumper names: {loaded}, {available}, {outcomes}")
        override = r"""
            namespace Symfony\Component\DependencyInjection\Dumper;
            use Symfony\Component\DependencyInjection\Container;
            use Symfony\Component\DependencyInjection\ContainerBuilder;

            require 'vendor/autoload.php';
            $builder = new ContainerBuilder();
            $builder->compile();
            $dumper = new PhpDumper($builder);
            (new \ReflectionMethod($dumper, 'initializeMethodNamesMap'))->invoke($dumper, Container::class);
            $method = new \ReflectionMethod($dumper, 'generateMethodName');
            if ('early' !== $argv[1]) {
                $method->invoke($dumper, 'short' === $argv[1] ? 'A\Label' : 'label');
            }
            if ($argv[1]) {
                function substr(...$args) {
                    return 'Cart'.\substr(...$args);
                }
                function preg_replace(...$args) {
                    return 'App'.\preg_replace(...$args);
                }
            }
            echo $method->invoke($dumper, 'B\Page');
        """
        for phase, expected in (("early", "getAppCartPageService"), ("plain", "getCartPageService"),
                                ("short", "getPageService")):
            result = subprocess.check_output([*php, "-r", override, phase], cwd=root, env=env, text=True)
            if result != expected:
                raise RuntimeError(f"Unexpected {phase} dumper override: {result!r}")
        for phase in ("ordinary", "early", "empty", "late"):
            subprocess.run([*php, "rust/integration/di-inherited-methods.php", "rust" if native else "php", phase],
                           cwd=root, env=env, check=True)
        for phase in ("ordinary", "early", "empty", "deprecated", "late", "sort"):
            subprocess.run([*php, "rust/integration/di-container-maps.php", "rust" if native else "php", phase],
                           cwd=root, env=env, check=True)
        for phase in ("ordinary", "early", "empty", "hidden", "late", "plain"):
            subprocess.run([*php, "rust/integration/di-factory-maps.php", "rust" if native else "php", phase],
                           cwd=root, env=env, check=True)
        for phase in ("ordinary", "early", "empty", "hidden", "late", "external"):
            subprocess.run([*php, "rust/integration/di-service-ids.php", "rust" if native else "php", phase],
                           cwd=root, env=env, check=True)
        for phase in ("ordinary", "early", "empty", "setup", "late", "nested"):
            subprocess.run([*php, "rust/integration/di-trivial-instance.php", "rust" if native else "php", phase],
                           cwd=root, env=env, check=True)
        for phase in ("ordinary", "early", "dynamic", "bare", "invalid", "late"):
            subprocess.run([*php, "rust/integration/di-literal-class.php", "rust" if native else "php", phase],
                           cwd=root, env=env, check=True)
        for phase in ("ordinary", "early", "unique", "late"):
            subprocess.run([*php, "rust/integration/di-inline-graph.php", "rust" if native else "php", phase],
                           cwd=root, env=env, check=True)
        subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                        "-d", "opcache.jit=tracing", "rust/integration/di-inline-variables.php",
                        "rust" if native else "php"], cwd=root, env=env, check=True)
        subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                        "-d", "opcache.jit=tracing", "rust/integration/di-service-calls.php",
                        "rust" if native else "php"], cwd=root, env=env, check=True)
        subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                        "-d", "opcache.jit=tracing", "rust/integration/di-constructor-arguments.php",
                        "rust" if native else "php"], cwd=root, env=env, check=True)
        subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                        "-d", "opcache.jit=tracing", "rust/integration/di-argument-emission.php",
                        "rust" if native else "php"], cwd=root, env=env, check=True)
        subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                        "-d", "opcache.jit=tracing", "rust/integration/di-instance-expressions.php",
                        "rust" if native else "php"], cwd=root, env=env, check=True)
        subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                        "-d", "opcache.jit=tracing", "rust/integration/di-service-setup.php",
                        "rust" if native else "php"], cwd=root, env=env, check=True)
        subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                        "-d", "opcache.jit=tracing", "rust/integration/di-service-conditionals.php",
                        "rust" if native else "php"], cwd=root, env=env, check=True)
        subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                        "-d", "opcache.jit=tracing", "rust/integration/di-object-factories.php",
                        "rust" if native else "php"], cwd=root, env=env, check=True)
        subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                        "-d", "opcache.jit=tracing", "rust/integration/di-circular-services.php",
                        "rust" if native else "php"], cwd=root, env=env, check=True)
        subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                        "-d", "opcache.jit=tracing", "rust/integration/di-method-bindings.php",
                        "rust" if native else "php"], cwd=root, env=env, check=True)
        subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                        "-d", "opcache.jit=tracing", "rust/integration/di-service-blocks.php",
                        "rust" if native else "php"], cwd=root, env=env, check=True)
        subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                        "-d", "opcache.jit=tracing", "rust/integration/di-service-accessors.php",
                        "rust" if native else "php"], cwd=root, env=env, check=True)
        subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                        "-d", "opcache.jit=tracing", "rust/integration/di-unshared-factories.php",
                        "rust" if native else "php"], cwd=root, env=env, check=True)
        subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                        "-d", "opcache.jit=tracing", "rust/integration/di-proxy-factories.php",
                        "rust" if native else "php"], cwd=root, env=env, check=True)
        subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                        "-d", "opcache.jit=tracing", "rust/integration/di-service-headers.php",
                        "rust" if native else "php"], cwd=root, env=env, check=True)
        subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                        "-d", "opcache.jit=tracing", "rust/integration/di-factory-tables.php",
                        "rust" if native else "php"], cwd=root, env=env, check=True)
        subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                        "-d", "opcache.jit=tracing", "rust/integration/di-preload-classes.php",
                        "rust" if native else "php"], cwd=root, env=env, check=True)
        subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                        "-d", "opcache.jit=tracing", "rust/integration/di-service-includes.php",
                        "rust" if native else "php"], cwd=root, env=env, check=True)
        subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                        "-d", "opcache.jit=tracing", "rust/integration/di-proxy-candidates.php",
                        "rust" if native else "php"], cwd=root, env=env, check=True)
        subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                        "-d", "opcache.jit=tracing", "rust/integration/di-instance-sharing.php",
                        "rust" if native else "php"], cwd=root, env=env, check=True)
        for phase in ("plain", "early", "late"):
            subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                            "-d", "opcache.jit=tracing", "rust/integration/di-reference-cycles.php",
                            "rust" if native else "php", phase], cwd=root, env=env, check=True)
        subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                        "-d", "opcache.jit=tracing", "rust/integration/di-graph-connections.php",
                        "rust" if native else "php"], cwd=root, env=env, check=True)
        subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                        "-d", "opcache.jit=tracing", "rust/integration/di-graph-aliases.php",
                        "rust" if native else "php"], cwd=root, env=env, check=True)
        subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                        "-d", "opcache.jit=tracing", "rust/integration/di-graph-cleanup.php",
                        "rust" if native else "php"], cwd=root, env=env, check=True)
        subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                        "-d", "opcache.jit=tracing", "rust/integration/di-tagged-references.php",
                        "rust" if native else "php"], cwd=root, env=env, check=True)
        subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                        "-d", "opcache.jit=tracing", "rust/integration/di-builder-final-state.php",
                        "rust" if native else "php"], cwd=root, env=env, check=True)
        subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                        "-d", "opcache.jit=tracing", "rust/integration/di-compile-finalization.php",
                        "rust" if native else "php"], cwd=root, env=env, check=True)
        subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                        "-d", "opcache.jit=tracing", "rust/integration/di-tracked-definitions.php",
                        "rust" if native else "php"], cwd=root, env=env, check=True)
        subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                        "-d", "opcache.jit=tracing", "rust/integration/di-definition-imports.php",
                        "rust" if native else "php"], cwd=root, env=env, check=True)
        subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                        "-d", "opcache.jit=tracing", "rust/integration/di-alias-imports.php",
                        "rust" if native else "php"], cwd=root, env=env, check=True)
        subprocess.run([*php, "-d", "disable_functions=is_string", "rust/integration/di-alias-imports.php",
                        "rust" if native else "php"], cwd=root, env=env, check=True)
        subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                        "-d", "opcache.jit=tracing", "rust/integration/di-bulk-definitions.php",
                        "rust" if native else "php"], cwd=root, env=env, check=True)
        subprocess.run([*php, "-d", "disable_functions=strcspn", "rust/integration/di-bulk-definitions.php",
                        "rust" if native else "php"], cwd=root, env=env, check=True)
        subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                        "-d", "opcache.jit=tracing", "rust/integration/di-listed-service-ids.php",
                        "rust" if native else "php"], cwd=root, env=env, check=True)
        for binding in ("early", "late"):
            subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                            "-d", "opcache.jit=tracing", "rust/integration/di-listed-service-ids.php",
                            "rust" if native else "php", binding], cwd=root, env=env, check=True)
        subprocess.run([*php, "-d", "disable_functions=strval", "rust/integration/di-listed-service-ids.php",
                        "rust" if native else "php"], cwd=root, env=env, check=True)
        for binding in ([], ["early"], ["empty"], ["late"]):
            subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                            "-d", "opcache.jit=tracing", "rust/integration/di-decorator-transfer.php",
                            "rust" if native else "php", *binding], cwd=root, env=env, check=True)
        for binding in ([], ["early"], ["empty"], ["plain"], ["error"]):
            subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                            "-d", "opcache.jit=tracing", "rust/integration/di-behavior-tags.php",
                            "rust" if native else "php", *binding], cwd=root, env=env, check=True)
        for binding in ([], ["early"], ["empty"], ["plain"], ["both"]):
            subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                            "-d", "opcache.jit=tracing", "rust/integration/di-resettable-pass.php",
                            "rust" if native else "php", *binding], cwd=root, env=env, check=True)
        for binding in ([], ["early"], ["empty"], ["list"], ["late"]):
            subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                            "-d", "opcache.jit=tracing", "rust/integration/di-service-tag-names.php",
                            "rust" if native else "php", *binding], cwd=root, env=env, check=True)
        subprocess.run([*php, "-d", "disable_functions=array_diff", "rust/integration/di-service-tag-names.php",
                        "rust" if native else "php"], cwd=root, env=env, check=True)
        if not preload:
            # An application can load a different implementation from a file with the same basename.
            with tempfile.TemporaryDirectory(prefix="sf-reference-") as tmp:
                reference = Path(tmp) / "Reference.php"
                original = (root / "src/Symfony/Component/DependencyInjection/Reference.php").read_text()
                reference.write_text(original.replace("    ) {\n    }", "    ) {\n        $GLOBALS['calls'][] = $id;\n    }", 1))
                probe = r"""
                    use Symfony\Component\DependencyInjection\Compiler\PriorityTaggedServiceTrait;
                    use Symfony\Component\DependencyInjection\ContainerBuilder;
                    require 'vendor/autoload.php';
                    require $argv[1];
                    $resolver = new class {
                        use PriorityTaggedServiceTrait { findAndSortTaggedServices as public resolve; }
                    };
                    $builder = new ContainerBuilder();
                    $builder->register('a')->addTag('role');
                    $builder->register('b')->addTag('role', ['priority' => 5]);
                    $GLOBALS['calls'] = [];
                    $resolver->resolve('role', $builder);
                    $resolver->resolve('role', $builder);
                    echo json_encode($GLOBALS['calls']);
                """
                calls = subprocess.check_output([*php, "-r", probe, str(reference)], cwd=root, env=env, text=True)
                if json.loads(calls) != ["b", "a", "b", "a"]:
                    raise RuntimeError("Tagged references bypassed an application constructor")
        for phase in ("plain", "early", "late"):
            subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                            "-d", "opcache.jit=tracing", "rust/integration/di-reference-analysis.php",
                            "rust" if native else "php", phase], cwd=root, env=env, check=True)
        for phase in ("plain", "early", "late"):
            subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                            "-d", "opcache.jit=tracing", "rust/integration/di-unused-definitions.php",
                            "rust" if native else "php", phase], cwd=root, env=env, check=True)
        for phase in ("plain", "early", "late"):
            subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                            "-d", "opcache.jit=tracing", "rust/integration/di-alias-replacement.php",
                            "rust" if native else "php", phase], cwd=root, env=env, check=True)
        for phase in ("plain", "early", "late"):
            subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                            "-d", "opcache.jit=tracing", "rust/integration/di-required-references.php",
                            "rust" if native else "php", phase], cwd=root, env=env, check=True)
        for phase in ("plain", "early", "late"):
            subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                            "-d", "opcache.jit=tracing", "rust/integration/di-inline-services.php",
                            "rust" if native else "php", phase], cwd=root, env=env, check=True)
        for phase in ("constructor", "method", "callback"):
            subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                            "-d", "opcache.jit=tracing", "rust/integration/di-service-subscribers.php",
                            "rust" if native else "php", phase], cwd=root, env=env, check=True)
        for phase in ("plain", "early", "late"):
            subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                            "-d", "opcache.jit=tracing", "rust/integration/di-subscriber-registration.php",
                            "rust" if native else "php", phase], cwd=root, env=env, check=True)
        for phase in ("chain", "proxy", "callback"):
            subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                            "-d", "opcache.jit=tracing", "rust/integration/di-hot-path.php",
                            "rust" if native else "php", phase], cwd=root, env=env, check=True)
        for phase in ("plain", "early", "late"):
            subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                            "-d", "opcache.jit=tracing", "rust/integration/di-no-preload.php",
                            "rust" if native else "php", phase], cwd=root, env=env, check=True)
        for phase in ("plain", "nested", "mutation"):
            subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                            "-d", "opcache.jit=tracing", "rust/integration/di-tagged-iterators.php",
                            "rust" if native else "php", phase], cwd=root, env=env, check=True)
        for phase in ("priority", "fallback", "override"):
            subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                            "-d", "opcache.jit=tracing", "rust/integration/di-tagged-class-maps.php",
                            "rust" if native else "php", phase], cwd=root, env=env, check=True)
        for phase in ("roots", "scalars", "resume"):
            subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                            "-d", "opcache.jit=tracing", "rust/integration/di-parameter-resolution.php",
                            "rust" if native else "php", phase], cwd=root, env=env, check=True)
        for phase in ("roots", "override"):
            subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                            "-d", "opcache.jit=tracing", "rust/integration/di-lazy-proxy.php",
                            "rust" if native else "php", phase], cwd=root, env=env, check=True)
        for phase in ("roots", "override"):
            subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                            "-d", "opcache.jit=tracing", "rust/integration/di-removal-passes.php",
                            "rust" if native else "php", phase], cwd=root, env=env, check=True)
        for phase in ("roots", "override"):
            subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                            "-d", "opcache.jit=tracing", "rust/integration/di-missing-dependencies.php",
                            "rust" if native else "php", phase], cwd=root, env=env, check=True)
        for phase in ("roots", "override", "late"):
            subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                            "-d", "opcache.jit=tracing", "rust/integration/di-processor-types.php",
                            "rust" if native else "php", phase], cwd=root, env=env, check=True)
        for phase in ("roots", "override", "late"):
            subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                            "-d", "opcache.jit=tracing", "rust/integration/di-placeholder-values.php",
                            "rust" if native else "php", phase], cwd=root, env=env, check=True)
        for phase in ("roots", "override", "late"):
            subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                            "-d", "opcache.jit=tracing", "rust/integration/di-decorator-stacks.php",
                            "rust" if native else "php", phase], cwd=root, env=env, check=True)
        for phase in ("roots", "override", "late"):
            subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                            "-d", "opcache.jit=tracing", "rust/integration/di-autowire-inline.php",
                            "rust" if native else "php", phase], cwd=root, env=env, check=True)
        for phase in ("roots", "override", "late"):
            subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                            "-d", "opcache.jit=tracing", "rust/integration/di-decorator-attributes.php",
                            "rust" if native else "php", phase], cwd=root, env=env, check=True)
        for phase in ("roots", "override", "late"):
            subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                            "-d", "opcache.jit=tracing", "rust/integration/di-tag-decorators.php",
                            "rust" if native else "php", phase], cwd=root, env=env, check=True)
        for phase in ("roots", "override", "late"):
            subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                            "-d", "opcache.jit=tracing", "rust/integration/di-callable-services.php",
                            "rust" if native else "php", phase], cwd=root, env=env, check=True)
        for phase in ("roots", "limits", "lifetime"):
            subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                            "-d", "opcache.jit=tracing", "rust/integration/di-factory-builder-cycles.php",
                            "rust" if native else "php", phase], cwd=root, env=env, check=True)
        for phase in ("roots", "binding", "late", "lifetime"):
            subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                            "-d", "opcache.jit=tracing", "rust/integration/di-auto-aliases.php",
                            "rust" if native else "php", phase], cwd=root, env=env, check=True)
        for phase in ("roots", "live", "lifetime"):
            subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                            "-d", "opcache.jit=tracing", "rust/integration/di-private-references.php",
                            "rust" if native else "php", phase], cwd=root, env=env, check=True)
        for phase in ("roots", "live", "lifetime"):
            subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                            "-d", "opcache.jit=tracing", "rust/integration/di-constructor-keys.php",
                            "rust" if native else "php", phase], cwd=root, env=env, check=True)
        for phase in ("early", "text", "late"):
            subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                            "-d", "opcache.jit=tracing", "rust/integration/di-constructor-binding.php",
                            "rust" if native else "php", phase], cwd=root, env=env, check=True)
        for phase in ("roots", "live", "lifetime"):
            subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                            "-d", "opcache.jit=tracing", "rust/integration/di-parameter-exports.php",
                            "rust" if native else "php", phase], cwd=root, env=env, check=True)
        for phase in ("roots", "live", "lifetime"):
            subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                            "-d", "opcache.jit=tracing", "rust/integration/di-parameter-defaults.php",
                            "rust" if native else "php", phase], cwd=root, env=env, check=True)
        for phase in ("roots", "live", "lifetime"):
            subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                            "-d", "opcache.jit=tracing", "rust/integration/di-parameter-metadata.php",
                            "rust" if native else "php", phase], cwd=root, env=env, check=True)
        if not preload:
            subprocess.run([*php, "-d", "opcache.enable_cli=0", "rust/integration/di-container-header-binding.php",
                            "rust" if native else "php"], cwd=root, env=env, check=True)
            subprocess.run([*php, "-d", "opcache.enable_cli=0", "rust/integration/di-expression-dumps-binding.php",
                            "rust" if native else "php"], cwd=root, env=env, check=True)
            for phase in ("early", "late"):
                subprocess.run([*php, "-d", "opcache.enable_cli=0", "rust/integration/di-inline-receivers-binding.php",
                                "rust" if native else "php", phase], cwd=root, env=env, check=True)
        for phase in ("roots", "live", "lifetime"):
            subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                            "-d", "opcache.jit=tracing", "rust/integration/di-container-header.php",
                            "rust" if native else "php", phase], cwd=root, env=env, check=True)
        for phase in ("roots", "live", "lifetime"):
            subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                            "-d", "opcache.jit=tracing", "rust/integration/di-expression-dumps.php",
                            "rust" if native else "php", phase], cwd=root, env=env, check=True)
        for phase in ("roots", "live", "lifetime"):
            subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                            "-d", "opcache.jit=tracing", "rust/integration/di-inline-receivers.php",
                            "rust" if native else "php", phase], cwd=root, env=env, check=True)
        for phase in ("roots", "live", "lifetime"):
            subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                            "-d", "opcache.jit=tracing", "rust/integration/di-parameter-dumps.php",
                            "rust" if native else "php", phase], cwd=root, env=env, check=True)
        for phase in ("roots", "live", "lifetime"):
            subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                            "-d", "opcache.jit=tracing", "rust/integration/di-class-map-dumps.php",
                            "rust" if native else "php", phase], cwd=root, env=env, check=True)
        for phase in ("roots", "live", "lifetime"):
            subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                            "-d", "opcache.jit=tracing", "rust/integration/di-env-closure-dumps.php",
                            "rust" if native else "php", phase], cwd=root, env=env, check=True)
        for phase in ("roots", "live", "lifetime"):
            subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                            "-d", "opcache.jit=tracing", "rust/integration/di-closure-dumps.php",
                            "rust" if native else "php", phase], cwd=root, env=env, check=True)
        for phase in ("roots", "live", "lifetime"):
            subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                            "-d", "opcache.jit=tracing", "rust/integration/di-deferred-dumps.php",
                            "rust" if native else "php", phase], cwd=root, env=env, check=True)
        for phase in ("roots", "live", "lifetime"):
            subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                            "-d", "opcache.jit=tracing", "rust/integration/di-locator-dumps.php",
                            "rust" if native else "php", phase], cwd=root, env=env, check=True)
        for phase in ("roots", "live", "lifetime"):
            subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                            "-d", "opcache.jit=tracing", "rust/integration/di-expression-factories.php",
                            "rust" if native else "php", phase], cwd=root, env=env, check=True)
        for phase in ("roots", "live", "lifetime"):
            subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                            "-d", "opcache.jit=tracing", "rust/integration/di-runtime-locators.php",
                            "rust" if native else "php", phase], cwd=root, env=env, check=True)
        for phase in ("roots", "live", "lifetime"):
            subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                            "-d", "opcache.jit=tracing", "rust/integration/di-runtime-receivers.php",
                            "rust" if native else "php", phase], cwd=root, env=env, check=True)
        for phase in ("early", "text", "late"):
            subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                            "-d", "opcache.jit=tracing", "rust/integration/di-receiver-binding.php",
                            "rust" if native else "php", phase], cwd=root, env=env, check=True)
        for phase in ("roots", "live", "lifetime"):
            subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                            "-d", "opcache.jit=tracing", "rust/integration/di-runtime-withers.php",
                            "rust" if native else "php", phase], cwd=root, env=env, check=True)
        for phase in ("early", "text", "late"):
            subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                            "-d", "opcache.jit=tracing", "rust/integration/di-runtime-setter-binding.php",
                            "rust" if native else "php", phase], cwd=root, env=env, check=True)
        for phase in ("roots", "live", "lifetime"):
            subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                            "-d", "opcache.jit=tracing", "rust/integration/di-runtime-resolution.php",
                            "rust" if native else "php", phase], cwd=root, env=env, check=True)
        for phase in ("early", "late"):
            subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                            "-d", "opcache.jit=tracing", "rust/integration/di-runtime-binding.php",
                            "rust" if native else "php", phase], cwd=root, env=env, check=True)
        for phase in ("roots", "live", "lifetime"):
            subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                            "-d", "opcache.jit=tracing", "rust/integration/di-extension-overrides.php",
                            "rust" if native else "php", phase], cwd=root, env=env, check=True)
        for phase in ("roots", "live", "lifetime"):
            subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                            "-d", "opcache.jit=tracing", "rust/integration/di-extension-merge.php",
                            "rust" if native else "php", phase], cwd=root, env=env, check=True)
        for phase in ("roots", "live", "lifetime", "override"):
            flags = ["-d", "disable_functions=in_array"] if phase == "override" else []
            subprocess.run([*php, *flags, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                            "-d", "opcache.jit=tracing", "rust/integration/di-extension-passes.php",
                            "rust" if native else "php", phase], cwd=root, env=env, check=True)
        for phase in ("roots", "live", "lifetime"):
            subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                            "-d", "opcache.jit=tracing", "rust/integration/di-definition-errors.php",
                            "rust" if native else "php", phase], cwd=root, env=env, check=True)
        for phase in ("roots", "members", "override"):
            subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                            "-d", "opcache.jit=tracing", "rust/integration/di-required-members.php",
                            "rust" if native else "php", phase], cwd=root, env=env, check=True)
        for phase in ("plain", "early", "late"):
            subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                            "-d", "opcache.jit=tracing", "rust/integration/di-service-classes.php",
                            "rust" if native else "php", phase], cwd=root, env=env, check=True)
        subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                        "-d", "opcache.jit=tracing", "rust/integration/di-instance-statements.php",
                        "rust" if native else "php"], cwd=root, env=env, check=True)
        for phase in ("plain", "early", "late"):
            subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                            "-d", "opcache.jit=tracing", "rust/integration/di-instance-bindings.php",
                            "rust" if native else "php", phase], cwd=root, env=env, check=True)
        subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                        "-d", "opcache.jit=tracing", "rust/integration/di-relative-paths.php",
                        "rust" if native else "php"], cwd=root, env=env, check=True)
        subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                        "-d", "opcache.jit=tracing", "rust/integration/di-simple-roots.php",
                        "rust" if native else "php"], cwd=root, env=env, check=True)
        subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                        "-d", "opcache.jit=tracing", "rust/integration/di-function-calls.php",
                        "rust" if native else "php"], cwd=root, env=env, check=True)
        subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                        "-d", "opcache.jit=tracing", "rust/integration/di-special-factories.php",
                        "rust" if native else "php"], cwd=root, env=env, check=True)
        subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                        "-d", "opcache.jit=tracing", "rust/integration/di-dynamic-factories.php",
                        "rust" if native else "php"], cwd=root, env=env, check=True)
        subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                        "-d", "opcache.jit=tracing", "rust/integration/di-reference-roots.php",
                        "rust" if native else "php"], cwd=root, env=env, check=True)
        subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                        "-d", "opcache.jit=tracing", "rust/integration/di-dumper-text.php",
                        "rust" if native else "php"], cwd=root, env=env, check=True)
        for phase in ("early", "export", "late"):
            subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                            "-d", "opcache.jit=tracing", "rust/integration/di-dumper-text-hooks.php",
                            "rust" if native else "php", phase], cwd=root, env=env, check=True)
        subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "disable_functions=sprintf",
                        "rust/integration/di-service-format.php", "rust" if native else "php"],
                       cwd=root, env=env, check=True)
    if containers:
        check_compiled_containers(php, root, containers)
        check_compiled_factories(php, root, containers)
        check_argument_controllers(php, root, containers, "di-named-arguments.php")
        check_argument_controllers(php, root, containers, "di-service-bindings.php")
        check_argument_controllers(php, root, containers, "di-subscriber-controller.php")
        check_argument_controllers(php, root, containers, "di-locator-tags.php")
        check_argument_controllers(php, root, containers, "di-decorator-order.php")
        check_argument_controllers(php, root, containers, "di-tagged-services.php")
        check_argument_controllers(php, root, containers, "di-tagged-order.php")
        check_argument_controllers(php, root, containers, "di-order-constraints.php")
        check_dumper_controllers(php, root, containers)
        check_dumper_controllers(php, root, containers, "di-alias-controller.php")
        check_dumper_controllers(php, root, containers, "di-factory-controller-maps.php")
        check_dumper_controllers(php, root, containers, "di-service-ids-controller.php")
        check_dumper_controllers(php, root, containers, "di-trivial-instance-controller.php")
        check_dumper_controllers(php, root, containers, "di-literal-class-controller.php")
        check_dumper_controllers(php, root, containers, "di-inline-graph-controller.php")
        check_dumper_controllers(php, root, containers, "di-inline-variables-controller.php")
        check_dumper_controllers(php, root, containers, "di-service-calls-controller.php")
        check_dumper_controllers(php, root, containers, "di-constructor-arguments-controller.php")
        check_dumper_controllers(php, root, containers, "di-instance-expressions-controller.php")
        check_dumper_controllers(php, root, containers, "di-service-setup-controller.php")
        check_dumper_controllers(php, root, containers, "di-service-conditionals-controller.php")
        check_dumper_controllers(php, root, containers, "di-object-factories-controller.php")
        check_dumper_controllers(php, root, containers, "di-circular-services-controller.php")
        check_dumper_controllers(php, root, containers, "di-service-blocks-controller.php")
        check_dumper_controllers(php, root, containers, "di-service-accessors-controller.php")
        check_dumper_controllers(php, root, containers, "di-unshared-factories-controller.php")
        check_dumper_controllers(php, root, containers, "di-proxy-factories-controller.php")
    if not kernel:
        return
    subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                    "-d", "opcache.jit=tracing", "rust/integration/container-availability.php"],
                   cwd=root, env=env, check=True)
    subprocess.run([*php, "-d", "opcache.enable_cli=1", "-d", "opcache.jit_buffer_size=64M",
                    "-d", "opcache.jit=tracing", "rust/integration/container-service.php"],
                   cwd=root, env=env, check=True)
    for hook in ("contains", "filter"):
        for timing in ("early", "integer", "late"):
            subprocess.run([*php, "rust/integration/kernel-argument-hooks.php", hook, timing],
                           cwd=root, env=env, check=True)
    if native:
        probe = r"""
            require 'vendor/autoload.php';
            use Symfony\Component\HttpFoundation\Request;
            use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;
            $request = new Request(attributes: ['id' => '07', 'tags' => ['a', 'b']]);
            $id = new ArgumentMetadata('id', 'int', false, false, null);
            $tags = new ArgumentMetadata('tags', 'string', true, false, null);
            $arg = new ArgumentMetadata('request', Request::class, false, false, null);
            echo json_encode([
                symfony_rust_argument_attribute($request, $id, 1),
                symfony_rust_variadic_attribute($request, $tags),
                symfony_rust_request_argument($request, $arg) === [$request],
            ]);
        """
        state = json.loads(subprocess.check_output([*php, "-r", probe], cwd=root, env=env, text=True))
        if state != [[7], ["a", "b"], True]:
            raise RuntimeError(f"Native controller argument resolution is inactive: {state!r}")
        probe = r"""
            require 'vendor/autoload.php';
            use Symfony\Component\HttpFoundation\Request;
            $request = new Request(attributes: ['_controller' => 'strlen']);
            $read = static fn () => symfony_rust_controller_attribute($request, '_check_controller_is_allowed');
            $before = $read();
            $request->attributes->set('_check_controller_is_allowed', true);
            echo json_encode([symfony_rust_controller_attribute($request, '_controller'), $before, $read()]);
        """
        state = json.loads(subprocess.check_output([*php, "-r", probe], cwd=root, env=env, text=True))
        if state != ["strlen", False, True]:
            raise RuntimeError(f"Native controller attribute lookup is inactive: {state!r}")
        probe = r"""
            require 'vendor/autoload.php';
            use Symfony\Component\HttpFoundation\Request;
            use Symfony\Component\HttpFoundation\Session\Session;
            use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
            use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;
            $request = new Request(attributes: ['item' => null]);
            $arg = new ArgumentMetadata('item', Session::class, false, false, null, true);
            $default = new ArgumentMetadata('limit', 'int', false, true, 0);
            $request->setSession($session = new Session(new MockArraySessionStorage()));
            $shadowed = symfony_rust_session_argument($request, $arg);
            $request->attributes->remove('item');
            echo json_encode([
                symfony_rust_default_argument($default),
                symfony_rust_default_argument($arg),
                $shadowed,
                symfony_rust_session_argument($request, $arg) === $session,
            ]);
        """
        state = json.loads(subprocess.check_output([*php, "-r", probe], cwd=root, env=env, text=True))
        if state != [[0], [None], False, True]:
            raise RuntimeError(f"Native default or session argument resolution is inactive: {state!r}")
        probe = r"""
            require 'vendor/autoload.php';
            use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;
            class_exists(ArgumentMetadata::class);
            $row = ['name', 'string', false, null, false, [], 'strlen'];
            $cache = ['::strlen@' => [$row]];
            $rows = symfony_rust_cached_parameters(strlen(...), $cache);
            $args = symfony_rust_argument_metadata($rows);
            $attributes = [];
            $byReference = $row;
            $byReference[5] = &$attributes;
            echo json_encode([
                $rows === [$row], $args[0]?->getName(), $args[0]?->getControllerName(),
                symfony_rust_cached_parameters(static fn (...$ids) => $ids, $cache),
                symfony_rust_argument_metadata([$row, $byReference]),
                symfony_rust_argument_metadata([&$row]),
                symfony_rust_argument_metadata([array_replace($row, [5 => [new stdClass()]])]),
                symfony_rust_argument_metadata([array_replace($row, [3 => new ReflectionParameter('strlen', 0)])]),
                symfony_rust_argument_metadata([1 => $row]),
            ]);
        """
        state = json.loads(subprocess.check_output([*php, "-r", probe], cwd=root, env=env, text=True))
        if state != [True, "name", "strlen", None, None, None, None, None, None]:
            raise RuntimeError(f"Native controller argument metadata is inactive: {state!r}")
        probe = r"""
            $x = 42;
            $values = [&$x, &$x];
            $signature = static fn ($head, ...$tail) => null;
            $mapped = symfony_rust_named_arguments($signature, $values);
            $x = 21;
            $y = 7;
            $single = [&$y];
            unset($y);
            $slice = symfony_rust_named_arguments(static fn (...$tail) => null, $single);
            echo json_encode([
                $mapped, null === ReflectionReference::fromArrayElement($slice['tail'], 0),
                symfony_rust_named_arguments(static fn ($n = 2, $id = 4) => null, [1 => null]),
                symfony_rust_named_arguments($signature, [0 => 'a', 8 => 'b', 'name' => 'c']),
                symfony_rust_named_arguments(static fn ($o = new stdClass()) => null, []),
                symfony_rust_named_arguments(new stdClass(), []),
            ]);
        """
        state = json.loads(subprocess.check_output([*php, "-r", probe], cwd=root, env=env, text=True))
        if state != [{"head": 42, "tail": [21]}, True, {"n": 2, "id": None},
                     {"head": "a", "tail": {"0": "b", "name": "c"}}, None, None]:
            raise RuntimeError(f"Native named controller arguments are inactive: {state!r}")
        probe = r"""
            require 'vendor/autoload.php';
            use Symfony\Component\HttpFoundation\Request;
            use Symfony\Component\HttpKernel\Controller\ArgumentResolver\RequestAttributeValueResolver;
            use Symfony\Component\HttpKernel\Controller\ArgumentResolver\RequestValueResolver;
            use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;
            $request = new Request(attributes: ['item' => '03']);
            $first = new RequestAttributeValueResolver();
            $second = new RequestValueResolver();
            $item = new ArgumentMetadata('item', 'int', false, false, null);
            $current = new ArgumentMetadata('current', Request::class, false, false, null);
            $rest = new ArgumentMetadata('rest', null, true, false, null);
            $first->resolve($request, $item);
            $plain = static fn ($value) => null;
            echo json_encode([
                [3, $request] === symfony_rust_resolve_attributes($request, [$item, $current], [$first, $second]),
                symfony_rust_resolve_attributes($request, [$item, $current], [$first]),
                symfony_rust_resolve_attributes($request, [$rest], [$first]),
                symfony_rust_resolve_attributes($request, [$item], [$second, $first]),
                symfony_rust_resolve_attributes($request, [$item], ['first' => $first]),
                symfony_rust_resolve_attributes($request, [&$item], [$first]),
                [['value', null, false, null, true, [], (new ReflectionFunction($plain))->name]]
                    === symfony_rust_cached_parameters($plain, []),
                symfony_rust_cached_parameters(static fn ($n = 1) => null, []),
                symfony_rust_cached_parameters(static fn (int $n) => null, []),
            ]);
        """
        state = json.loads(subprocess.check_output([*php, "-r", probe], cwd=root, env=env, text=True))
        if state != [True, [3], [], None, None, None, True, None, None]:
            raise RuntimeError(f"Native controller argument chain is inactive: {state!r}")
        probe = r"""
            require 'vendor/autoload.php';
            use Symfony\Component\HttpFoundation\JsonResponse;
            use Symfony\Component\HttpFoundation\Response;
            $json = new JsonResponse();
            $initial = symfony_rust_exception_status($json);
            $json->setStatusCode(409);
            $lazy = (new ReflectionClass(Response::class))->newLazyGhost(static function () {
                throw new LogicException('Unexpected initialization.');
            });
            $custom = new class extends JsonResponse {
                public function isRedirect(?string $location = null): bool {
                    throw new LogicException('Unexpected predicate call.');
                }
            };
            echo json_encode([
                $initial, symfony_rust_exception_status($json),
                symfony_rust_exception_status(new Response('', 201)),
                symfony_rust_exception_status(new Response('', 304)),
                symfony_rust_exception_status(new Response('', 500)),
                symfony_rust_exception_status($custom),
                symfony_rust_exception_status($lazy),
                symfony_rust_exception_status(new stdClass()),
            ]);
        """
        state = json.loads(subprocess.check_output([*php, "-r", probe], cwd=root, env=env, text=True))
        if state != [True, False, False, True, False, None, None, None]:
            raise RuntimeError(f"Native exception status selection is inactive: {state!r}")
        probe = r"""
            require 'vendor/autoload.php';
            use Symfony\Component\DependencyInjection\Container;
            $services = new class extends Container {
                public function __construct() {
                    parent::__construct();
                    $this->aliases['lookup'] = 'shared';
                    $this->methodMap['shared'] = 'neverCalled';
                }
            };
            $before = [$services->has('lookup'), $services->initialized('lookup')];
            $services->set('shared', new stdClass());
            echo json_encode([
                function_exists('symfony_rust_container_available'), ...$before,
                $services->initialized('lookup'), $services->initialized('service_container'),
            ]);
        """
        state = json.loads(subprocess.check_output([*php, "-r", probe], cwd=root, env=env, text=True))
        if state != [True, True, False, True, False]:
            raise RuntimeError(f"Native container availability is inactive: {state!r}")
        probe = r"""
            require 'vendor/autoload.php';
            use Symfony\Component\DependencyInjection\Container;
            $services = new Container();
            $services->set('shared', $value = new stdClass());
            echo json_encode([
                function_exists('symfony_rust_container_service'),
                $services->get('shared') === $value,
                $services->get('service_container') === $services,
                $services->get('missing', Container::NULL_ON_INVALID_REFERENCE),
            ]);
        """
        state = json.loads(subprocess.check_output([*php, "-r", probe], cwd=root, env=env, text=True))
        if state != [True, True, True, None]:
            raise RuntimeError(f"Native container service retrieval is inactive: {state!r}")
        probe = r"""
            require 'vendor/autoload.php';
            $container = new class extends Symfony\Component\DependencyInjection\Container {
                public function __construct() {
                    parent::__construct();
                    $this->methodMap['method'] = 'create';
                    $this->fileMap['file'] = 'service.php';
                }
                protected function create(): object {
                    return (object) ['path' => array_keys($this->loading)];
                }
                protected function load(string $file): mixed {
                    return (object) ['file' => $file, 'path' => array_keys($this->loading)];
                }
            };
            echo json_encode([
                function_exists('symfony_rust_container_creation'),
                $container->get('method'),
                $container->get('file'),
            ]);
        """
        state = json.loads(subprocess.check_output([*php, "-r", probe], cwd=root, env=env, text=True))
        if state != [True, {"path": ["method"]}, {"file": "service.php", "path": ["file"]}]:
            raise RuntimeError(f"Unexpected native container creation state: {state!r}")
        probe = r"""
            namespace Symfony\Component\DependencyInjection;
            use Symfony\Component\DependencyInjection\Exception\ServiceCircularReferenceException;

            require 'vendor/autoload.php';
            class_exists(ServiceCircularReferenceException::class);
            $container = new class extends Container {
                public function __construct() {
                    parent::__construct();
                    $this->loading = ['outer' => true, 3 => false];
                }
                public function useReference(array &$loading): void {
                    $this->loading = &$loading;
                }
            };
            $paths = [];
            for ($i = 0; $i < 3; ++$i) {
                if ($i === (int) $argv[1]) {
                    function array_keys(array $map): array { return ['override']; }
                    function array_merge(array ...$parts): array { return ['local', ...\array_merge(...$parts)]; }
                }
                if (2 === $i) {
                    $loading = ['outer' => true, 3 => false];
                    $container->useReference($loading);
                }
                try {
                    $container->get('3');
                } catch (ServiceCircularReferenceException $e) {
                    $paths[] = $e->getPath();
                }
            }
            echo json_encode([function_exists('symfony_rust_container_rollback'), $paths]);
        """
        for declaration, path in [("0", ["local", "override", "3"]), ("1", ["outer", 3, "3"])]:
            state = json.loads(subprocess.check_output([*php, "-r", probe, declaration], cwd=root, env=env, text=True))
            if state != [True, [path] * 3]:
                raise RuntimeError(f"Unexpected container cycle paths with declaration at {declaration}: {state!r}")
        probe = r"""
            require 'vendor/autoload.php';
            use Symfony\Contracts\Service\ShutdownInterface;

            $service = new class implements ShutdownInterface {
                public int $calls = 0;
                public function reset(bool $shutdown = false): void { ++$this->calls; }
            };
            $reflection = new ReflectionClass($service);
            $ghost = $reflection->newLazyGhost(static function () {
                throw new LogicException('Unexpected ghost initialization.');
            });
            echo json_encode([
                symfony_rust_container_reset($service, false, null),
                symfony_rust_container_reset($service, true, null),
                symfony_rust_container_reset($ghost, true, null),
                symfony_rust_container_reset($ghost, true, $ghost),
                $reflection->isUninitializedLazyObject($ghost),
                $service->calls,
            ]);
        """
        state = json.loads(subprocess.check_output([*php, "-r", probe], cwd=root, env=env, text=True))
        if state != [0, 1, -1, 1, True, 0]:
            raise RuntimeError(f"Unexpected reset selection or side effect: {state!r}")
        probe = r"""
            require 'vendor/autoload.php';
            use Symfony\Component\DependencyInjection\Argument\ServiceLocator;

            $locator = new ServiceLocator(static fn ($a, $b) => $a + $b, ['key' => [2, 3]]);
            echo json_encode([
                function_exists('symfony_rust_locator_service'),
                function_exists('symfony_rust_locator_types'),
                $locator->get('key'),
                $locator->getProvidedServices(),
                symfony_rust_locator_types(['entry' => [null]]),
            ]);
        """
        state = json.loads(subprocess.check_output([*php, "-r", probe], cwd=root, env=env, text=True))
        if state != [True, True, 5, {"key": "?"}, {"entry": "?"}]:
            raise RuntimeError(f"Unexpected generated locator result: {state!r}")
        probe = r"""
            require 'vendor/autoload.php';
            $service = new class {
                public int $calls = 0;
                public function reset(): void { ++$this->calls; }
            };
            $reflection = new ReflectionClass($service);
            $ghost = $reflection->newLazyGhost(static function () {
                throw new LogicException('Unexpected ghost initialization.');
            });
            $mode = 'flag';
            $rows = [['reset', false, 'flag'], ['close', false, 'only'], 'clear'];
            echo json_encode([
                symfony_rust_tagged_reset($service, $rows, false),
                symfony_rust_tagged_reset($service, $rows, true),
                symfony_rust_tagged_reset($service, ['clear', ['reset', false, &$mode]], true),
                symfony_rust_tagged_reset($service, [['missing', true, null]], false),
                symfony_rust_tagged_reset($ghost, $rows, true),
                $reflection->isUninitializedLazyObject($ghost),
                $service->calls,
            ]);
        """
        state = json.loads(subprocess.check_output([*php, "-r", probe], cwd=root, env=env, text=True))
        if state != [["reset", "clear"], [["reset", False, "flag"], "close", "clear"], False, False, [], True, 0]:
            raise RuntimeError(f"Unexpected tagged reset calls or side effect: {state!r}")
        probe = r"""
            require 'vendor/autoload.php';
            use Symfony\Component\DependencyInjection\ServiceLocator;
            $calls = 0;
            $locator = new ServiceLocator([
                'service' => static function () use (&$calls): int|string|null { return ++$calls; },
            ]);
            echo json_encode([
                symfony_rust_factory_begin(),
                symfony_rust_factory_types(),
                function_exists('symfony_rust_factory_message'),
                $locator->getProvidedServices(),
                $calls,
                $locator->get('service'),
                $locator->get('service'),
            ]);
        """
        state = json.loads(subprocess.check_output([*php, "-r", probe], cwd=root, env=env, text=True))
        if state != [None, None, True, {"service": "?string|int|null"}, 0, 1, 2]:
            raise RuntimeError(f"Unexpected service factory result: {state!r}")
        probe = r"""
            require 'vendor/autoload.php';
            use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
            $bag = new ParameterBag(['p' => 42]);
            $bag->resolveString('warm %p%');
            echo json_encode([
                function_exists('symfony_rust_parameter_failed'),
                symfony_rust_parameter_tokens('%p%'),
                symfony_rust_parameter_tokens('%p%%%/%p%'),
                symfony_rust_parameter_tokens('%%p%%'),
                $bag->resolveValue('%p%'),
                $bag->resolveValue('%p%%%/%p%'),
            ]);
        """
        state = json.loads(subprocess.check_output([*php, "-r", probe], cwd=root, env=env, text=True))
        if state != [True, "p", ["", "p", "%%/", "p", ""], False, 42, "42%%/42"]:
            raise RuntimeError(f"Unexpected compiler parameter resolution: {state!r}")
        probe = r"""
            require 'vendor/autoload.php';
            use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
            $bag = new ParameterBag();
            $cold = symfony_rust_parameter_escape('%%');
            $bag->escapeValue('%');
            $bag->unescapeValue('%%');
            echo json_encode([
                $cold,
                symfony_rust_parameter_escape('%p%'),
                symfony_rust_parameter_unescape('%%%'),
                symfony_rust_parameter_escape(['%']),
                $bag->unescapeValue(['%key%' => ['a%%', '%']]),
            ]);
        """
        state = json.loads(subprocess.check_output([*php, "-r", probe], cwd=root, env=env, text=True))
        if state != [None, "%%p%%", "%%", None, {"%key%": ["a%", "%"]}]:
            raise RuntimeError(f"Unexpected compiler parameter escaping: {state!r}")
        probe = r"""
            require 'vendor/autoload.php';
            use Symfony\Component\DependencyInjection\Definition;
            $definition = new Definition();
            $calls = [['x', [], false], ['y', [1], true], ['x', []]];
            echo json_encode([
                symfony_rust_definition_calls($definition, $calls, []),
                symfony_rust_definition_calls($definition, $calls, [['fromDestructor', []]]),
                symfony_rust_definition_has($calls, 'y'),
                symfony_rust_definition_has($calls, 'Y'),
                symfony_rust_definition_without($calls, 'x'),
                symfony_rust_definition_without($calls, 'missing'),
                $definition->setMethodCalls($calls)->removeMethodCall('y')->getMethodCalls(),
            ]);
        """
        state = json.loads(subprocess.check_output([*php, "-r", probe], cwd=root, env=env, text=True))
        if state != [
            [["x", []], ["y", [1], True], ["x", []]], None, True, False,
            {"1": ["y", [1], True]}, False, {"0": ["x", []], "2": ["x", []]},
        ]:
            raise RuntimeError(f"Unexpected definition method calls: {state!r}")
        probe = r"""
            require 'vendor/autoload.php';
            use Symfony\Component\DependencyInjection\{Definition, Reference};
            $definition = (new Definition())->setShared(false);
            $reference = new Reference('id');
            $definition->__serialize();
            $reference->__serialize();
            echo json_encode([
                symfony_rust_definition_export((array) $definition),
                symfony_rust_reference_export((array) $reference),
                symfony_rust_alias_export(["\0Alias\0public" => false, "id" => 'A']),
                symfony_rust_argument_export(["\0*\0value" => false, 'omit' => null, 'n' => 0]),
                symfony_rust_definition_export(null),
                $definition->__serialize(),
                $reference->__serialize(),
            ]);
        """
        state = json.loads(subprocess.check_output([*php, "-r", probe], cwd=root, env=env, text=True))
        definition = {"shared": False, "changes": {"shared": True}}
        if state != [definition, {"id": "id"}, {"id": "A"}, {"value": False, "n": 0}, None, definition, {"id": "id"}]:
            raise RuntimeError(f"Unexpected container field serialization: {state!r}")
        probe = r"""
            require 'vendor/autoload.php';
            use Symfony\Component\DependencyInjection\{Definition, ChildDefinition};
            $base = (new Definition('A', [null]))->setProperties(['x' => 'old']);
            $target = clone $base;
            $child = (new ChildDefinition('p'))->setArguments(['01' => 2, 'index_0' => 1])->setProperty('x', 'new');
            $ok = symfony_rust_definition_inherit($target, $child);
            $failed = clone $base;
            $missing = (new ChildDefinition('p'))->addArgument(2)->replaceArgument(5, 3);
            $retry = symfony_rust_definition_inherit($failed, $missing);
            echo json_encode([$ok, $target->getArguments(), $target->getProperties(), $base->getProperties(),
                $retry, $failed->getArguments(), symfony_rust_definition_inherit(null, $child)]);
        """
        state = json.loads(subprocess.check_output([*php, "-r", probe], cwd=root, env=env, text=True))
        if state != [True, [1, 2], {"x": "new"}, {"x": "old"}, False, [None], False]:
            raise RuntimeError(f"Unexpected child definition merge: {state!r}")
        probe = r"""
            require 'vendor/autoload.php';
            use Symfony\Component\DependencyInjection\ContainerBuilder;
            $c = new ContainerBuilder();
            $definition = $c->register('service');
            $c->setAlias('a', 'b');
            $c->setAlias('b', 'service')->setDeprecated('vendor/pkg', '1.0', '');
            $state = [symfony_rust_definition_id($c, 'a'), symfony_rust_definition_id($c, 'b'),
                symfony_rust_find_definition($c, 'a') === $definition];
            $c->setAlias('b', 'missing');
            $state[] = symfony_rust_find_definition($c, 'a');
            $c->setAlias('b', 'a');
            $state[] = symfony_rust_find_definition($c, 'a');
            $state[] = symfony_rust_definition_id($c, 'a');
            $state[] = symfony_rust_definition_id(null, 'a');
            echo json_encode($state);
        """
        state = json.loads(subprocess.check_output([*php, "-r", probe], cwd=root, env=env, text=True))
        if state != ["service", None, True, "missing", None, None, None]:
            raise RuntimeError(f"Unexpected alias traversal: {state!r}")
        probe = r"""
            require 'vendor/autoload.php';
            use Symfony\Component\DependencyInjection\Compiler\ResolveInvalidReferencesPass;
            use Symfony\Component\DependencyInjection\ContainerBuilder;
            use Symfony\Component\DependencyInjection\Definition;
            use Symfony\Component\DependencyInjection\Reference;
            use Symfony\Component\DependencyInjection\TypedReference;
            $c = new ContainerBuilder();
            $service = $c->register('consumer');
            $c->register('live');
            $keep = new Reference('live');
            $ignore = new Reference('missing', 3);
            $input = [$ignore, [$ignore, $keep, $ignore], $keep];
            (new ResolveInvalidReferencesPass())->process($c);
            $state = [symfony_rust_reference_skip($service), symfony_rust_reference_skip(new class extends Definition {})];
            $service->setArguments($input);
            $state[] = symfony_rust_reference_skip($service);
            $state[] = symfony_rust_invalid_references($c, 'consumer', $input, 0, 0) === [null, [$keep], $keep];
            $state[] = symfony_rust_invalid_references($c, 'consumer', [$ignore], 1, 1);
            $state[] = symfony_rust_invalid_references($c, 'consumer', [new TypedReference('late', 'T', 0)], 0, 0);
            $state[] = symfony_rust_invalid_references($c, 'consumer', [$ignore, new stdClass()], 0, 0);
            $state[] = symfony_rust_invalid_references($c, 'consumer', [$keep], 2, 48);
            $state[] = symfony_rust_invalid_references($c, 'consumer', [&$keep], 0, 0);
            $state[] = $service->getArguments() === [$ignore, [$ignore, $keep, $ignore], $keep];
            echo json_encode($state);
        """
        state = json.loads(subprocess.check_output([*php, "-r", probe], cwd=root, env=env, text=True))
        if state != [True, None, False, True, False, None, None, None, None, True]:
            raise RuntimeError(f"Unexpected invalid reference handling: {state!r}")
        probe = r"""
            require 'vendor/autoload.php';
            use Symfony\Component\DependencyInjection\Alias;
            use Symfony\Component\DependencyInjection\ContainerBuilder;

            $c = new ContainerBuilder();
            $c->setAlias('A', 'a');
            $c->setAlias('B', 'a');
            $c->setAlias('C', 'b');
            $c->setAlias('b', 'a');
            $c->setAlias('.A $arg', 'x');
            $c->setAlias('.B $arg', 'x');
            $c->setAlias('1', 'int');
            $c->setAlias('2', 'int');
            $c->setAlias('U', new class('a') extends Alias {
                public int $calls = 0;

                public function __toString(): string
                {
                    if (0 === $this->calls++) {
                        return 'a';
                    }
                    throw new LogicException('Unexpected alias conversion');
                }
            });
            $state = [
                symfony_rust_autowire_type('B|A|int|null'),
                symfony_rust_autowire_type('A|B'),
                symfony_rust_autowire_type('int|string'),
                symfony_rust_autowire_type('10|2'),
                symfony_rust_autowire_type('int'),
                symfony_rust_autowire_type(null),
                symfony_rust_autowire_target('foo-BAR'),
                symfony_rust_autowire_target('plain'),
                symfony_rust_autowire_target([]),
                symfony_rust_autowire_alias('Foo\\Bar $param'),
                symfony_rust_autowire_alias('Foo $invalid-arg'),
                symfony_rust_autowire_alias(null),
                symfony_rust_autowire_common($c, ['A', 'B'], '', ''),
                symfony_rust_autowire_common($c, ['A', 'B'], '.', ' $arg'),
                symfony_rust_autowire_common($c, ['A', 'C'], '', ''),
                symfony_rust_autowire_common($c, ['A', 'U'], '', ''),
                symfony_rust_autowire_common($c, ['1', '2'], '', ''),
                symfony_rust_autowire_common($c, ['A', null], '', ''),
                symfony_rust_autowire_common($c, ['A', 2 => 'B'], '', ''),
                symfony_rust_autowire_common(null, ['A', 'B'], '', ''),
                symfony_rust_autowire_common(new class extends ContainerBuilder {}, ['A', 'B'], '', ''),
            ];
            $c->setAlias('A', 'z');
            $state[] = symfony_rust_autowire_common($c, ['A', 'B'], '', '');
            $c->setAlias('B', 'z');
            $state[] = symfony_rust_autowire_common($c, ['A', 'B'], '', '');
            echo json_encode($state);
        """
        state = json.loads(subprocess.check_output([*php, "-r", probe], cwd=root, env=env, text=True))
        expected = ["A|B", "A|B", "", None, None, None, "fooBAR", "plain", None,
                    {"2": r"Foo\Bar", "3": "param"}, [], None, "a", "x", *([None] * 8), "z"]
        if state != expected:
            raise RuntimeError(f"Unexpected autowiring result: {state!r}")
        probe = r"""
            require 'vendor/autoload.php';
            use Symfony\Component\DependencyInjection\ChildDefinition;

            interface RuleContract {}
            class RuleSource implements RuleContract {}
            class RuleService extends RuleSource {}
            $child = new ChildDefinition('');
            $rules = array_fill_keys(['RuleSource', 'Other', 'RuleContract', 'RuleService', 'Pending'], $child);
            $candidates = ['Pending' => true, 'RuleService' => true];
            $types = ['rulesource' => ['RuleSource'], 'rulecontract' => ['RuleContract', 'Pending']];
            $result = symfony_rust_autoconfigure('RuleService', $rules, $candidates, $types);
            $wrapped = symfony_rust_rule_lists($rules);
            $rows = [['RuleSource', [$child]], ['RuleContract', []], ['RuleService', []], ['RuleSource', []]];
            $state = [
                array_keys($result),
                $result['RuleSource'] === $child,
                $wrapped === array_map(static fn ($v) => [$v], $rules),
                symfony_rust_rule_tags($rows) === [$rows[1], $rows[0], $rows[3], $rows[2]],
                symfony_rust_autoconfigure('UnloadedRuleService', $rules, [], $types),
                symfony_rust_autoconfigure('RuleService', $rules, [], ['rulecontract' => [null]]),
                symfony_rust_rule_lists([1]),
                symfony_rust_rule_tags([['UnknownRule', []]]),
                symfony_rust_rule_tags([['RuleSource']]),
            ];
            unset($rules['RuleSource']);
            $state[] = array_keys(symfony_rust_autoconfigure('RuleService', $rules, [], $types));
            echo json_encode($state);
        """
        state = json.loads(subprocess.check_output([*php, "-r", probe], cwd=root, env=env, text=True))
        expected = [["RuleSource", "RuleContract", "RuleService", "Pending"],
                    True, True, True, *([None] * 5), ["RuleContract", "Pending"]]
        if state != expected:
            raise RuntimeError(f"Unexpected autoconfiguration rules: {state!r}")
        probe = r"""
            require 'vendor/autoload.php';
            use Symfony\Component\DependencyInjection\Definition;
            use Symfony\Component\DependencyInjection\ChildDefinition;

            class AttrBase {}
            class AttrMiddle extends AttrBase {}
            class AttrLeaf extends AttrMiddle {}
            class_alias(AttrLeaf::class, 'CacheAlias');
            class_alias(AttrLeaf::class, '42');
            $list = ['AttrBase' => [static fn () => 1]];
            $before = $list;
            $found = symfony_rust_attribute_lookup($list, 'CacheAlias');
            $after = $list;
            symfony_rust_attribute_lookup($list, '42');
            $ref = ['AttrBase' => null];
            $saved = $ref;
            $called = 0;
            spl_autoload_register(static function ($name) use (&$called) { ++$called; });
            $missing = symfony_rust_attribute_lookup($list, 'UnknownAttributeX');
            $state = [
                $found === $before['AttrBase'], array_keys($after), array_keys($before), array_key_last($list),
                $missing, $called, symfony_rust_attribute_lookup($ref, 'AttrLeaf'), $ref === $saved,
                symfony_rust_attribute_targets(['Reflector']),
                symfony_rust_attribute_targets(['Reflector', 'ReflectionClass', 'ReflectionMethod']),
                symfony_rust_attribute_targets(['ReflectionParameter', 'ReflectionProperty']),
                symfony_rust_attribute_targets(['reflectionclass']),
                symfony_rust_attribute_targets([null]),
                symfony_rust_attribute_targets(['x' => 'reflectionclass']),
            ];
            $d = new Definition();
            foreach ([0, 1, 2, 3, 7, 15] as $flags) {
                $d->setAutoconfigured((bool) ($flags & 1))->setAbstract((bool) ($flags & 2))->setTags([]);
                if ($flags & 4) {
                    $d->addTag('container.excluded');
                }
                if ($flags & 8) {
                    $d->addTag('container.ignore_attributes');
                }
                $state[] = [symfony_rust_attribute_registration($d), symfony_rust_attribute_recursive($d)];
            }
            $state[] = symfony_rust_attribute_registration(new ChildDefinition(''));
            $state[] = symfony_rust_attribute_recursive(new class extends Definition {});
            $state[] = symfony_rust_attribute_recursive(null);
            echo json_encode($state);
        """
        state = json.loads(subprocess.check_output([*php, "-r", probe], cwd=root, env=env, text=True))
        expected = [True, ["AttrBase", "AttrMiddle", "AttrLeaf", "CacheAlias"], ["AttrBase"], 42,
                    None, 0, None, True, 15, 3, 12, 0, None, None,
                    [False, False], [True, True], [False, False], [True, False], [True, True], [False, False],
                    None, None, None]
        if state != expected:
            raise RuntimeError(f"Unexpected attribute selection: {state!r}")


def check_compiled_containers(php, root, environments):
    """Run each dumped PHP container in fresh processes with both backends."""
    script = root / "rust/integration/di-runtime.php"
    reference = None
    with tempfile.TemporaryDirectory(prefix="sf-compiled-") as temporary:
        for producer, env in environments.items():
            # A cache can be warmed in a different directory from its final location.
            with tempfile.TemporaryDirectory(prefix="build-", dir=temporary) as build:
                source = Path(build) / "container.php"
                subprocess.run([*php, script, producer, "compile", source], cwd=root, env=env, check=True)
                cache = source.replace(Path(temporary) / f"{producer}.php")
            for consumer, runtime in environments.items():
                data = subprocess.check_output([*php, script, consumer, "run", cache], cwd=root, env=runtime, text=True)
                results = json.loads(data)
                if not isinstance(results, list) or len(results) != 20 or (reference is not None and results != reference):
                    raise RuntimeError(f"Container generated by {producer} diverged when loaded under {consumer}")
                reference = results
    print(f"Generated container checks completed ({len(environments) ** 2} × 20 resets).", flush=True)


def check_compiled_factories(php, root, environments):
    """Build a controller with an implicit factory and run each cache on both backends."""
    script = root / "rust/integration/di-factory-class.php"
    with tempfile.TemporaryDirectory(prefix="sf-factories-") as temporary:
        for producer, env in environments.items():
            with tempfile.TemporaryDirectory(prefix="build-", dir=temporary) as build:
                source = Path(build) / "controllers.php"
                subprocess.run([*php, script, producer, "compile", source], cwd=root, env=env, check=True)
                cache = source.replace(Path(temporary) / f"{producer}.php")
            for consumer, runtime in environments.items():
                count = subprocess.check_output([*php, script, consumer, "run", cache], cwd=root, env=runtime, text=True)
                if count.strip() != "20":
                    raise RuntimeError(f"Unexpected controller resets from {producer} to {consumer}: {count!r}")
    print(f"Controller factory checks completed ({len(environments) ** 2} × 20 resets).", flush=True)


def check_dumper_controllers(php, root, environments, application="di-dumper-names.php"):
    """Compare all generated files and run both forms after moving the cache."""
    script = root / "rust/integration" / application
    reference = None
    for producer, env in environments.items():
        with tempfile.TemporaryDirectory(prefix="sf-cache-") as directory:
            build = Path(directory) / "build"
            cache = Path(directory) / "cache"
            subprocess.run([*php, script, producer, "compile", build], cwd=root, env=env, check=True)
            build.rename(cache)
            files = {p.relative_to(cache): p.read_bytes() for p in cache.rglob("*") if p.is_file()}
            if reference is not None and files != reference:
                raise RuntimeError(f"Dumper output differs for {producer}.")
            reference = files
            for entry in ("app.php", "CompiledShop.php"):
                for consumer, runtime in environments.items():
                    count = subprocess.check_output([*php, script, consumer, "run", cache / entry],
                                                    cwd=root, env=runtime, text=True)
                    if count.strip() != "20":
                        raise RuntimeError(f"Unexpected {entry} response count from {producer} to {consumer}: {count!r}")
    label = "Dumper" if application == "di-dumper-names.php" else application
    print(f"{label} controller checks completed ({len(environments) ** 2} × 2 × 20 requests).", flush=True)


def check_argument_controllers(php, root, environments, application):
    """Serve routed requests with each combination of cache producer and runtime."""
    script = root / "rust/integration" / application
    with tempfile.TemporaryDirectory(prefix="sf-arguments-") as directory:
        cache = Path(directory) / "app.php"
        for producer, env in environments.items():
            with tempfile.TemporaryDirectory(dir=directory) as build:
                source = Path(build) / "services.php"
                subprocess.run([*php, script, producer, "compile", source], cwd=root, env=env, check=True)
                source.replace(cache)
            for consumer, runtime in environments.items():
                count = subprocess.check_output([*php, script, consumer, "run", cache], cwd=root, env=runtime, text=True)
                if count.strip() != "20":
                    raise RuntimeError(f"Unexpected response count from {producer} to {consumer}: {count!r}")
    print(f"{application} controller checks completed ({len(environments) ** 2} × 20 requests).", flush=True)


def main():
    parser = argparse.ArgumentParser(description="Compare complete unchanged DI and HttpKernel suites and additional lifecycle tests.")
    parser.add_argument("--php", default="php")
    backend = parser.add_mutually_exclusive_group(required=True)
    backend.add_argument("--extension", type=Path)
    backend.add_argument("--php-only", action="store_true", help="Run the PHP reference during the release build.")
    parser.add_argument("--preload", action="store_true", help="Preload core classes and include EventDispatcher.")
    parser.add_argument("--routing", action="store_true", help="Include Routing and its priority and binding checks.")
    parser.add_argument("--config", action="store_true", help="Include Config and its function binding checks.")
    parser.add_argument("--ci-ini", action="store_true", help="Verify runner extensions and isolate stale INI directives.")
    args = parser.parse_args()
    root = Path(__file__).resolve().parents[2]
    extension = None if args.php_only else args.extension.resolve(strict=True)
    backends = (False,) if args.php_only else (False, True)
    suites = ("DependencyInjection", "HttpKernel", "lifecycle")
    routing_suites = ("Routing", "routing-boundaries", "relative-paths", "route-patterns", "route-requirements",
                      "route-rules", "route-alias", "route-defaults", "route-slash", "route-values", "route-long-rule",
                      "route-requirement-map", "route-single-value", "route-import", "route-invalidation",
                      "route-alias-import", "route-prefix", "route-expression", "route-method-match",
                      "route-scheme-match", "route-host-match", "route-compiled-method",
                      "route-compiled-scheme", "route-url-encoding", "route-host-capture",
                      "route-attributes", "route-cached-host", "route-generated-path", "route-localized-generation", "route-generation-parameters",
                      "route-query-defaults", "route-optional-path", "route-emitted-path", "route-capture-groups", "route-default-pattern", "route-compiled-pattern", "route-static-prefix", "route-common-prefix", "route-prefix-order", "route-cache-export", "route-host-tree", "route-static-conflict", "route-match-entry", "route-cache-string", "route-text-quote", "route-authority", "route-optional-context", "route-match-requirements")
    if args.config:
        suites = ("Config", *suites)
    if args.routing:
        suites = (*routing_suites, *suites)
    if args.preload:
        suites = ("EventDispatcher", *suites)
    label = "preload" if args.preload else "integration"
    reports = root / "rust/reports"
    reports.mkdir(exist_ok=True)
    guard = [sys.executable, "rust/tools/check-tests.py"]
    subprocess.run(guard, cwd=root, check=True)
    with tempfile.TemporaryDirectory(prefix="sf-native-ini-") as directory:
        common = dict(os.environ)
        if args.ci_ini:
            from integration_ini import integration_env
            common = integration_env(args.php, Path(directory) / "php", common)
        if extension:
            Path(directory, "99-symfony-rust.ini").write_text('extension="' + str(extension) + '"\n')
        for component in suites:
            php = integration_php(args.php, root, args.preload, component in routing_suites,
                                  config=component == "Config", autowiring=component == "DependencyInjection")
            results = {}
            bindings = {}
            environments = {}
            for native in backends:
                mode = "rust" if native else "php"
                env = common.copy()
                if native:
                    env["PHP_INI_SCAN_DIR"] = env.get("PHP_INI_SCAN_DIR", "") + os.pathsep + directory
                environments[mode] = env
                # Cross-load the caches once all requested backends are available.
                compare = component == "DependencyInjection" and len(environments) == len(backends)
                check_backend(php, root, env, native, args.preload, kernel=component == "HttpKernel",
                              containers=environments if compare else None, autowiring=component == "DependencyInjection")
                if component == "Config":
                    probe = r"""
                        use Symfony\Component\Config\Definition\ArrayNode;
                        $preloaded = class_exists(ArrayNode::class, false);
                        $state = [$preloaded, function_exists('symfony_rust_config_keys'), function_exists('symfony_rust_config_group')];
                        if (extension_loaded('symfony_rust')) {
                            $original = new stdClass();
                            $value = ['a-b' => null, 'keep-me' => $original, 'a_b' => 3, -1 => 1];
                            $state[] = symfony_rust_config_keys($value) === ['a-b' => null, 'keep_me' => $original, 'a_b' => 3, '_1' => 1];
                            $state[] = symfony_rust_config_group($value, 'items', ['a_b' => null])
                                === ['items' => ['a-b' => null, 'keep-me' => $original, -1 => 1], 'a_b' => 3];
                            $state[] = symfony_rust_config_group($value, 'a-b', []);
                            $state[] = symfony_rust_config_keys(null);
                        }
                        echo json_encode($state);
                    """
                    state = json.loads(subprocess.check_output([*php, "-r", probe], cwd=root, env=env, text=True))
                    expected = [args.preload, native, native] + ([True, True, None, None] if native else [])
                    if state != expected:
                        raise RuntimeError(f"Unexpected Config normalization: {state!r}")
                    for phase in ("early", "plain", "mixed", "eligible", "group"):
                        output = subprocess.check_output([*php, "rust/integration/config-functions.php", phase],
                                                         cwd=root, env=env, text=True)
                        calls = json.loads(output)
                        if calls != bindings.setdefault(phase, calls):
                            raise RuntimeError(f"Different Config function bindings after {phase}: {calls!r}")
                    probe = r"""
                        use Symfony\Component\Config\Definition\ArrayNode;
                        use Symfony\Component\Config\Definition\Processor;
                        $state = [function_exists('symfony_rust_config_xml'), function_exists('symfony_rust_config_merge')];
                        if (extension_loaded('symfony_rust')) {
                            require 'vendor/autoload.php';
                            class_exists(Processor::class);
                            $node = new ArrayNode('root');
                            $node->setAttribute('auto_enable', true);
                            $state[] = symfony_rust_config_xml(['item' => 'one'], [['item', 'items']]) === ['items' => ['one']];
                            $state[] = symfony_rust_config_merge($node, ['a' => null], ['b' => 2])
                                === ['a' => null, 'b' => 2, 'enabled' => true];
                            $state[] = symfony_rust_config_xml([], [[null, 'bad']]);
                            $state[] = symfony_rust_config_merge($node, ['a' => null], ['a' => 1]);
                            $state[] = symfony_rust_config_merge(null, [], []);
                        }
                        echo json_encode($state);
                    """
                    state = json.loads(subprocess.check_output([*php, "-r", probe], cwd=root, env=env, text=True))
                    if state != [native, native] + ([True, True, None, None, None] if native else []):
                        raise RuntimeError(f"Unexpected Config array handling: {state!r}")
                    for phase in ("missing", "null", "plural", "scalar", "array", "list", "none"):
                        output = subprocess.check_output([*php, "rust/integration/config-xml.php", phase],
                                                         cwd=root, env=env, text=True)
                        calls = json.loads(output)
                        if calls != bindings.setdefault(("xml", phase), calls):
                            raise RuntimeError(f"Different Config XML calls after {phase}: {calls!r}")
                    probe = r"""
                        use Symfony\Component\Config\Definition\ArrayNode;
                        use Symfony\Component\Config\Definition\IntegerNode;
                        use Symfony\Component\Config\Definition\ScalarNode;
                        require 'vendor/autoload.php';
                        $state = [function_exists('symfony_rust_config_defaults'), function_exists('symfony_rust_config_finalize')];
                        if (extension_loaded('symfony_rust')) {
                            $group = new ArrayNode('group');
                            $group->setAddIfNotSet(true);
                            $name = new ScalarNode('name');
                            $name->setDefaultValue('default');
                            $group->addChild($name);
                            $children = ['group' => $group];
                            $state[] = symfony_rust_config_defaults($children) === ['group' => ['name' => 'default']];
                            $input = ['group' => ['name' => null]];
                            $state[] = symfony_rust_config_finalize($children, $input) === $input;
                            $state[] = symfony_rust_config_finalize($children, ['group' => ['keep' => 1]])
                                === ['group' => ['keep' => 1, 'name' => 'default']];
                            $name->setRequired(true);
                            $state[] = symfony_rust_config_finalize($children, ['group' => []]);
                            $name->setDefaultValue(static fn () => throw new LogicException('Eager evaluation'));
                            $state[] = symfony_rust_config_defaults($children);
                            $state[] = symfony_rust_config_finalize(['n' => new IntegerNode('n')], ['n' => '1']);
                            $state[] = symfony_rust_config_defaults([new stdClass()]);
                            $state[] = symfony_rust_config_finalize(null, null);
                        }
                        echo json_encode($state);
                    """
                    state = json.loads(subprocess.check_output([*php, "-r", probe], cwd=root, env=env, text=True))
                    if state != [native, native] + ([True, True, True, None, None, None, None, None] if native else []):
                        raise RuntimeError(f"Unexpected Config defaults: {state!r}")
                    probe = r"""
                        use Symfony\Component\Config\Definition\ArrayNode;
                        use Symfony\Component\Config\Definition\PrototypedArrayNode;
                        use Symfony\Component\Config\Definition\ScalarNode;
                        require 'vendor/autoload.php';
                        $state = [];
                        foreach (['values', 'append', 'prototype', 'prototype_defaults', 'prototype_final'] as $name) {
                            $state[] = function_exists('symfony_rust_config_'.$name);
                        }
                        if (extension_loaded('symfony_rust')) {
                            $leaf = new ScalarNode('leaf');
                            $leaf->addEquivalentValue(null, false);
                            $leaf->addEquivalentValue(false, 'no');
                            $group = new ArrayNode('group');
                            $group->addChild($leaf);
                            $state[] = symfony_rust_config_values($group, ['leaf' => null]) === ['leaf' => 'no'];
                            $state[] = symfony_rust_config_values($group, ['extra' => true]);
                            $items = new PrototypedArrayNode('items');
                            $items->setPrototype($leaf);
                            $state[] = symfony_rust_config_append($items, [5 => 0], [1]) === [5 => 0, 6 => 1];
                            $state[] = symfony_rust_config_prototype($items, [null, 2], true) === ['no', 2]
                                && '1' === $leaf->getName();
                            $state[] = symfony_rust_config_prototype_final($items, ['x' => 3]) === ['x' => 3]
                                && 'x' === $leaf->getName();
                            $items->setKeyAttribute('id');
                            $items->normalize([['id' => 'warm', 'value' => 1]]);
                            $state[] = symfony_rust_config_prototype($items, [['id' => 'key', 'value' => 2]], true)
                                === ['key' => 2] && 'key' === $leaf->getName();
                            $state[] = symfony_rust_config_prototype_defaults($items, ['a', '2'], null)
                                === ['a' => null, 2 => null];
                            $state[] = symfony_rust_config_append($items, [], [1]);
                            $state[] = symfony_rust_config_prototype($items, ['a' => 1, 'b' => []], false);
                            $state[] = 'key' === $leaf->getName();
                            $leaf->setNormalizationClosures([static function () { throw new LogicException(); }]);
                            $state[] = symfony_rust_config_prototype($items, [1], true);
                            $state[] = symfony_rust_config_values(null, null);
                        }
                        echo json_encode($state);
                    """
                    state = json.loads(subprocess.check_output([*php, "-r", probe], cwd=root, env=env, text=True))
                    if state != [native] * 5 + ([True, None, True, True, True, True, True, None, None, True, None, None] if native else []):
                        raise RuntimeError(f"Unexpected Config normalization: {state!r}")
                    probe = r"""
                        use Symfony\Component\Config\Resource\ClassExistenceResource;
                        use Symfony\Component\Config\Resource\ComposerResource;
                        use Symfony\Component\Config\Resource\FileExistenceResource;
                        use Symfony\Component\Config\Resource\FileResource;
                        use Symfony\Component\Config\Resource\ReflectionClassResource;
                        use Symfony\Component\Config\Resource\SelfCheckingResourceChecker;
                        use Symfony\Component\Config\Resource\SkippingResourceChecker;
                        require 'vendor/autoload.php';
                        $state = [function_exists('symfony_rust_config_tracking'), function_exists('symfony_rust_config_fresh')];
                        if (extension_loaded('symfony_rust')) {
                            $plain = 'a:0:{}';
                            $state[] = $plain === symfony_rust_config_tracking($plain);
                            $state[] = symfony_rust_config_tracking(";O:1:\"A\":1:{s:4:\"\0A\0x\";i:1;}")
                                === ';O:10:"Tracking\\A":1:{s:1:"x";i:1;}';
                            $state[] = symfony_rust_config_tracking([]);
                            $state[] = symfony_rust_config_tracking("s:1:\"\0Long\0x\"");
                            $limit = ini_set('pcre.backtrack_limit', '42');
                            $state[] = symfony_rust_config_tracking($plain);
                            ini_set('pcre.backtrack_limit', $limit);
                            $check = new SelfCheckingResourceChecker();
                            $file = new FileResource('composer.json');
                            $resources = [$file, new FileExistenceResource('composer.json'),
                                new ClassExistenceResource(stdClass::class, true),
                                new ReflectionClassResource(new ReflectionClass(stdClass::class)), new ComposerResource()];
                            $state[] = symfony_rust_config_fresh($resources, [$check], PHP_INT_MAX);
                            foreach ($resources as $resource) {
                                $check->isFresh($resource, PHP_INT_MAX);
                            }
                            $state[] = symfony_rust_config_fresh($resources, [$check], PHP_INT_MAX);
                            $check->isFresh($file, -2);
                            $state[] = symfony_rust_config_fresh($resources, [$check], -2);
                            $state[] = symfony_rust_config_fresh([$file], [new SkippingResourceChecker(), $check], -2);
                            $state[] = symfony_rust_config_fresh([$file], [new SkippingResourceChecker([stdClass::class]), $check], -2);
                            $state[] = symfony_rust_config_fresh([$file], [new class extends SelfCheckingResourceChecker {}], -2);
                            $state[] = symfony_rust_config_fresh([null], [new SkippingResourceChecker()], 1);
                            $state[] = symfony_rust_config_fresh([$file], new ArrayIterator([$check]), 1);
                        }
                        echo json_encode($state);
                    """
                    state = json.loads(subprocess.check_output([*php, "-r", probe], cwd=root, env=env, text=True))
                    expected = [True, True, None, None, None, None, True, False, True, False, None, None, None]
                    if state != [native, native] + (expected if native else []):
                        raise RuntimeError(f"Unexpected Config resource decisions: {state!r}")
                    for phase in ("early", "late", "builtin"):
                        output = subprocess.check_output([*php, "rust/integration/config-tracking.php", phase],
                                                         cwd=root, env=env, text=True)
                        loaded, observations = json.loads(output)
                        expected = [[2 * (i + 1) if phase == "early" else 0, 4 if i == 2 else 0, 0, True, True]
                                    for i in range(6)]
                        if loaded is not args.preload or observations != expected:
                            raise RuntimeError(f"Config metadata mismatch after {phase}: {output!r}")
                    output = subprocess.check_output([*php, "rust/integration/config-metadata-clock.php"],
                                                     cwd=root, env=env, text=True)
                    if json.loads(output) != [args.preload, False, True, False]:
                        raise RuntimeError(f"Config clock boundary mismatch: {output!r}")
                if component == "Routing":
                    probe = r"""
                        echo json_encode([
                            function_exists('symfony_rust_route_static_selection'),
                            function_exists('symfony_rust_route_dynamic_selection'),
                            function_exists('symfony_rust_route_defaults'),
                            function_exists('symfony_rust_route_values'),
                            function_exists('symfony_rust_route_values') && symfony_rust_route_values(['outside' => true]),
                            class_exists(Symfony\Component\Routing\Route::class, false),
                            class_exists(Symfony\Component\Routing\Matcher\UrlMatcher::class, false),
                            class_exists(Symfony\Component\Routing\Matcher\CompiledUrlMatcher::class, false),
                        ]);
                    """
                    state = json.loads(subprocess.check_output([*php, "-r", probe], cwd=root, env=env, text=True))
                    if state != [native, native, native, native, False, args.preload, args.preload, args.preload]:
                        raise RuntimeError(f"Unexpected route matcher backend or preload state: {state!r}")
                    for phase in ("early", "deferred", "late"):
                        subprocess.run([*php, "rust/integration/route-sort.php", mode, label, phase],
                                       cwd=root, env=env, check=True)
                    for script, phases in (
                        ("route-relative", ("early", "equal", "unrooted", "source", "target", "prefix", "plain", "full")),
                        ("route-path", ("early", "path", "host", "full")),
                        ("route-separators", ("early", "last", "adjacent", "literal", "same", "different", "host", "builtin")),
                        ("route-expression-parts", ("early", "text", "leading", "variable", "optional", "host", "builtin")),
                        ("route-prefix-callbacks", ("throw", "mutation", "reentry", "builtin")),
                        ("route-common-callbacks", ("early", "literal", "equal", "group", "utf8", "fixed", "variable", "builtin")),
                        ("route-order-callbacks", ("early", "late", "group", "builtin")),
                        ("route-export-callbacks", ("early", "scalar", "array", "mixed", "builtin")),
                        ("route-host-tree-callbacks", ("early", "late", "literal", "builtin")),
                        ("route-conflict-callbacks", ("early", "late", "empty", "builtin")),
                        ("route-entry-callbacks", ("early", "late", "throw", "builtin")),
                        ("route-groups", ("early", "plain", "special", "named", "mixed", "builtin")),
                        ("route-emitted", ("early", "path", "host", "both", "disabled", "builtin")),
                        ("route-optional", ("early", "missing", "explicit", "regular", "compiled", "builtin")),
                        ("route-query", ("early", "exact", "explicit", "regular", "compiled", "builtin")),
                        ("route-generation", ("early", "parameter", "regular", "compiled", "missing", "invalid", "builtin")),
                        ("route-locale", ("early", "exact", "regular", "compiled", "both", "builtin")),
                        ("route-encoding", ("early", "plain", "escapes", "segments", "both", "builtin")),
                        ("route-host", ("early", "cached", "miss", "hit", "builtin")),
                        ("route-slash", ("early", "normal", "trace", "position", "replace", "full")),
                        ("route-prefix", ("early", "empty", "normal", "trace", "trim", "starts", "full")),
                        ("route-alias", ("early", "direct", "lookup", "compile", "full")),
                        ("route-rules", ("early", "methods", "schemes", "full")),
                        ("route-requirement", ("early", "plain", "caret", "dollar", "both", "absolute", "inner", "full")),
                    ):
                        for phase in phases:
                            output = subprocess.check_output([*php, f"rust/integration/{script}.php", mode, label, phase],
                                                             cwd=root, env=env, text=True)
                            calls = json.loads(output)
                            if calls != bindings.setdefault((script, phase), calls):
                                raise RuntimeError(f"Different {script} calls after {phase}: {calls!r}")
                report = reports / f"{mode}-{label}-{component}.xml"
                report.unlink(missing_ok=True)
                command = [*php, str(root / "vendor/bin/phpunit"), "--bootstrap", str(root / "vendor/autoload.php"), "--colors=never", "--fail-on-empty-test-suite", "--fail-on-warning", "--fail-on-risky", "--fail-on-deprecation", "--fail-on-phpunit-deprecation", "--log-junit", str(report)]
                if component == "routing-boundaries":
                    command += ["--no-configuration", str(root / "rust/tests/RouteCollectionPriorityTest.php")]
                elif component == "relative-paths":
                    command += ["--no-configuration", str(root / "rust/tests/RouteRelativePathTest.php")]
                elif component == "route-patterns":
                    command += ["--no-configuration", str(root / "rust/tests/RoutePathTest.php")]
                elif component == "route-requirements":
                    command += ["--no-configuration", str(root / "rust/tests/RouteRequirementTest.php")]
                elif component == "route-rules":
                    command += ["--no-configuration", str(root / "rust/tests/RouteRulesTest.php")]
                elif component == "route-alias":
                    command += ["--no-configuration", str(root / "rust/tests/RouteAliasTest.php")]
                elif component == "route-defaults":
                    command += ["--no-configuration", str(root / "rust/tests/RouteDefaultsTest.php")]
                elif component == "route-slash":
                    command += ["--no-configuration", str(root / "rust/tests/RouteSlashTest.php")]
                elif component == "route-values":
                    command += ["--no-configuration", str(root / "rust/tests/RouteValuesTest.php")]
                elif component == "route-long-rule":
                    command += ["--no-configuration", str(root / "rust/tests/RouteLongRuleTest.php")]
                elif component == "route-requirement-map":
                    command += ["--no-configuration", str(root / "rust/tests/RouteRequirementMapTest.php")]
                elif component == "route-single-value":
                    command += ["--no-configuration", str(root / "rust/tests/RouteSingleValueTest.php")]
                elif component == "route-import":
                    command += ["--no-configuration", str(root / "rust/tests/RouteImportTest.php")]
                elif component == "route-invalidation":
                    command += ["--no-configuration", str(root / "rust/tests/RouteInvalidationTest.php")]
                elif component == "route-alias-import":
                    command += ["--no-configuration", str(root / "rust/tests/RouteAliasImportTest.php")]
                elif component == "route-prefix":
                    command += ["--no-configuration", str(root / "rust/tests/RoutePrefixTest.php")]
                elif component == "route-expression":
                    command += ["--no-configuration", str(root / "rust/tests/RouteExpressionTest.php")]
                elif component == "route-method-match":
                    command += ["--no-configuration", str(root / "rust/tests/RouteMethodMatchTest.php")]
                elif component == "route-scheme-match":
                    command += ["--no-configuration", str(root / "rust/tests/RouteSchemeMatchTest.php")]
                elif component == "route-host-match":
                    command += ["--no-configuration", str(root / "rust/tests/RouteHostMatchTest.php")]
                elif component == "route-compiled-method":
                    command += ["--no-configuration", str(root / "rust/tests/RouteCompiledMethodTest.php")]
                elif component == "route-compiled-scheme":
                    command += ["--no-configuration", str(root / "rust/tests/RouteCompiledSchemeTest.php")]
                elif component == "route-url-encoding":
                    command += ["--no-configuration", str(root / "rust/tests/RouteUrlEncodingTest.php")]
                elif component == "route-host-capture":
                    command += ["--no-configuration", str(root / "rust/tests/RouteHostCaptureTest.php")]
                elif component == "route-attributes":
                    command += ["--no-configuration", str(root / "rust/tests/RouteAttributesTest.php")]
                elif component == "route-cached-host":
                    command += ["--no-configuration", str(root / "rust/tests/RouteCachedHostTest.php")]
                elif component == "route-generated-path":
                    command += ["--no-configuration", str(root / "rust/tests/RouteGeneratedPathTest.php")]
                elif component == "route-localized-generation":
                    command += ["--no-configuration", str(root / "rust/tests/RouteLocalizedGenerationTest.php")]
                elif component == "route-generation-parameters":
                    command += ["--no-configuration", str(root / "rust/tests/RouteGenerationParametersTest.php")]
                elif component == "route-query-defaults":
                    command += ["--no-configuration", str(root / "rust/tests/RouteQueryDefaultsTest.php")]
                elif component == "route-optional-path":
                    command += ["--no-configuration", str(root / "rust/tests/RouteOptionalPathTest.php")]
                elif component == "route-emitted-path":
                    command += ["--no-configuration", str(root / "rust/tests/RouteEmittedPathTest.php")]
                elif component == "route-capture-groups":
                    command += ["--no-configuration", str(root / "rust/tests/RouteCaptureGroupsTest.php")]
                elif component == "route-default-pattern":
                    command += ["--no-configuration", str(root / "rust/tests/RouteDefaultPatternTest.php")]
                elif component == "route-compiled-pattern":
                    command += ["--no-configuration", str(root / "rust/tests/RouteCompiledPatternTest.php")]
                elif component == "route-static-prefix":
                    command += ["--no-configuration", str(root / "rust/tests/RouteStaticPrefixTest.php")]
                elif component == "route-common-prefix":
                    command += ["--no-configuration", str(root / "rust/tests/RouteCommonPrefixTest.php")]
                elif component == "route-prefix-order":
                    command += ["--no-configuration", str(root / "rust/tests/RoutePrefixOrderTest.php")]
                elif component == "route-cache-export":
                    command += ["--no-configuration", str(root / "rust/tests/RouteCacheExportTest.php")]
                elif component == "route-host-tree":
                    command += ["--no-configuration", str(root / "rust/tests/RouteHostTreeTest.php")]
                elif component == "route-static-conflict":
                    command += ["--no-configuration", str(root / "rust/tests/RouteStaticConflictTest.php")]
                elif component == "route-match-entry":
                    command += ["--no-configuration", str(root / "rust/tests/RouteMatchEntryTest.php")]
                elif component == "route-cache-string":
                    command += ["--no-configuration", str(root / "rust/tests/RouteCacheStringTest.php")]
                elif component == "route-text-quote":
                    command += ["--no-configuration", str(root / "rust/tests/RouteTextQuoteTest.php")]
                elif component == "route-authority":
                    command += ["--no-configuration", str(root / "rust/tests/RouteAuthorityTest.php")]
                elif component == "route-optional-context":
                    command += ["--no-configuration", str(root / "rust/tests/RouteOptionalContextTest.php")]
                elif component == "route-match-requirements":
                    command += ["--no-configuration", str(root / "rust/tests/RouteMatchRequirementsTest.php")]
                elif component == "lifecycle":
                    command += ["--no-configuration", str(root / "rust/integration-tests"),
                                str(root / "rust/tests/KernelEventSelectionTest.php"),
                                str(root / "rust/tests/KernelArgumentResolutionTest.php"),
                                str(root / "rust/tests/KernelControllerSelectionTest.php"),
                                str(root / "rust/tests/KernelOptionalArgumentsTest.php"),
                                str(root / "rust/tests/KernelArgumentFactoryTest.php"),
                                str(root / "rust/tests/KernelNamedArgumentsTest.php"),
                                str(root / "rust/tests/KernelResolverChainTest.php"),
                                str(root / "rust/tests/KernelFrameworkArgumentsTest.php"),
                                str(root / "rust/tests/HttpCacheEntriesTest.php"),
                                str(root / "rust/tests/RequestContextNetworkTest.php"),
                                str(root / "rust/tests/KernelExceptionStatusTest.php"),
                                str(root / "rust/tests/KernelExceptionLifecycleTest.php"),
                                str(root / "rust/tests/ContainerAvailabilityTest.php"),
                                str(root / "rust/tests/ContainerServiceSelectionTest.php"),
                                str(root / "rust/tests/ContainerOptionalServiceTest.php"),
                                str(root / "rust/tests/ContainerCreationTest.php"),
                                str(root / "rust/tests/ContainerRecoveryTest.php"),
                                str(root / "rust/tests/ContainerResetTest.php"),
                                str(root / "rust/tests/ArgumentLocatorTest.php"),
                                str(root / "rust/tests/TaggedResetTest.php"),
                                str(root / "rust/tests/RuntimeServiceLocatorTest.php"),
                                str(root / "rust/tests/CompilerParametersTest.php"),
                                str(root / "rust/tests/ParameterEscapingTest.php"),
                                str(root / "rust/tests/DefinitionCallsTest.php"),
                                str(root / "rust/tests/DefinitionExportTest.php"),
                                str(root / "rust/tests/DefinitionInheritanceTest.php"),
                                str(root / "rust/tests/DefinitionAliasTest.php"),
                                str(root / "rust/tests/InvalidReferencesTest.php"),
                                str(root / "rust/tests/ConfigKeysTest.php"),
                                str(root / "rust/tests/ConfigArraysTest.php"),
                                str(root / "rust/tests/ConfigDefaultsTest.php"),
                                str(root / "rust/tests/ConfigLifetimeTest.php"),
                                str(root / "rust/tests/ConfigNormalizationTest.php"),
                                str(root / "rust/tests/ConfigTrackingTest.php"),
                                str(root / "rust/tests/ConfigDirectoriesTest.php"),
                                str(root / "rust/tests/ConfigClassFilesTest.php"),
                                str(root / "rust/tests/AutowiringTypesTest.php"),
                                str(root / "rust/tests/AutoconfigurationRulesTest.php"),
                                str(root / "rust/tests/AttributeTargetsTest.php"),
                                str(root / "rust/tests/DefinitionValidityTest.php"),
                                str(root / "rust/tests/ReferenceValidityTest.php"),
                                str(root / "rust/tests/ArgumentValidityTest.php"),
                                str(root / "rust/tests/CompilerPassResourcesTest.php"),
                                str(root / "rust/tests/CompilerOrderTest.php"),
                                str(root / "rust/tests/BuildParametersTest.php"),
                                str(root / "rust/tests/ClassResolutionTest.php"),
                                str(root / "rust/tests/FactoryClassTest.php"),
                                str(root / "rust/tests/NamedArgumentsTest.php"),
                                str(root / "rust/tests/ServiceBindingsTest.php"),
                                str(root / "rust/tests/LocatorTagsTest.php"),
                                str(root / "rust/tests/DecoratorOrderTest.php"),
                                str(root / "rust/tests/TaggedServicesTest.php"),
                                str(root / "rust/tests/TaggedOrderTest.php"),
                                str(root / "rust/tests/OrderConstraintsTest.php"),
                                str(root / "rust/tests/DumperNamesTest.php"),
                                str(root / "rust/tests/InheritedMethodsTest.php"),
                                str(root / "rust/tests/ContainerMapsTest.php"),
                                str(root / "rust/tests/FactoryMapsTest.php"),
                                str(root / "rust/tests/ServiceIdsTest.php"),
                                str(root / "rust/tests/TrivialInstanceTest.php"),
                                str(root / "rust/tests/LiteralClassTest.php"),
                                str(root / "rust/tests/InlineGraphTest.php"),
                                str(root / "rust/tests/InlineVariablesTest.php"),
                                str(root / "rust/tests/ServiceCallsTest.php"),
                                str(root / "rust/tests/ConstructorArgumentsTest.php"),
                                str(root / "rust/tests/InstanceExpressionsTest.php"),
                                str(root / "rust/tests/ServiceSetupTest.php"),
                                str(root / "rust/tests/ServiceConditionalsTest.php"),
                                str(root / "rust/tests/ObjectFactoriesTest.php"),
                                str(root / "rust/tests/CircularServicesTest.php"),
                                str(root / "rust/tests/ServiceBlocksTest.php"),
                                str(root / "rust/tests/ServiceAccessorsTest.php"),
                                str(root / "rust/tests/UnsharedFactoriesTest.php")]
                else:
                    command += ["--configuration", str(root / f"src/Symfony/Component/{component}/phpunit.xml.dist")]
                print(f"Starting {label} suite {component} ({mode})", flush=True)
                subprocess.run(command, cwd=root, env=env, check=True)
                results[mode] = read_results(report, DI_SKIPS if component == "DependencyInjection" else set())
            if extension and results["php"] != results["rust"]:
                raise RuntimeError("Integration test identities, assertion counts or skip states differ: " + component)
            status = "MATCH" if extension else "PHP"
            cases = len(results["php"])
            assertions = sum(int(row[2]) for row in results["php"])
            skipped = sum(row[3] for row in results["php"])
            print(f"{status}: {component}: {cases} cases, {assertions} assertions, {skipped} unchanged upstream skips", flush=True)
            if args.preload and os.getenv("GITHUB_STEP_SUMMARY"):
                with open(os.environ["GITHUB_STEP_SUMMARY"], "a") as summary:
                    print(f"- {component} ({status}) ran {cases:,} tests with {assertions:,} assertions and {skipped} expected skips.", file=summary)
    subprocess.run(guard, cwd=root, check=True)
    return 0


if __name__ == "__main__":
    try:
        sys.exit(main())
    except (OSError, ValueError, KeyError, RuntimeError, ET.ParseError, subprocess.SubprocessError) as error:
        print("Integration validation failed: " + str(error), file=sys.stderr)
        sys.exit(1)
