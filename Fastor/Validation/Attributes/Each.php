<?php

declare(strict_types=1);

namespace Fastor\Validation\Attributes;

use Fastor\Validation\Constraint;

/** Constraints for the items of a list: #[Each(new Email)] array $to */
#[\Attribute(\Attribute::TARGET_PROPERTY | \Attribute::TARGET_PARAMETER)]
class Each implements Constraint
{
    /** @var list<Constraint> */
    public readonly array $constraints;

    public function __construct(Constraint ...$constraints)
    {
        $this->constraints = array_values($constraints);
    }

    public function validate(mixed $value, string $property): ?string
    {
        foreach (is_array($value) ? $value : [] as $key => $item) {
            foreach ($this->constraints as $constraint) {
                if (($message = $constraint->validate($item, "$property.$key")) !== null) {
                    return "Item $key: $message";
                }
            }
        }

        return null;
    }
}
