<?php

namespace App\Modules\SettingsTenant\Http;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class StoreResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'source_id' => $this->source_id,
            'type' => $this->type,
            'store_identifier' => $this->store_identifier,
            'name' => $this->name,
        ];
    }
}
