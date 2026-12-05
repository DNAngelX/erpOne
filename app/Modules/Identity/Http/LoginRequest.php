<?php

namespace App\Modules\Identity\Http;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

final class LoginRequest extends FormRequest
{
    public function validationData(): array
    {
        $data = $this->json()->all();
        foreach (['email', 'tenant_id'] as $key) {
            if (isset($data[$key]) && is_string($data[$key])) {
                $data[$key] = strtolower(trim($data[$key]));
            }
        }

        return $data;
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            foreach (array_diff(array_keys($this->json()->all()), ['email', 'password', 'tenant_id']) as $field) {
                $validator->errors()->add((string) $field, 'Unexpected field.');
            }
        }];
    }

    public function rules(): array
    {
        return [
            'email' => ['required', 'email:rfc', 'max:255'],
            'password' => ['required', 'string', 'max:72', function (string $attribute, mixed $value, \Closure $fail): void {
                if (is_string($value) && strlen($value) > 72) {
                    $fail('The password may not exceed 72 bytes.');
                }
            }],
            'tenant_id' => ['required', 'ulid'],
        ];
    }
}
