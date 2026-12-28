<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Validator\Validator;

use Psr\Container\ContainerInterface;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints\GroupSequence;
use Symfony\Component\Validator\ConstraintValidatorFactoryInterface;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\ConstraintViolationListInterface;
use Symfony\Component\Validator\Context\ExecutionContextFactoryInterface;
use Symfony\Component\Validator\Context\ExecutionContextInterface;
use Symfony\Component\Validator\Mapping\Factory\MetadataFactoryInterface;
use Symfony\Component\Validator\Mapping\MetadataInterface;
use Symfony\Component\Validator\ObjectInitializerInterface;
use Symfony\Component\Validator\Violation\ConstraintViolationBuilder;

use function symfony_rust_validate_constraints as validateConstraints;
use function symfony_rust_validate_value as validateValue;
use function symfony_rust_validates as isCertainlyValid;

/**
 * Recursive implementation of {@link ValidatorInterface}.
 *
 * @author Bernhard Schussek <bschussek@gmail.com>
 */
class RecursiveValidator implements ValidatorInterface
{
    /**
     * Creates a new validator.
     *
     * @param ObjectInitializerInterface[] $objectInitializers The object initializers
     */
    public function __construct(
        protected ExecutionContextFactoryInterface $contextFactory,
        protected MetadataFactoryInterface $metadataFactory,
        protected ConstraintValidatorFactoryInterface $validatorFactory,
        protected array $objectInitializers = [],
        protected ?ContainerInterface $groupProviderLocator = null,
        protected bool $propertyMetadataExistenceCheck = false,
    ) {
    }

    public function startContext(mixed $root = null): ContextualValidatorInterface
    {
        return new RecursiveContextualValidator(
            $this->contextFactory->createContext($this, $root),
            $this->metadataFactory,
            $this->validatorFactory,
            $this->objectInitializers,
            $this->groupProviderLocator,
            $this->propertyMetadataExistenceCheck,
        );
    }

    public function inContext(ExecutionContextInterface $context): ContextualValidatorInterface
    {
        return new RecursiveContextualValidator(
            $context,
            $this->metadataFactory,
            $this->validatorFactory,
            $this->objectInitializers,
            $this->groupProviderLocator,
            $this->propertyMetadataExistenceCheck,
        );
    }

    public function getMetadataFor(mixed $object): MetadataInterface
    {
        return $this->metadataFactory->getMetadataFor($object);
    }

    public function hasMetadataFor(mixed $object): bool
    {
        return $this->metadataFactory->hasMetadataFor($object);
    }

    public function validate(mixed $value, Constraint|array|null $constraints = null, string|GroupSequence|array|null $groups = null): ConstraintViolationListInterface
    {
        // Rust returns false, before any effect, if only PHP can validate the value,
        // and null if it can validate some of the properties.
        // An older extension does not describe the violations.
        $valid = match (true) {
            !\defined('SYMFONY_RUST_ABI_1') => false,
            !\function_exists('symfony_rust_validate_value') => null === $constraints && isCertainlyValid($this, $value, null, $groups),
            null === $constraints => empty($this->objectInitializers) ? validateValue($this, $value, null, $groups) : (isCertainlyValid($this, $value, null, $groups) ?: validateValue($this, $value, [], $groups)),
            \is_object($value) || !\function_exists('symfony_rust_validate_constraints') => false,
            default => validateConstraints($this, $value, $constraints, $groups),
        };
        if ($valid) {
            if (\is_object($valid[0] ?? null)) {
                // An initializer can change the objects, so check them again.
                foreach ($valid as $object) {
                    foreach ($this->objectInitializers as $initializer) {
                        $initializer->initialize($object);
                    }
                }
                $valid = \function_exists('symfony_rust_validate_value') ? validateValue($this, $value, $valid, $groups) : isCertainlyValid($this, $value, $valid, $groups);
            }
            if ($valid) {
                $violations = new ConstraintViolationList();
                [$failures, $translator, $domain] = true === $valid ? [[], null, null] : $valid;
                foreach ($failures as [$constraint, $message, $parameters, $path, $invalidValue, $plural, $code]) {
                    $builder = new ConstraintViolationBuilder($violations, $constraint, $message, $parameters, $value, $path, $invalidValue, $translator, $domain);
                    if (null !== $plural) {
                        $builder->setPlural($plural);
                    }
                    $builder->setCode($code)->addViolation();
                }

                return $violations;
            }
        }

        return (null === $valid ? $this->startPartialContext($value) : $this->startContext($value))
            ->validate($value, $constraints, $groups)
            ->getViolations();
    }

    public function validateProperty(object $object, string $propertyName, string|GroupSequence|array|null $groups = null): ConstraintViolationListInterface
    {
        return $this->startContext($object)
            ->validateProperty($object, $propertyName, $groups)
            ->getViolations();
    }

    public function validatePropertyValue(object|string $objectOrClass, string $propertyName, mixed $value, string|GroupSequence|array|null $groups = null): ConstraintViolationListInterface
    {
        // If a class name is passed, take $value as root
        return $this->startContext(\is_object($objectOrClass) ? $objectOrClass : $value)
            ->validatePropertyValue($objectOrClass, $propertyName, $value, $groups)
            ->getViolations();
    }

    private function startPartialContext(mixed $root): ContextualValidatorInterface
    {
        return (new RecursiveContextualValidator(
            $this->contextFactory->createContext($this, $root),
            $this->metadataFactory,
            $this->validatorFactory,
            $this->objectInitializers,
            $this->groupProviderLocator,
            $this->propertyMetadataExistenceCheck,
        ))->withKnownProperties();
    }
}
