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
use Symfony\Contracts\Service\Attribute\Required;

use function symfony_rust_required_members as requiredMembers;
use function symfony_rust_required_walk as requiredWalk;

require \dirname(__DIR__, 2).'/vendor/autoload.php';

interface RequiredService
{
    #[Required]
    public function setup(): void;
}

class RequiredController implements RequiredService
{
    #[Required]
    public \stdClass $clock;

    public string $plain;

    public function setup(): void
    {
    }

    public function unrelated(): void
    {
    }

    #[Required]
    public function inject(): void
    {
    }
}

$native = 'rust' === $argv[1];
if ($native !== \extension_loaded('symfony_rust') || $native !== \function_exists('symfony_rust_required_walk') || $native !== \function_exists('symfony_rust_required_members')) {
    throw new \LogicException('Unexpected required member backend.');
}

$builder = new ContainerBuilder();
$methods = new AutowireRequiredMethodsPass();
$properties = new AutowireRequiredPropertiesPass();

switch ($argv[2]) {
    case 'roots':
        $builder->register('hole');
        $builder->register('42', RequiredController::class)->setAutowired(true)->setAbstract(true);
        $builder->removeDefinition('hole');
        $builder->register('excluded', RequiredController::class)->addTag('container.excluded')->setAutowired(true);
        $roots = $builder->getDefinitions();
        if ($native && (42 !== requiredWalk($roots, 0) || null !== requiredWalk($roots, -1) || null !== requiredWalk($roots, 100))) {
            throw new \LogicException('Unexpected required service cursor.');
        }
        foreach ([$methods, $properties] as $pass) {
            $pass->process($builder);
            if ('42' !== (new \ReflectionProperty($pass, 'currentId'))->getValue($pass)) {
                throw new \LogicException('Unexpected last active service.');
            }
        }
        break;

    case 'members':
        $class = RequiredController::class;
        $reader = $builder->register('reader', $class)->setAutowired(true);
        $builder->register('later');
        $builder->setDefinition('last', new class extends Definition {});
        $roots = $builder->getDefinitions();
        if ($native && (['setup', 'inject'] !== requiredMembers($class, true) || ['clock'] !== requiredMembers($class, false)
            || null !== requiredMembers('UnknownRequiredService', true) || null !== requiredMembers($class, 1)
            || [2, 'reader'] !== requiredWalk($roots, 0) || [0, 'last', 'later'] !== requiredWalk($roots, 2))) {
            throw new \LogicException('Unexpected native selection.');
        }

        $methods->process($builder);
        $properties->process($builder);
        if ([['setup', []], ['inject', []]] !== $reader->getMethodCalls() || \stdClass::class !== (string) $reader->getProperties()['clock']) {
            throw new \LogicException('Unexpected required members.');
        }
        break;

    case 'override':
        function strtolower(string $name): string
        {
            $GLOBALS['seen'][] = $name;

            return $name;
        }

        $builder->register('reader', RequiredController::class)->setAutowired(true);
        $methods->process($builder);
        if (['setup', 'unrelated', 'inject'] !== $GLOBALS['seen'] || ($native && null !== requiredMembers(RequiredController::class, true))) {
            throw new \LogicException('Incomplete namespaced method list.');
        }
        break;

    default:
        throw new \LogicException('Unknown required member phase.');
}
