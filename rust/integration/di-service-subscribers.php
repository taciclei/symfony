<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Psr\Container\ContainerInterface;
use Symfony\Component\DependencyInjection\Compiler\ResolveServiceSubscribersPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Contracts\Service\ServiceProviderInterface;

use function symfony_rust_subscriber_plan as subscriberPlan;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$native = 'rust' === $argv[1];
if ($native !== extension_loaded('symfony_rust') || $native !== function_exists('symfony_rust_subscriber_plan')) {
    throw new LogicException('Unexpected subscriber backend.');
}

$pass = new ResolveServiceSubscribersPass();
$tag = 'container.service_subscriber.locator';
for ($i = 0; $i < 128; ++$i) {
    $builder = new ContainerBuilder();
    $id = 'local.'.$i;
    $reference = new Reference($i % 2 ? ContainerInterface::class : ServiceProviderInterface::class, 3);
    $root = $builder->register('root')->addTag($tag, ['id' => $id]);
    if ('callback' === $argv[2]) {
        $root->setArguments([new class($root) extends Reference {
            public function __construct(private Definition $definition)
            {
                parent::__construct('custom');
            }

            public function __toString(): string
            {
                $this->definition->setProperties(['late' => new Reference(ContainerInterface::class)]);

                return ServiceProviderInterface::class;
            }
        }]);
    } elseif ('method' === $argv[2]) {
        $root->addMethodCall('set', ['named' => $reference]);
    } else {
        $root->setArguments([4 => $reference, -1 => $reference, '02' => $reference]);
    }

    $pass->process($builder);
    $result = match ($argv[2]) {
        'callback' => [$root->getArgument(0), $root->getProperties()['late']],
        'method' => $root->getMethodCalls()[0][1],
        default => $root->getArguments(),
    };
    foreach ($result as $item) {
        if (!$item instanceof Reference || (string) $item !== $id || 1 !== $item->getInvalidBehavior()) {
            throw new LogicException('Unexpected subscriber replacement.');
        }
    }
    if ($root->hasTag($tag)) {
        throw new LogicException('Unconsumed subscriber tag.');
    }
}

if (!$native) {
    return;
}

$plain = new Definition('Example', ['002' => new Reference(ContainerInterface::class)]);
$plain->addMethodCall('set', [new Reference(ServiceProviderInterface::class)]);
$custom = new class extends Definition {
};

if ('007' !== subscriberPlan(['007' => $plain], null) || true !== subscriberPlan($plain, '0')
    || [['002'], null, [[0]]] !== subscriberPlan($plain, 'local')
    || null !== subscriberPlan($custom, null) || null !== subscriberPlan([1], null)
    || null !== subscriberPlan($plain, []) || null !== subscriberPlan([$root->addTag($tag)], null)
) {
    throw new LogicException('Unexpected native subscriber plan.');
}
