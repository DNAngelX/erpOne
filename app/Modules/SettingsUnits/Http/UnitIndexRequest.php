<?php

namespace App\Modules\SettingsUnits\Http;

use Illuminate\Foundation\Http\FormRequest;

final class UnitIndexRequest extends FormRequest
{
    public function validationData(): array
    {
        return $this->query();
    }

    public function rules(): array
    {
        return [
            'filter' => ['missing'],
            'sort' => ['missing'],
            'page' => ['sometimes', 'integer', 'min:1', 'max:10000'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }
}
