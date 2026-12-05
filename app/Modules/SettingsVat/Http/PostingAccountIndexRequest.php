<?php

namespace App\Modules\SettingsVat\Http;

use App\Foundation\Tenancy\TenantContext;
use Illuminate\Foundation\Http\FormRequest;

final class PostingAccountIndexRequest extends FormRequest
{
    public function authorize(TenantContext $tenant): bool
    {
        return strtolower($this->route('tenantId')) === $tenant->id();
    }

    public function validationData(): array
    {
        return $this->query();
    }

    public function rules(): array
    {
        return [
            'location_id' => ['required', 'ulid'],
            'filter' => ['missing'],
            'sort' => ['missing'],
            'page' => ['sometimes', 'integer', 'min:1', 'max:10000'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }
}
