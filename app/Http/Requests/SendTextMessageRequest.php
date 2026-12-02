<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SendTextMessageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'to' => ['required', 'string', 'regex:/^\+?[1-9]\d{6,14}$/'],
            'message' => ['required', 'string', 'min:1', 'max:4096'],
            'preview_url' => ['sometimes', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'to.regex' => 'The recipient phone number must be in valid international E.164 format (7 to 15 digits, optional leading +).',
            'message.max' => 'WhatsApp text messages cannot exceed 4096 characters.',
        ];
    }
}
