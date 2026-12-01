<?php

namespace App\Http\Requests;

use App\Models\Contact;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreContactRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'phone_normalized' => Contact::normalizePhone($this->input('phone')),
            'email' => $this->filled('email') ? strtolower(trim($this->input('email'))) : null,
        ]);
    }

    public function rules(): array
    {
        return [
            'name'        => ['required', 'string', 'max:255'],
            'phone'       => ['required', 'string', 'max:20', 'regex:/^\+?[0-9\s\-()]{7,20}$/'],
            'phone_normalized' => [
                'required',
                'digits:10',
                Rule::unique('contacts', 'phone_normalized')->whereNull('deleted_at'),
            ],
            'email'       => ['nullable', 'email', 'max:255'],
            'company'     => ['nullable', 'string', 'max:255'],
            'notes'       => ['nullable', 'string', 'max:5000'],
            'assigned_to' => [
                'nullable',
                Rule::exists('users', 'id')->where('is_admin', false),
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'phone_normalized.unique' => 'A contact with this phone number already exists.',
            'phone_normalized.digits' => 'Enter a valid 10-digit phone number.',
            'phone.regex'             => 'The phone number format is invalid.',
        ];
    }
}