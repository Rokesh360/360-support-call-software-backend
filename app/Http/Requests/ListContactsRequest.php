<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ListContactsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'search'      => ['sometimes', 'nullable', 'string', 'max:255'],
            'assigned_to' => ['sometimes', 'nullable', 'integer', 'exists:users,id'],
            'page'        => ['sometimes', 'integer', 'min:1'],
            'per_page'    => ['sometimes', 'integer', 'min:5', 'max:100'],
        ];
    }
}