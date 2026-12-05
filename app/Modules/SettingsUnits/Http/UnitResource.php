<?php

namespace App\Modules\SettingsUnits\Http;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class UnitResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'iso_code' => $this->iso_code,
            'names' => $this->names->map(fn ($name): array => [
                'language' => $name->language,
                'name' => $name->name,
            ])->all(),
        ];
    }
}
