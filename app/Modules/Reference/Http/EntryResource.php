<?php

namespace App\Modules\Reference\Http;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class EntryResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'status' => $this->status->value,
            'created_at' => $this->created_at->toISOString(),
            'processed_at' => $this->processed_at?->toISOString(),
        ];
    }
}
