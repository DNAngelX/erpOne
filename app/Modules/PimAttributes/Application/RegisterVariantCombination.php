<?php

namespace App\Modules\PimAttributes\Application;

use App\Modules\PimAttributes\Domain\DuplicateVariantCombination;
use App\Modules\PimAttributes\Domain\VariantCombinationKey;
use App\Modules\PimAttributes\Models\AttributeValue;
use App\Modules\PimAttributes\Models\AttributeVariantCombination;
use InvalidArgumentException;

final class RegisterVariantCombination
{
    /** @param list<string> $valueIds */
    public function execute(string $familyKey, array $valueIds): string
    {
        if ($familyKey === '' || ! mb_check_encoding($familyKey, 'UTF-8') || mb_strlen($familyKey, 'UTF-8') > 255) {
            throw new InvalidArgumentException('A valid variant family key is required.');
        }

        $values = AttributeValue::query()->whereKey($valueIds)->get(['id', 'attribute_id'])->keyBy('id');
        $selection = [];
        foreach ($valueIds as $valueId) {
            $value = $values->get($valueId);
            if ($value === null) {
                throw new InvalidArgumentException('An attribute value is unavailable in this tenant.');
            }

            $selection[] = ['attribute_id' => $value->attribute_id, 'value_id' => $value->getKey()];
        }
        $key = VariantCombinationKey::fromSelection($selection);

        $combination = AttributeVariantCombination::query()->lockForUpdate()->createOrFirst([
            'family_hash' => hash('sha256', $familyKey),
            'selection_hash' => $key->fingerprint(),
        ], [
            'family_key' => $familyKey,
            'value_ids' => $key->valueIds,
        ]);

        if (! $combination->wasRecentlyCreated) {
            throw new DuplicateVariantCombination('This attribute value combination already exists in the variant family.');
        }

        return $combination->getKey();
    }
}
