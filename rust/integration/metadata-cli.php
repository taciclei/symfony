<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpFoundation\Session\Storage {
    function time()
    {
        metadata_record('time');
        if (str_starts_with($GLOBALS['mode'], 'operand-')) {
            $GLOBALS['data']['u'] = new \MetadataCliOperand();
            $GLOBALS['weak'] = \WeakReference::create($GLOBALS['data']['u']);
        }

        return match ($GLOBALS['mode']) {
            'time-float' => 130.5,
            'time-string' => '130',
            'time-prefix', 'warning-threshold', 'warning-throw' => '130tail',
            'time-invalid' => 'bad',
            'time-nan' => \NAN,
            'time-infinite' => \INF,
            'creation-float' => 130.5,
            'creation-object', 'creation-object-throw' => metadata_object(),
            default => 130,
        };
    }

    function ini_get($name)
    {
        throw new \LogicException('Must use the global INI function.');
    }
}

namespace {
    use Psr\Clock\ClockInterface;
    use Symfony\Component\HttpFoundation\Session\Storage\MetadataBag;

    require dirname(__DIR__).'/test-runtime/vendor/autoload.php';

    function metadata_record(string $name, mixed $value = null): void
    {
        $GLOBALS['calls'][] = [$name, $value];
        foreach (debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            if (str_starts_with($frame['function'], 'symfony_rust_metadata_')) {
                $GLOBALS['observed'] = true;
            }
        }
    }

    function metadata_object(): object
    {
        $value = new MetadataCliValue();
        $GLOBALS['weak'] = WeakReference::create($value);

        return $value;
    }

    function metadata_normalize(mixed $value): mixed
    {
        if (is_float($value) && !is_finite($value)) {
            return is_nan($value) ? 'NAN' : 'INF';
        }
        if (is_object($value)) {
            return $value::class;
        }

        return is_array($value) ? array_map(metadata_normalize(...), $value) : $value;
    }

    class MetadataCliBag extends MetadataBag
    {
        public function snapshot(): array
        {
            return $this->meta;
        }

        public function bind(array &$data): void
        {
            $this->meta = &$data;
        }
    }

    class MetadataCliMagic extends MetadataCliBag
    {
        public function __get(string $name): mixed
        {
            metadata_record('magic', [$name, $this->snapshot()]);
            if ('lifetime-rebind' === $GLOBALS['mode']) {
                $this->bind($GLOBALS['other']);
            }

            return 'lifetime-string' === $GLOBALS['mode'] ? '85' : 85;
        }
    }

    class MetadataCliValue
    {
        public function __destruct()
        {
            metadata_record('value-drop');
            if ('creation-object-throw' === $GLOBALS['mode']) {
                throw new RuntimeException('Value release failed.');
            }
        }
    }

    class MetadataCliOperand
    {
        public function __destruct()
        {
            metadata_record('operand-drop');
            $GLOBALS['bag']->__construct('changed', 500);
        }
    }

    class MetadataCliClock implements ClockInterface
    {
        public function now(): DateTimeImmutable
        {
            metadata_record('now');
            if ('clock-replace' === $GLOBALS['mode']) {
                $GLOBALS['bag']->__construct('changed', 60);
            }

            return new MetadataCliDate('@0');
        }

        public function __destruct()
        {
            metadata_record('clock-drop');
        }
    }

    class MetadataCliDate extends DateTimeImmutable
    {
        public function getTimestamp(): int
        {
            metadata_record('timestamp');

            return 200;
        }

        public function __destruct()
        {
            metadata_record('date-drop');
            if ('clock-date-drop' === $GLOBALS['mode']) {
                $GLOBALS['data']['u'] = 150;
            }
        }
    }

    $mode = $argv[1];
    $calls = $warnings = [];
    $observed = false;
    $weak = null;
    $error = null;
    $data = ['c' => 10, 'u' => 100, 'l' => 42];
    $other = ['other' => true];
    $creation = str_starts_with($mode, 'creation-') || str_starts_with($mode, 'lifetime-');
    $clock = str_starts_with($mode, 'clock-') ? new MetadataCliClock() : null;
    $class = str_starts_with($mode, 'lifetime-') ? MetadataCliMagic::class : MetadataCliBag::class;
    $bag = new $class('probe', 'clock-date-drop' === $mode ? 60 : 30, null, $clock);
    unset($clock);
    $bag->bind($data);
    if (str_starts_with($mode, 'lifetime-')) {
        Closure::bind(function () { unset($this->cookieLifetime); }, $bag, MetadataBag::class)();
    }
    if ('missing-updated' === $mode) {
        unset($data['u']);
    }
    if (in_array($mode, ['missing-clock', 'missing-threshold'], true)) {
        $property = 'missing-clock' === $mode ? 'clock' : 'updateThreshold';
        Closure::bind(function () use ($property) { unset($this->$property); }, $bag, MetadataBag::class)();
    }
    ini_set('zend.exception_ignore_args', 'operand-hidden' === $mode ? '1' : '0');
    $oldIni = ini_set('session.cookie_lifetime', '73');
    set_error_handler(static function ($level, $message) use (&$warnings, &$data, $mode) {
        $warnings[] = [$level, $message];
        if ('warning-threshold' === $mode) {
            $GLOBALS['bag']->__construct('changed', 31);
        }
        if ('warning-throw' === $mode) {
            throw new RuntimeException('Conversion failed.');
        }

        return true;
    });
    try {
        if ($creation) {
            $bag->stampNew();
        } else {
            $bag->initialize($data);
        }
    } catch (Throwable $exception) {
        $error = [$exception::class, $exception->getMessage(), $exception->getPrevious()?->getMessage()];
        foreach ($exception->getTrace() as $frame) {
            if (str_starts_with($frame['function'], 'symfony_rust_metadata_')) {
                $observed = true;
            }
        }
        unset($frame);
    }
    if (str_starts_with($mode, 'operand-')) {
        $data['u'] = 0;
    }
    $retained = $weak && null !== $weak->get();
    unset($exception);
    $released = !$weak || null === $weak->get();
    $last = new ReflectionProperty(MetadataBag::class, 'lastUsed');
    restore_error_handler();
    ini_set('session.cookie_lifetime', $oldIni);
    echo json_encode(metadata_normalize(['native' => extension_loaded('symfony_rust'), 'observed' => $observed, 'meta' => $bag->snapshot(), 'input' => $data, 'other' => $other, 'last' => $last->isInitialized($bag) ? $last->getValue($bag) : null, 'error' => $error, 'calls' => $calls, 'warnings' => $warnings, 'retained' => $retained, 'released' => $released]), \JSON_THROW_ON_ERROR);
}
