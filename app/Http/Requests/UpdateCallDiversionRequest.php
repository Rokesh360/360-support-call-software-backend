<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateCallDiversionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('destination_number'))) {
            $this->merge([
                'destination_number' => str_replace(' ', '', $this->input('destination_number')),
            ]);
        }
    }

    public function rules(): array
    {
        return [
            'enabled' => ['required', 'boolean'],
            'destination_number' => [
                'required_if:enabled,true',
                'nullable',
                'string',
                'regex:/^\+?[0-9]{10,16}$/',
            ],
        ];
    }
}
