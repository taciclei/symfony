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
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Exception\LogicException as NoNormalizer;
use Symfony\Component\Serializer\Exception\NotNormalizableValueException;
use Symfony\Component\Serializer\Normalizer\DateTimeNormalizer;
use Symfony\Component\Serializer\Serializer;

final class UnsupportedObjectTest extends TestCase
{
    public function testASerializerWithoutNormalizersKeepsItsError()
    {
        $serializer = new Serializer([], [new JsonEncoder()]);
        for ($i = 0; $i < 3; ++$i) {
            foreach (['normalize', 'serialize'] as $method) {
                try {
                    $serializer->$method([1, new stdClass()], 'json');
                    self::fail('This serializer has no normalizer.');
                } catch (NoNormalizer $e) {
                    self::assertSame('You must register at least one normalizer to be able to normalize objects.', $e->getMessage());
                }
            }
        }
    }

    public function testTheErrorHasTheNameOfTheClass()
    {
        // The name of a class can have any byte.
        eval("class Unsupported\xe9 {}");
        $serializer = new Serializer([new DateTimeNormalizer()]);
        foreach (["Unsupported\xe9", 'class@anonymous'] as $name) {
            $object = 'class@anonymous' === $name ? new class {} : new $name();
            for ($i = 0; $i < 3; ++$i) {
                try {
                    $serializer->normalize([1, $object]);
                    self::fail('No normalizer supports this object.');
                } catch (NotNormalizableValueException $e) {
                    self::assertSame('Could not normalize object of type "'.$name.'", no supporting normalizer found.', $e->getMessage());
                }
            }
        }
    }
}
