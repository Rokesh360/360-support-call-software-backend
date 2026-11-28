<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ListCallsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'status'    => ['sometimes', 'nullable', 'string', 'max:32'],
            'query_status' => ['sometimes', 'nullable', 'in:pending,completed'],
            'direction' => ['sometimes', 'nullable', 'in:inbound,outbound'],
            'search'    => ['sometimes', 'nullable', 'string', 'max:255'],
            'disposition' => ['sometimes', 'nullable', 'in:pending,resolved,follow-up,escalated'],
            'date'        => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'page'        => ['sometimes', 'integer', 'min:1'],
            'per_page'    => ['sometimes', 'integer', 'min:5', 'max:100'],
        ];
    }
}
