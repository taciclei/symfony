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

$plain = new class extends Container {
    public function __construct()
    {
        parent::__construct();

        $this->services['id'] = $this;
    }
};
$hooked = new class extends Container {
    public string $trace = '';
    protected array $services {
        &get {
            $this->trace .= 's';

            return $this->services;
        }
    }
    protected array $aliases {
        &get {
            $this->trace .= 'a';

            return $this->aliases;
        }
    }
    protected array $factories {
        &get {
            $this->trace .= 'f';

            return $this->factories;
        }
    }

    public function __construct()
    {
        parent::__construct();

        $this->services = [];
        $this->aliases = ['id' => 'target'];
        $this->factories = ['target' => static fn ($container, $id) => 'target' === $id ? $container : null];
    }
};
$magic = new class extends Container {
    public string $trace = '';
    private int $reads = 0;

    public function __construct()
    {
        parent::__construct();
        unset($this->services, $this->aliases);
    }

    public function __isset($name): bool
    {
        $this->trace .= '?'.$name;

        return true;
    }

    public function __get($name): array
    {
        $this->trace .= '!'.$name;
        if ('aliases' === $name) {
            return [];
        }

        return ++$this->reads % 2 ? [] : ['id' => $this];
    }
};

for ($i = 0; $i < 4096; ++$i) {
    $hooked->trace = $magic->trace = '';
    if ($plain !== $plain->get('id') || $hooked !== $hooked->get('id') || 'sasf' !== $hooked->trace
        || $magic !== $magic->get('id') || '?services!services?aliases!aliases?services!services' !== $magic->trace) {
        throw new LogicException('Container::get() changed property access order at iteration '.$i);
    }
}
