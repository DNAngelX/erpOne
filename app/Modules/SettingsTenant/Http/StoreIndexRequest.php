<?php

namespace App\Modules\SettingsTenant\Http;

use App\Foundation\Tenancy\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class StoreIndexRequest extends FormRequest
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
            'filter' => ['missing'],
            'sort' => ['sometimes', Rule::in(['name', '-name'])],
            'page' => ['sometimes', 'integer', 'min:1', 'max:10000'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }
}
