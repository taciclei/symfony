<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpFoundation;

function acceptHeaderProbe(string $call, mixed $value = null): void
{
    $GLOBALS['calls'][] = [$call, $value];
    foreach (debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
        if ($GLOBALS['target'] === $frame['function']) {
            $GLOBALS['observed'] = true;
        }
    }
}
function uasort(array &$values, callable $compare): bool
{
    acceptHeaderProbe('sort', array_keys($values));

    return ('uasort')($values, $compare);
}
function usort(array &$values, callable $compare): bool
{
    acceptHeaderProbe('select', array_keys($values));

    return ('usort')($values, $compare);
}
function ksort(array &$values, int $flags = \SORT_REGULAR): bool
{
    acceptHeaderProbe('keys', array_keys($values));

    return ('ksort')($values, $flags);
}
function array_change_key_case(array $values, int $case = \CASE_LOWER): array
{
    acceptHeaderProbe('params', array_keys($values));

    return ('array_change_key_case')($values, $case);
}
function array_shift(array &$parts): mixed
{
    acceptHeaderProbe('shift', $parts[0] ?? null);
    if ('factory-failure' === $GLOBALS['mode'] && 'b' === ($parts[0][0] ?? null)) {
        throw new \RuntimeException('Shift failed.');
    }

    return ('array_shift')($parts);
}
function preg_match(string $pattern, string $value, &$matches = null, int $flags = 0, int $offset = 0): int|false
{
    acceptHeaderProbe('match', $value);

    return ('preg_match')($pattern, $value, $matches, $flags, $offset);
}

require \dirname(__DIR__, 2).'/vendor/autoload.php';
$mode = $argv[1];
$calls = $warnings = [];
$observed = false;
$target = 'symfony_rust_accept_header_'.(str_starts_with($mode, 'sort-') ? 'sort' : (str_starts_with($mode, 'factory-') ? 'parse' : (str_starts_with($mode, 'filter-') ? 'filter' : (str_starts_with($mode, 'canonical-') ? 'canonical' : 'get'))));
set_error_handler(static function ($level, $message) use (&$warnings): bool {
    $warnings[] = [$level, str_contains($message, 'Array to string') ? 'array' : 'pattern'];
    acceptHeaderProbe('warning');

    return true;
});
$result = $error = null;
try {
    if (str_starts_with($mode, 'sort-')) {
        $header = new AcceptHeader([]);
        $items = [];
        foreach (['a' => \NAN, 'b' => 0.5, 'c' => \INF, 'd' => -\INF, 'e' => 0.5] as $name => $quality) {
            $items[] = new class($name, $quality, $header) extends AcceptHeaderItem {
                public bool $changed = false;

                public function __construct(public string $name, float $quality, public AcceptHeader $header)
                {
                    parent::__construct($name);
                    $this->setQuality($quality);
                }

                public function getQuality(): float
                {
                    acceptHeaderProbe('quality', $this->name);
                    if ('b' === $this->name && !$this->changed) {
                        $this->changed = true;
                        if ('sort-reentrant' === $GLOBALS['mode']) {
                            $this->header->add(new AcceptHeaderItem('new'));
                        }
                        if ('sort-failure' === $GLOBALS['mode']) {
                            throw new \RuntimeException('Compare failed.');
                        }
                    }

                    return parent::getQuality();
                }

                public function getIndex(): int
                {
                    acceptHeaderProbe('index', $this->name);

                    return parent::getIndex();
                }
            };
        }
        $header->__construct($items);
        $calls = [];
        $observed = false;
        try {
            $header->all();
        } finally {
            $result = [array_keys((new \ReflectionProperty(AcceptHeader::class, 'items'))->getValue($header)), (new \ReflectionProperty(AcceptHeader::class, 'sorted'))->getValue($header)];
        }
    } elseif (str_starts_with($mode, 'factory-')) {
        $header = AcceptHeader::fromString('a;x=1,b;y=2');
        $result = array_map(static fn ($item) => [$item->getValue(), $item->getAttributes(), $item->getIndex()], array_values((new \ReflectionProperty(AcceptHeader::class, 'items'))->getValue($header)));
    } elseif (str_starts_with($mode, 'filter-')) {
        $header = new AcceptHeader([new AcceptHeaderItem('text/plain'), new AcceptHeaderItem('text/html')]);
        $calls = [];
        $observed = false;
        if ('filter-limit' === $mode) {
            ini_set('pcre.jit', '0');
            ini_set('pcre.backtrack_limit', '0');
        }
        $result = array_keys($header->filter('filter-invalid' === $mode ? '[' : '/text/')->all());
    } elseif (str_starts_with($mode, 'canonical-')) {
        $item = new AcceptHeaderItem('x');
        (new \ReflectionProperty(AcceptHeaderItem::class, 'attributes'))->setValue($item, ['B' => 'a b', 'a' => 'canonical-array' === $mode ? [] : 'c;d']);
        if ('canonical-limit' === $mode) {
            ini_set('pcre.jit', '0');
            ini_set('pcre.backtrack_limit', '0');
        }
        $result = (new \ReflectionMethod(AcceptHeader::class, 'getCanonicalKey'))->invoke(new AcceptHeader([]), $item);
    } else {
        $header = AcceptHeader::fromString('get-tie' === $mode ? 'text/plain;a=1;q=0.5,text/plain;b=1;q=0.5' : '*/plain;q=0.8, text/*;a=1;q=0.9, text/plain;q=0.1');
        $calls = [];
        $observed = false;
        $item = $header->get('get-exact' === $mode ? 'text/plain;q=0' : ('get-tie' === $mode ? 'text/plain;a=1;b=1;extra=2' : 'text/plain;a=1;extra=2'));
        $result = [$item->getValue(), $item->getQuality(), $item->getIndex()];
    }
} catch (\Throwable $exception) {
    $error = [$exception::class, $exception->getMessage()];
}
restore_error_handler();
echo json_encode(['native' => \extension_loaded('symfony_rust'), 'observed' => $observed, 'result' => $result, 'error' => $error, 'calls' => $calls, 'warnings' => $warnings, 'pcre' => preg_last_error()], \JSON_THROW_ON_ERROR);
