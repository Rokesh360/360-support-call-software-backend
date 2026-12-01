<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateCallRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'notes' => [
                'sometimes',
                'nullable',
                'string',
                'max:5000',
            ],

            'disposition' => [
                'sometimes',
                'nullable',
                'in:resolved,follow-up,escalated',
            ],

            'disposition_reason' => [
                'sometimes',
                'required',
                'string',
                'min:3',
                'max:1000',
            ],

            'query_status' => [
                'sometimes',
                'in:pending,completed',
            ],
        ];
    }
}
