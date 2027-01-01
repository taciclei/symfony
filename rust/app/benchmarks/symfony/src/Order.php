<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Shop;

use Symfony\Component\Validator\Constraints as Assert;

final class Order
{
    /**
     * @param Line[] $lines
     */
    public function __construct(
        #[Assert\NotBlank, Assert\Email]
        public readonly string $email,
        #[Assert\Valid, Assert\Count(min: 1)]
        public readonly array $lines,
        #[Assert\Length(max: 200)]
        public readonly ?string $note = null,
    ) {
    }
}
