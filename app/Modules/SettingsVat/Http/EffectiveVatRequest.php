<?php

namespace App\Modules\SettingsVat\Http;

use App\Foundation\Tenancy\TenantContext;
use App\Modules\SettingsVat\Domain\ProviderVatEvidence;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

final class EffectiveVatRequest extends FormRequest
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
            'country_id' => ['required', 'integer', 'min:1'],
            'date' => ['required', function (string $attribute, mixed $value, Closure $fail): void {
                if (! ProviderVatEvidence::isCalendarDate($value)) {
                    $fail('The date must be a calendar date in YYYY-MM-DD format.');
                }
            }],
        ];
    }
}
