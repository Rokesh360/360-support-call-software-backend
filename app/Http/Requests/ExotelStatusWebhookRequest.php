<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ExotelStatusWebhookRequest extends FormRequest
{
    public function authorize(): bool
    {
        $configuredSecret = (string) config('exotel.webhook_secret');
        $providedSecret = (string) ($this->header('X-Exotel-Webhook-Secret') ?? $this->query('secret'));

        return $configuredSecret !== ''
            && $providedSecret !== ''
            && hash_equals($configuredSecret, $providedSecret);
    }

    public function rules(): array
    {
        return [
            'CallSid' => ['required_without:Sid', 'nullable', 'string', 'max:128'],
            'Sid' => ['required_without:CallSid', 'nullable', 'string', 'max:128'],
            'CustomField' => ['nullable', 'string', 'max:128'],
            'Status' => ['nullable', 'string', 'max:32'],
            'CallStatus' => ['nullable', 'string', 'max:32'],
        ];
    }
}
