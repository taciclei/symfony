<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpFoundation\Session\Storage\Handler {
    function pdo_connection_event(string $name, mixed ...$arguments): void
    {
        if (!isset($GLOBALS['pdo_connection'])) {
            return;
        }
        $state = &$GLOBALS['pdo_connection'];
        $state['events'][] = [$name, $arguments];
        foreach (debug_backtrace() as $frame) {
            if ($frame['function'] === $state['target']) {
                $state['observed'] = true;
                $state['sensitive'] = ($state['sensitive'] ?? true) && end($frame['args']) instanceof \SensitiveParameterValue;
            }
        }
    }
    function preg_replace($pattern, $replacement, $subject, $limit = -1, &$count = null)
    {
        pdo_connection_event('rewrite', $subject);

        return ('preg_replace')($pattern, $replacement, $subject, $limit, $count);
    }
    function array_map($callback, $array, ...$arrays)
    {
        pdo_connection_event('decode', $array);

        return ('array_map')($callback, $array, ...$arrays);
    }
}

namespace {
    class PdoConnectionClient extends PDO
    {
        public mixed $mode = PDO::ERRMODE_EXCEPTION;
        public mixed $driver = 'sqlite';

        public function __construct()
        {
        }

        public function getAttribute(int $attribute): mixed
        {
            \Symfony\Component\HttpFoundation\Session\Storage\Handler\pdo_connection_event('attribute', $attribute);
            $value = PDO::ATTR_ERRMODE === $attribute ? $this->mode : $this->driver;

            return $value instanceof Closure ? $value() : $value;
        }
    }
    class PdoConnectionHandler extends Symfony\Component\HttpFoundation\Session\Storage\Handler\PdoSessionHandler
    {
        public function connection(): PDO
        {
            return $this->getConnection();
        }

        public function __isset(string $name): bool
        {
            \Symfony\Component\HttpFoundation\Session\Storage\Handler\pdo_connection_event('isset', $name);

            return false;
        }
    }
}
