<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpFoundation\Session {
    function method_exists(&$bag, $name)
    {
        session_record('exists');
        if ('exists-replace' === $GLOBALS['mode']) {
            $bag = new \SessionCliWrapper();
        }
        if ('exists-false' === $GLOBALS['mode']) {
            return false;
        }
        if ('exists-throw' === $GLOBALS['mode']) {
            throw new \RuntimeException('Existence failed.');
        }
        if ('exists-object' === $GLOBALS['mode']) {
            return new \SessionCliResult();
        }

        return ('method_exists')($bag, $name);
    }
}

namespace {
    use Symfony\Component\HttpFoundation\Session\Attribute\AttributeBag;
    use Symfony\Component\HttpFoundation\Session\Session;
    use Symfony\Component\HttpFoundation\Session\SessionBagInterface;
    use Symfony\Component\HttpFoundation\Session\Storage\MetadataBag;
    use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

    require dirname(__DIR__).'/test-runtime/vendor/autoload.php';

    function session_record(string $name, mixed $value = null): void
    {
        $GLOBALS['calls'][] = [$name, $value];
        foreach (debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            if (str_starts_with($frame['function'], 'symfony_rust_session_')) {
                $GLOBALS['observed'] = true;
            }
        }
    }

    class SessionCli extends Session
    {
        public function isStarted(): bool
        {
            session_record('started');

            return true;
        }
    }

    class SessionCliMagic extends SessionCli
    {
        public function __get(string $name): mixed
        {
            session_record('magic', $name);

            return 'data' === $name ? [[], [true]] : new SessionCliAttribute();
        }
    }

    class SessionCliAttribute extends AttributeBag
    {
        public function reportChangesWithoutSet(): void
        {
            session_record('attribute-report');
        }

        public function __destruct()
        {
            session_record('attribute-drop');
        }
    }

    class SessionCliStorage extends MockArraySessionStorage
    {
        public function getMetadataBag(): MetadataBag
        {
            session_record('metadata');

            return parent::getMetadataBag();
        }

        public function save(): void
        {
            session_record('save');
        }

        public function getBag(string $name): SessionBagInterface
        {
            session_record('lookup', $name);
            $bag = match ($GLOBALS['mode']) {
                'private-unwrap' => new SessionCliPrivate(),
                default => new SessionCliWrapper(),
            };
            $GLOBALS['weak'] = WeakReference::create($bag);

            return $bag;
        }
    }

    class SessionCliWrapper extends AttributeBag
    {
        public function getBag(): mixed
        {
            session_record('unwrap');
            if ('unwrap-throw' === $GLOBALS['mode']) {
                throw new RuntimeException('Unwrap failed.');
            }

            return 'unwrap-invalid' === $GLOBALS['mode'] ? new stdClass() : new AttributeBag();
        }

        public function __destruct()
        {
            session_record('wrapper-drop');
        }
    }

    class SessionCliPrivate extends AttributeBag
    {
        private function getBag(): SessionBagInterface
        {
            throw new LogicException('Must not run.');
        }

        public function __destruct()
        {
            session_record('wrapper-drop');
        }
    }

    class SessionCliResult
    {
        public function __destruct()
        {
            session_record('result-drop');
            if ('report-result-throw' === $GLOBALS['mode']) {
                throw new RuntimeException('Result release failed.');
            }
        }
    }

    $mode = $argv[1];
    $calls = $warnings = [];
    $observed = false;
    $weak = null;
    $result = $error = null;
    ini_set('zend.exception_ignore_args', '0');
    set_error_handler(static function ($level, $message) use (&$warnings) {
        $warnings[] = [$level, $message];

        return true;
    });
    $reporter = static function () use (&$session, $mode) {
        session_record('report', [$session->getUsageIndex(), func_num_args()]);
        if ('report-throw' === $mode) {
            throw new RuntimeException('Report failed.');
        }

        return new SessionCliResult();
    };
    $class = str_starts_with($mode, 'magic-') ? SessionCliMagic::class : SessionCli::class;
    $session = new $class(new SessionCliStorage(), null, null, $reporter);
    $calls = [];
    $index = &$session->getUsageIndex();
    if (str_starts_with($mode, 'overflow-')) {
        $index = \PHP_INT_MAX;
    }
    if (str_starts_with($mode, 'missing-') || str_starts_with($mode, 'magic-')) {
        $property = match ($mode) {
            'missing-data', 'magic-data' => 'data',
            'missing-attribute', 'magic-attribute' => 'attributeBag',
            'missing-reporter' => 'usageReporter',
            'missing-index' => 'usageIndex',
            default => 'storage',
        };
        Closure::bind(function () use ($property) { unset($this->$property); }, $session, Session::class)();
    }
    try {
        if (str_contains($mode, 'attribute')) {
            $session->save();
            $result = true;
        } elseif (str_contains($mode, 'unwrap') || str_starts_with($mode, 'exists-')) {
            $result = $session->getBag('probe');
            $result = $result::class;
        } elseif (str_contains($mode, 'data') || 'overflow-empty' === $mode) {
            $result = $session->isEmpty();
        } else {
            $result = $session->getMetadataBag() instanceof MetadataBag;
        }
    } catch (Throwable $exception) {
        $error = [$exception::class, $exception->getMessage()];
        foreach ($exception->getTrace() as $frame) {
            if (str_starts_with($frame['function'], 'symfony_rust_session_')) {
                $observed = true;
            }
        }
    }
    $retained = $weak && null !== $weak->get();
    unset($exception);
    $released = !$weak || null === $weak->get();
    restore_error_handler();
    echo json_encode(['native' => extension_loaded('symfony_rust'), 'observed' => $observed, 'result' => $result, 'error' => $error, 'index' => $index, 'calls' => $calls, 'warnings' => $warnings, 'retained' => $retained, 'released' => $released], \JSON_THROW_ON_ERROR);
}
