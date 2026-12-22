<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\ArrayNode;
use Symfony\Component\Config\Definition\VariableNode;

final class ConfigLifetimeTest extends TestCase
{
    public function testFinalizationReleasesEarlierValuesBeforeTheNextChild()
    {
        $events = new ArrayObject();
        $node = $this->node($events);

        self::assertSame(['first' => 1, 'second' => 2], $node->finalizeTemporary($events));
        self::assertSame(['finalize.first', 'release.first', 'finalize.second', 'release.second'], $events->getArrayCopy());
    }

    public function testMergeReleasesEarlierValuesBeforeTheNextChild()
    {
        $events = new ArrayObject();
        $node = $this->node($events);

        self::assertSame(['first' => 1, 'second' => 2], $node->mergeTemporary($events));
        self::assertSame(['merge.first', 'release.first', 'merge.second', 'release.second'], $events->getArrayCopy());
    }

    public function testXmlReleasesDiscardedSingularsInRuleOrder()
    {
        $events = new ArrayObject();
        $node = $this->node($events);
        $node->setXmlRemappings([['first', 'items'], ['second', 'entries']]);

        self::assertSame(['items' => [], 'entries' => []], $node->remapTemporary($events));
        self::assertSame(['release.first', 'release.second'], $events->getArrayCopy());
    }

    public function testEmptyPropertiesAreReadOnce()
    {
        $node = new class('root') extends ArrayNode {
            public int $reads = 0;

            protected array $children = [] {
                get {
                    ++$this->reads;

                    return $this->children;
                }
            }

            protected array $xmlRemappings = [] {
                get {
                    ++$this->reads;

                    return $this->xmlRemappings;
                }
            }

            public function visit(array $input): array
            {
                return $this->finalizeValue($this->remapXml($input));
            }
        };
        $value = new stdClass();
        self::assertSame(['entry' => $value], $node->visit(['entry' => $value]));
        self::assertSame(2, $node->reads);
    }

    private function node(ArrayObject $events): ConfigLifetimeNode
    {
        $node = new ConfigLifetimeNode('root');
        foreach (['first', 'second'] as $key) {
            $node->addChild(new class($key, $events) extends VariableNode {
                public function __construct(string $key, private ArrayObject $events)
                {
                    parent::__construct($key);
                }

                protected function finalizeValue(mixed $value): mixed
                {
                    $this->events[] = 'finalize.'.$this->getName();

                    return 'first' === $this->getName() ? 1 : 2;
                }

                protected function mergeValues(mixed $leftSide, mixed $rightSide): mixed
                {
                    $this->events[] = 'merge.'.$this->getName();

                    return $rightSide;
                }
            });
        }

        return $node;
    }
}

final class ConfigLifetimeMarker
{
    public function __construct(private ArrayObject $events, private string $name)
    {
    }

    public function __destruct()
    {
        $this->events[] = 'release.'.$this->name;
    }
}

final class ConfigLifetimeNode extends ArrayNode
{
    public function finalizeTemporary(ArrayObject $events): array
    {
        return $this->finalizeValue(['first' => new ConfigLifetimeMarker($events, 'first'), 'second' => new ConfigLifetimeMarker($events, 'second')]);
    }

    public function mergeTemporary(ArrayObject $events): array
    {
        return $this->mergeValues(['first' => new ConfigLifetimeMarker($events, 'first'), 'second' => new ConfigLifetimeMarker($events, 'second')], ['first' => 1, 'second' => 2]);
    }

    public function remapTemporary(ArrayObject $events): array
    {
        return $this->remapXml(['second' => new ConfigLifetimeMarker($events, 'second'), 'first' => new ConfigLifetimeMarker($events, 'first'), 'items' => [], 'entries' => []]);
    }
}
