<?php

namespace App\Modules\PimProperties\Application;

use App\Modules\PimProperties\Domain\PropertySelectionOption;
use App\Modules\PimProperties\Domain\PropertyType;
use InvalidArgumentException;

final class ValidatePropertySelection
{
    public function execute(string $propertyId, PropertyType $type, PropertySelectionOption $option): void
    {
        if ($type !== PropertyType::Selection) {
            throw new InvalidArgumentException('This property type does not accept a selection.');
        }
        if ($option->propertyId !== $propertyId) {
            throw new InvalidArgumentException('The selection option belongs to a different property.');
        }
    }
}
