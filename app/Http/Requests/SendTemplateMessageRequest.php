<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SendTemplateMessageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'to' => ['required', 'string', 'regex:/^\+?[1-9]\d{6,14}$/'],
            'template_name' => ['required', 'string', 'max:128', 'regex:/^[a-z0-9_]+$/'],
            'language' => ['required', 'string', 'max:20', 'regex:/^[a-z]{2}(_[A-Z]{2})?$/'],
            'parameters' => ['sometimes', 'array'],
            'parameters.*' => ['string', 'max:1024'],
            'components' => ['sometimes', 'array'],
            'components.*.type' => ['required_with:components', 'string', 'in:header,body,button,footer'],
            'components.*.parameters' => ['sometimes', 'array'],
        ];
    }

    public function messages(): array
    {
        return [
            'to.regex' => 'The recipient phone number must be in valid international E.164 format (7 to 15 digits, optional leading +).',
            'template_name.regex' => 'Template name must contain only lowercase letters, numbers, and underscores.',
            'language.regex' => 'Language code must follow Meta locale format (e.g., en_US or en).',
        ];
    }
}
