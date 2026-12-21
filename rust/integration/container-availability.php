<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\DependencyInjection\Container;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$hooked = new class extends Container {
    public string $trace = '';

    protected array $aliases {
        &get {
            $this->trace .= 'a';

            return $this->aliases;
        }
    }

    protected array $services {
        get {
            $this->trace .= 's';

            return $this->services;
        }
    }

    protected array $fileMap {
        get {
            $this->trace .= 'f';

            return $this->fileMap;
        }
    }

    protected array $methodMap {
        get {
            $this->trace .= 'm';

            return $this->methodMap;
        }
    }

    public function __construct()
    {
        parent::__construct();

        $this->aliases = ['alias' => 'deferred'];
        $this->services = [];
        $this->fileMap = [];
        $this->methodMap = ['deferred' => 'neverCalled'];
    }
};
$magic = new class extends Container {
    public string $trace = '';

    public function __construct()
    {
        parent::__construct();

        unset($this->aliases);
        $this->services['active'] = new stdClass();
    }

    public function __isset(string $name): bool
    {
        $this->trace .= 'i';

        return 'aliases' === $name;
    }

    public function __get(string $name): array
    {
        $this->trace .= 'g';

        return ['alias' => 'active'];
    }
};

$plain = new Container();
$plain->set('alias', new stdClass());
$cases = [
    [$plain, true, true, ''],
    [$hooked, true, false, 'aasfmaas'],
    [$magic, true, true, 'iggigg'],
];

// The tracing JIT must not reuse a plain offset for a different receiver.
for ($i = 0; $i < 4096; ++$i) {
    foreach ($cases as [$container, $has, $initialized, $trace]) {
        if ($container !== $plain) {
            $container->trace = '';
        }
        if ($has !== $container->has('alias') || $initialized !== $container->initialized('alias')) {
            throw new RuntimeException('Unexpected availability for '.$container::class);
        }
        if ($container !== $plain && $trace !== $container->trace) {
            throw new RuntimeException('Unexpected read order for '.$container::class.': '.$container->trace);
        }
    }
}
