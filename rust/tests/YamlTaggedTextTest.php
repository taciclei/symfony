<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Tag\TaggedValue;
use Symfony\Component\Yaml\Yaml;

final class YamlTaggedTextTest extends TestCase
{
    #[DataProvider('refused')]
    public function testMarksInTheTextOfATaggedItem(string $text)
    {
        $this->expectException(ParseException::class);
        Yaml::parse($text, Yaml::PARSE_CUSTOM_TAGS);
    }

    public static function refused(): iterable
    {
        yield ['labels: [!label "release #2"]'];
        yield ['labels: [!label "abc[]"]'];
        yield ["labels: [!label 'abc[]']"];
        yield ['labels: [!label "a}"]'];
        yield ['labels: {a: !label "x #2"}'];
    }

    #[DataProvider('accepted')]
    public function testOtherTextsOfATaggedItem(string $text, array $expected)
    {
        self::assertEquals(['labels' => $expected], Yaml::parse($text, Yaml::PARSE_CUSTOM_TAGS));
    }

    public static function accepted(): iterable
    {
        yield ['labels: [!label "blue, green"]', [new TaggedValue('label', 'blue, green')]];
        yield ['labels: [!label "a: b"]', [new TaggedValue('label', 'a: b')]];
        yield ['labels: [!label "blue", !label \'green\', "#2 []"]', [new TaggedValue('label', 'blue'), new TaggedValue('label', 'green'), '#2 []']];
        yield ['labels: {a: !label "x-2"}', ['a' => new TaggedValue('label', 'x-2')]];
    }
}
