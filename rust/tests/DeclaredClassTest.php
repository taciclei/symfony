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
use Symfony\Component\Config\FileLocator;
use Symfony\Component\Routing\Loader\AttributeClassLoader;
use Symfony\Component\Routing\Loader\AttributeFileLoader;

final class DeclaredClassTest extends TestCase
{
    #[DataProvider('files')]
    public function testFindsTheDeclaredClass(string $code, string|false $expected)
    {
        $file = tempnam(sys_get_temp_dir(), 'class');
        file_put_contents($file, $code);

        try {
            $loader = new AttributeFileLoader(new FileLocator(), $this->createStub(AttributeClassLoader::class));
            self::assertSame($expected, (new \ReflectionMethod($loader, 'findClass'))->invoke($loader, $file));
        } finally {
            unlink($file);
        }
    }

    public static function files(): iterable
    {
        yield 'class' => ["<?php\nnamespace A\\B;\nclass C {}", 'A\B\C'];
        yield 'modifiers and parents' => ["<?php\nnamespace A;\nfinal readonly class C extends D {}", 'A\C'];
        yield 'braces' => ["<?php\nnamespace A { class C implements D {} }", 'A\C'];
        yield 'comments' => ["<?php\n// class X {}\n# class Y {}\n/* class Z {} */\nnamespace A;\nclass /* a */ C {}", 'A\C'];
        yield 'text' => ["<?php\nnamespace A;\n#[B('class X {}', \"class Y {}\")]\nclass C {}", 'A\C'];
        yield 'class constant and named argument' => ["<?php\nnamespace A;\n#[B(D::class, class: 'E')]\nclass C {}", 'A\C'];
        yield 'anonymous class first' => ["<?php\nnamespace A;\nreturn new class {}; class C {}", 'A\C'];
        yield 'variables first' => ["<?php\nnamespace A;\n\$a = \"{\$b}\";\nclass C {}", 'A\C'];
        yield 'closing tag in a comment' => ["<?php\nnamespace A;\n// ?> class X {} <?php\nclass C {}", 'A\C'];
        yield 'no namespace' => ["<?php\nclass C {}", '\C'];
        yield 'interface' => ["<?php\nnamespace A;\ninterface C {}", false];
        yield 'enum' => ["<?php\nnamespace A;\nenum C {}", false];
        yield 'function' => ["<?php\nnamespace A;\nfunction c() {}", false];
    }
}
