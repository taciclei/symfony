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
use Symfony\Component\Config\Resource\ReflectionClassResource;

final class ConfigClassFilesTest extends TestCase
{
    private string $root;
    private string $id;

    protected function setUp(): void
    {
        $this->id = 'F'.bin2hex(random_bytes(6));
        $this->root = realpath(sys_get_temp_dir()).'/sf-class-files-'.$this->id;
        mkdir($this->root.'/vendor', recursive: true);
        foreach ([
            'vendor/Base' => 'interface %sBase {}',
            'vendors' => 'trait %sInner {}',
            'Contract' => 'interface %sContract extends %1$sBase, Countable {}',
            'Helper' => 'trait %sHelper { use %1$sInner; }',
            'Gone' => 'abstract class %sGone { use %1$sInner; }',
            'Child' => 'class %sChild extends %1$sGone implements %1$sContract { use %1$sHelper; public function count(): int { return 0; } }',
        ] as $name => $code) {
            file_put_contents($this->root."/$name.php", "<?php\n".sprintf($code, $this->id));
            require $this->root."/$name.php";
        }
        unlink($this->root.'/Gone.php');
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), glob($this->root.'/{,vendor/}*.php', \GLOB_BRACE));
        rmdir($this->root.'/vendor');
        rmdir($this->root);
    }

    public function testFilesFollowInterfacesParentsAndTraits()
    {
        $all = ['vendor/Base', 'Contract', 'Child', 'Helper', 'vendors'];
        self::assertSame($all, $this->files([]));
        // A sibling whose name starts like the vendor directory is kept.
        self::assertSame(['Contract', 'Child', 'Helper', 'vendors'], $this->files([$this->root.'/vendor']));
        self::assertSame([], $this->files([$this->root]));
    }

    public function testInternalAndEvaluatedClassesHaveNoFile()
    {
        self::assertSame([], $this->files([], ArrayObject::class));
        eval("final class {$this->id}Evaluated extends ArrayObject {}");
        self::assertSame([], $this->files([], $this->id.'Evaluated'));
    }

    private function files(array $vendors, ?string $class = null): array
    {
        $resource = new ReflectionClassResource(new ReflectionClass($class ?? $this->id.'Child'), $vendors);
        $files = $resource->__serialize()['files'];
        self::assertSame([], array_filter($files));

        return array_map(fn ($file) => substr($file, strlen($this->root) + 1, -4), array_keys($files));
    }
}
