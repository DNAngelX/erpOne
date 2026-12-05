<?php

namespace App\Modules\SettingsVat\Http;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class PostingAccountResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'source_id' => (int) $this->source_id,
            'type' => $this->type,
            'position' => (int) $this->position,
            'subtype' => $this->subtype,
            'name' => $this->name,
            'account' => $this->account,
        ];
    }
}
