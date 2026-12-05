<?php

namespace App\Modules\Reference\Http;

use App\Modules\Reference\Domain\EntryStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

final class EntryCreateRequest extends FormRequest
{
    public function validationData(): array
    {
        return $this->json()->all();
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            foreach (array_diff(array_keys($this->json()->all()), ['name', 'status']) as $field) {
                $validator->errors()->add((string) $field, 'Unexpected field.');
            }
        }];
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:120'],
            'status' => ['sometimes', Rule::enum(EntryStatus::class)],
            'tenant_id' => ['missing'],
            'id' => ['missing'],
            'processed_at' => ['missing'],
        ];
    }
}
