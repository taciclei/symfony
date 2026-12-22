<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\DependencyInjection\Compiler;

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Contracts\Service\ServiceSubscriberInterface;

use function preg_match as originalMatch;
use function preg_replace as originalReplace;
use function symfony_rust_subscriber_name as subscriberName;
use function symfony_rust_subscriber_type as subscriberType;
use function symfony_rust_subscriber_walk as subscriberWalk;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

function installSubscriberFunctions(): void
{
    function preg_match(string $pattern, string $subject, &$matches = null, int $flags = 0, int $offset = 0): int|false
    {
        if (str_contains($pattern, '(?<cn>')) {
            ++$GLOBALS['typeCalls'];
        }

        return originalMatch($pattern, $subject, $matches, $flags, $offset);
    }

    function preg_replace($pattern, $replacement, $subject, int $limit = -1, &$count = null)
    {
        if ('sale.price' === $subject) {
            ++$GLOBALS['nameCalls'];

            return 'custom';
        }

        return originalReplace($pattern, $replacement, $subject, $limit, $count);
    }
}

final class PriceSubscriber implements ServiceSubscriberInterface
{
    public static function getSubscribedServices(): array
    {
        return ['Reader', 'sale.price' => '?Price', 'Source|Cache'];
    }
}

$native = 'rust' === $argv[1];
if ($native !== \extension_loaded('symfony_rust') || $native !== \function_exists('symfony_rust_subscriber_type')
    || $native !== \function_exists('symfony_rust_subscriber_name') || $native !== \function_exists('symfony_rust_subscriber_walk')
) {
    throw new \LogicException('Unexpected subscriber registration backend.');
}

$typeCalls = $nameCalls = 0;
$pass = new RegisterServiceSubscribersPass();
for ($i = 0; $i < 128; ++$i) {
    if (('early' === $argv[2] && 0 === $i) || ('late' === $argv[2] && 64 === $i)) {
        installSubscriberFunctions();
    }

    $builder = new ContainerBuilder();
    $builder->setAlias('Price $custom', 'price');
    $builder->setAlias('Price $salePrice', 'price');
    $root = $builder->register('shop', PriceSubscriber::class)->addTag('container.service_subscriber');
    $pass->process($builder);
    $id = $root->getTag('container.service_subscriber.locator')[0]['id'];
    $prototype = $builder->getDefinition($id)->getFactory()[0];
    $map = $builder->getDefinition((string) $prototype)->getArgument(0);
    $price = $map['sale.price']->getValues()[0];
    if (3 !== $price->getInvalidBehavior() || 'Price' !== $price->getType()
        || ('early' === $argv[2] ? 'custom' : 'salePrice') !== $price->getName()
    ) {
        throw new \LogicException('Unexpected subscriber registration.');
    }
}
if (('early' === $argv[2] ? 384 : 0) !== $typeCalls || ('early' === $argv[2] ? 128 : 0) !== $nameCalls) {
    throw new \LogicException('Unexpected subscriber function calls.');
}

if (!$native) {
    return;
}

$plain = new Definition();
if ('002' !== subscriberWalk(['002' => $plain]) || null !== subscriberWalk([$root])
    || null !== subscriberWalk(new class extends Definition {
    }) || null !== subscriberType([]) || null !== subscriberName(false)
    || false === subscriberType('?Left|Right') || true === subscriberType('A&B|C')
) {
    throw new \LogicException('Unexpected registration plan.');
}
