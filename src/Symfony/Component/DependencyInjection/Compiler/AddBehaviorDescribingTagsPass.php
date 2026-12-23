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

use function array_merge as globalMerge;
use function array_unique as globalUnique;
use function symfony_rust_behavior_tags as behaviorTags;

/**
 * This pass allows bundles to extend the list of behavior-describing tags.
 *
 * @author Nicolas Grekas <p@tchwork.com>
 */
class AddBehaviorDescribingTagsPass implements CompilerPassInterface
{
    private const DEFAULT_TAGS = [
        'proxy',
        'container.do_not_inline',
        'container.service_locator',
        'container.service_subscriber',
        'container.service_subscriber.locator',
        'container.decoration_order',
    ];

    /**
     * @param list<string> $tags
     */
    public function __construct(
        private array $tags = [],
    ) {
    }

    public function process(ContainerBuilder $container): void
    {
        $tags = $container->hasParameter('container.behavior_describing_tags') ? $container->getParameter('container.behavior_describing_tags') : self::DEFAULT_TAGS;

        if (\extension_loaded('symfony_rust') && \function_exists('symfony_rust_behavior_tags')) {
            $merged = behaviorTags($tags, $this->tags);
            if (false === $merged) {
                // A late namespace declaration cannot redirect a previously bound call.
                $merged = globalUnique(globalMerge($tags, $this->tags));
            }
        }

        $container->setParameter('container.behavior_describing_tags', $merged ?? array_unique(array_merge($tags, $this->tags)));
    }
}
