<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class BillingInvoiceIndexRequest extends FormRequest
{
    public function authorize(): bool { return true; }

    public function rules(): array
    {
        return [
            'customer_type' => ['required_with:customer_id', Rule::in(array_keys(config('billing.customers')))],
            'customer_id' => ['required_with:customer_type', 'integer', 'min:1'],
            'search' => ['sometimes', 'nullable', 'string', 'max:150'],
            'status' => ['sometimes', 'nullable', Rule::in(['unpaid', 'partial', 'paid', 'void'])],
            'source_type' => ['sometimes', 'nullable', 'string', 'max:60'],
            'branch_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'from' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'to' => array_filter(['sometimes', 'nullable', 'date_format:Y-m-d', $this->filled('from') ? 'after_or_equal:from' : null]),
            'page' => ['sometimes', 'integer', 'min:1'],
        ];
    }
}
