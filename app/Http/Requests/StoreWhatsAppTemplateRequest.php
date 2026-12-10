<?php

namespace App\Http\Requests;

use App\Services\PlatformWhatsAppService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreWhatsAppTemplateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:200', 'regex:/^[a-z0-9_]+$/'],
            'language' => ['required', 'string', 'max:20', 'regex:/^[A-Za-z0-9_]{2,20}$/'],
            'category' => ['required', Rule::in(['UTILITY', 'MARKETING'])],
            'purpose' => ['sometimes', 'string', Rule::in(PlatformWhatsAppService::PURPOSES)],
            'header_text' => ['nullable', 'string', 'max:60'],
            'body_text' => ['required', 'string', 'max:1024'],
            'footer_text' => ['nullable', 'string', 'max:60'],
            'examples' => ['sometimes', 'array'],
            'examples.header' => ['sometimes', 'array'],
            'examples.header.*' => ['required', 'string', 'max:200'],
            'examples.body' => ['sometimes', 'array'],
            'examples.body.*' => ['required', 'string', 'max:200'],
        ];
    }
}
