<?php

namespace App\Modules\PimAttributes\Domain;

use InvalidArgumentException;

final readonly class VariantCombinationKey
{
    /** @param non-empty-list<string> $valueIds */
    private function __construct(public array $valueIds) {}

    /** @param list<array{attribute_id: string, value_id: string}> $selection */
    public static function fromSelection(array $selection): self
    {
        if ($selection === []) {
            throw new InvalidArgumentException('A variant combination requires at least one attribute value.');
        }
        if (count(array_unique(array_column($selection, 'attribute_id'))) !== count($selection)) {
            throw new InvalidArgumentException('A variant combination allows only one value per attribute.');
        }

        $ids = array_column($selection, 'value_id');
        sort($ids, SORT_STRING);

        return new self($ids);
    }

    public function fingerprint(): string
    {
        return hash('sha256', json_encode($this->valueIds, JSON_THROW_ON_ERROR));
    }
}
