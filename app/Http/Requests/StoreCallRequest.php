<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreCallRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        foreach (['customer_number', 'agent_number'] as $field) {
            if (is_string($this->input($field))) {
                $this->merge([$field => str_replace(' ', '', $this->input($field))]);
            }
        }
    }

    public function rules(): array
    {
        return [
            'customer_number' => ['required', 'string', 'regex:/^\+?[0-9]{10,16}$/'],
            'customer_name' => ['nullable', 'string', 'max:255'],
            'agent_number' => ['required', 'string', 'regex:/^\+?[0-9]{10,16}$/'],
        ];
    }
}
