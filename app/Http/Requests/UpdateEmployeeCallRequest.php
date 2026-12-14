<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateEmployeeCallRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (! $this->has('escalated_to_user_id')) {
            foreach (['escalated_to_id', 'escalated_to_employee_id', 'escalated_to'] as $field) {
                if ($this->has($field)) {
                    $this->merge(['escalated_to_user_id' => $this->input($field)]);
                    break;
                }
            }
        }
    }

    public function rules(): array
    {
        return [
            'notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'disposition' => ['sometimes', 'nullable', 'in:resolved,follow-up,escalated'],
            'disposition_reason' => ['required', 'string', 'min:3', 'max:1000'],
            'escalated_to_user_id' => [
                'required_if:disposition,escalated',
                'nullable',
                'integer',
                Rule::exists('users', 'id')->where(fn ($query) => $query
                    ->where('is_admin', false)
                    ->where('id', '!=', $this->user()?->id)),
            ],
            'query_status' => ['sometimes', 'in:completed'],
        ];
    }
}
