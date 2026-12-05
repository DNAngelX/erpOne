<?php

namespace App\Modules\SettingsVat\Http;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class VatConfigurationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'source_id' => (int) $this->source_id,
            'country_id' => (int) $this->country_id,
            'location_id' => $this->location_id,
            'margin_scheme' => $this->margin_scheme,
            'started_at' => $this->started_at,
            'invalid_from' => $this->invalid_from,
            'rates' => $this->rates,
        ];
    }
}
