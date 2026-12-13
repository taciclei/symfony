<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpFoundation\Session\Attribute;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

function attributeProbe(string $name, mixed $value = null): void
{
    $GLOBALS['calls'][] = [$name, $value];
    foreach (debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
        if ($GLOBALS['target'] === $frame['function']) {
            $GLOBALS['observed'] = true;
        }
    }
}

function deepclone_to_array(mixed $value): mixed
{
    $number = \is_object($value) ? $value->number : $value;
    attributeProbe('encode', $number);
    $mode = $GLOBALS['mode'];
    if (\in_array($mode, ['payload-refusal', 'debug-get-cached-null'], true)) {
        throw new \DeepClone\NotInstantiableException('Cannot clone.');
    }
    if ('payload-throw' === $mode || 'replace-serialize-failure' === $mode && 2 === $number) {
        throw new \LogicException('Encoding failed.');
    }
    if (\in_array($mode, ['clone-invalid-payload', 'payload-invalid'], true)) {
        return false;
    }
    if ('clone-null-value' === $mode) {
        return ['value' => null];
    }
    if (\in_array($mode, ['clone-inline', 'payload-static-array'], true)) {
        return ['value' => $value];
    }
    if (\in_array($mode, ['debug-all-snapshot', 'isolated-all-live'], true) && 1 === $number) {
        $GLOBALS['data']['second'] = (object) ['number' => 3];
        $GLOBALS['data']['added'] = 4;
    }
    if ('report-equal' === $mode) {
        return ['graph' => (object) ['number' => 1]];
    }
    if ('report-lifetime' === $mode) {
        return ['graph' => new AttributeCliToken('fresh')];
    }

    return ['graph' => $number];
}

function deepclone_from_array(array $payload): object
{
    attributeProbe('decode', $payload);

    return (object) ['number' => $payload['graph']];
}

function array_replace(array $left, array $right): mixed
{
    attributeProbe('merge', [array_keys($left), array_keys($right)]);

    return 'clear-merge-hook' === $GLOBALS['mode'] ? 'from-hook' : ('array_replace')($left, $right);
}

function serialize(mixed $value): string
{
    $graph = $value['graph'] ?? null;
    attributeProbe('serialize', $graph instanceof AttributeCliToken ? $graph->label : $graph);
    if ('report-serialize-throw' === $GLOBALS['mode'] && 1 === $graph) {
        throw new \LogicException('Serialization failed.');
    }

    return ('serialize')($value);
}

function trigger_deprecation(string $package, string $version, string $message, mixed ...$arguments): void
{
    attributeProbe('deprecate', [$package, $version, $message, $arguments]);
    if ('report-lifetime' === $GLOBALS['mode']) {
        (new \ReflectionProperty(AttributeBag::class, 'payloads'))->setValue($GLOBALS['bag'], []);
        $GLOBALS['data'] = [];
        throw new \RuntimeException('Report failed.');
    }
    if ('report-throw' === $GLOBALS['mode'] && $GLOBALS['throw']) {
        $GLOBALS['throw'] = false;
        throw new \RuntimeException('Report failed.');
    }
}

class AttributeCliToken
{
    public function __construct(public string $label)
    {
    }

    public function __destruct()
    {
        attributeProbe('drop', $this->label);
    }
}

$mode = $argv[1];
$calls = [];
$observed = false;
$data = [];
$throw = true;
$target = 'symfony_rust_attribute_'.match (true) {
    str_starts_with($mode, 'clone-') => 'clone',
    str_starts_with($mode, 'payload-') => 'payload',
    str_starts_with($mode, 'report-') => 'report',
    str_starts_with($mode, 'replace-') => 'replace',
    'clear-merge-hook' === $mode => 'clear',
    str_contains($mode, '-all-') => 'all',
    default => 'get',
};
$bag = new AttributeBag('storage', 'isolated-all-live' === $mode || 'replace-serialize-failure' === $mode, true);
$bag->initialize($data);
$result = $error = null;
try {
    if (str_starts_with($mode, 'clone-')) {
        $input = 'clone-inline' === $mode ? ['x' => 1] : (object) ['number' => 2];
        $result = (new \ReflectionMethod(AttributeBag::class, 'deepClone'))->invoke(null, $input);
    } elseif (str_starts_with($mode, 'payload-')) {
        $input = match ($mode) {
            'payload-scalar' => 3, 'payload-static-array' => ['x' => 1], default => (object) ['number' => 2],
        };
        $result = (new \ReflectionMethod(AttributeBag::class, 'getPayload'))->invoke(null, $input);
    } elseif ('debug-get-cached-null' === $mode) {
        $data = ['item' => (object) ['number' => 1]];
        $result = [$bag->get('item'), $bag->get('item')];
    } elseif (str_contains($mode, '-all-')) {
        $data = ['first' => (object) ['number' => 1], 'second' => (object) ['number' => 2]];
        $result = $bag->all();
    } elseif ('replace-serialize-failure' === $mode) {
        $bag->replace(['first' => (object) ['number' => 1], 'second' => (object) ['number' => 2], 'last' => 3]);
    } elseif ('clear-merge-hook' === $mode) {
        $data = ['item' => 1];
        (new \ReflectionProperty(AttributeBag::class, 'isolatedValues'))->setValue($bag, ['item' => 2]);
        $result = $bag->clear();
    } else {
        $data = ['item' => (object) ['number' => 2], 'null' => (object) ['number' => 3]];
        $old = match ($mode) {
            'report-equal' => (object) ['number' => 1], 'report-lifetime' => new AttributeCliToken('old'), default => 1,
        };
        $payloads = 'report-null-missing' === $mode ? ['null' => null, 'missing' => ['graph' => 1]] : ['item' => ['graph' => $old]];
        (new \ReflectionProperty(AttributeBag::class, 'payloads'))->setValue($bag, $payloads);
        unset($old, $payloads);
        $bag->reportChangesWithoutSet();
        if ('report-change' === $mode) {
            $bag->reportChangesWithoutSet();
        }
    }
} catch (\Throwable $exception) {
    $error = [$exception::class, $exception->getMessage()];
    if ('report-throw' === $mode) {
        $bag->reportChangesWithoutSet();
    }
}
echo json_encode(['native' => \extension_loaded('symfony_rust'), 'observed' => $observed, 'result' => $result, 'error' => $error, 'data' => $data, 'isolated' => (new \ReflectionProperty(AttributeBag::class, 'isolatedValues'))->getValue($bag), 'payloads' => (new \ReflectionProperty(AttributeBag::class, 'payloads'))->getValue($bag), 'calls' => $calls], \JSON_THROW_ON_ERROR);
