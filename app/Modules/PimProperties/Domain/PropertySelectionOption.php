<?php

namespace App\Modules\PimProperties\Domain;

final readonly class PropertySelectionOption
{
    public function __construct(public string $id, public string $propertyId) {}
}
