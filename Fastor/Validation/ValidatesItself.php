<?php

declare(strict_types=1);

namespace Fastor\Validation;

/** For rules about several fields of an input class. Runs when each field on its own is valid. */
interface ValidatesItself
{
    /** @return array<string, string> Field => what is wrong with it. Empty if nothing is. */
    public function errors(): array;
}
