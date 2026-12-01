<?php

namespace App\Http\Requests;

use App\Models\Contact;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateContactRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $merge = [];

        if ($this->has('phone')) {
            $merge['phone_normalized'] = Contact::normalizePhone($this->input('phone'));
        }
        if ($this->filled('email')) {
            $merge['email'] = strtolower(trim($this->input('email')));
        }

        $this->merge($merge);
    }

    public function rules(): array
    {
        $contactId = $this->route('contact')?->id;

        return [
            'name'        => ['sometimes', 'required', 'string', 'max:255'],
            'phone'       => ['sometimes', 'required', 'string', 'max:20', 'regex:/^\+?[0-9\s\-()]{7,20}$/'],
            'phone_normalized' => [
                'sometimes',
                'required',
                'digits:10',
                Rule::unique('contacts', 'phone_normalized')->whereNull('deleted_at')->ignore($contactId),
            ],
            'email'       => ['sometimes', 'nullable', 'email', 'max:255'],
            'company'     => ['sometimes', 'nullable', 'string', 'max:255'],
            'notes'       => ['sometimes', 'nullable', 'string', 'max:5000'],
            'assigned_to' => [
                'sometimes',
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