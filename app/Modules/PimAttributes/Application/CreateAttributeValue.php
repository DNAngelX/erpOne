<?php

namespace App\Modules\PimAttributes\Application;

use App\Modules\PimAttributes\Models\AttributeDefinition;
use App\Modules\PimAttributes\Models\AttributeValue;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

final class CreateAttributeValue
{
    /** @param list<array{language: string, name: string}> $names */
    public function execute(string $attributeId, int $position, array $names): AttributeValue
    {
        $translations = [];
        foreach ($names as $translation) {
            $language = $translation['language'] ?? null;
            $name = $translation['name'] ?? null;
            if (! is_string($language) || $language === '' || ! mb_check_encoding($language, 'UTF-8')
                || mb_strlen($language, 'UTF-8') > 255 || ! is_string($name) || ! mb_check_encoding($name, 'UTF-8')) {
                throw new InvalidArgumentException('An attribute value translation requires a valid language and name.');
            }

            $key = hash('sha256', $language);
            if (isset($translations[$key])) {
                throw new InvalidArgumentException('An attribute value allows only one name per exact language.');
            }
            $translations[$key] = ['language' => $language, 'language_hash' => $key, 'name' => $name];
        }

        return DB::transaction(function () use ($attributeId, $position, $translations): AttributeValue {
            $definition = AttributeDefinition::query()->findOrFail($attributeId, ['id']);
            $value = $definition->values()->create(['position' => $position]);
            $value->setRelation('names', $value->names()->createMany($translations));

            return $value;
        }, attempts: 5);
    }
}
