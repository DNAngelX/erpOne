<?php

namespace App\Modules\PimAttributes\Http;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class AttributeResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'backend_name' => $this->backend_name,
            'position' => $this->position,
            'amazon_attribute' => $this->amazon_attribute,
            'fruugo_attribute' => $this->fruugo_attribute,
            'la_redoute_attribute' => $this->la_redoute_attribute,
            'type_of_selection_in_online_store' => $this->type_of_selection_in_online_store,
            'names' => $this->names->map(fn ($name): array => [
                'language' => $name->language,
                'name' => $name->name,
            ])->all(),
        ];
    }
}
