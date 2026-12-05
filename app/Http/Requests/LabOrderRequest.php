<?php

namespace App\Http\Requests;

use App\Services\ClinicAccessService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class LabOrderRequest extends FormRequest
{
    public function authorize(): bool
    {
        app(ClinicAccessService::class)->authorize(
            $this,
            'laboratory',
            $this->isMethod('POST') ? 'laboratory.create' : 'laboratory.update'
        );

        return true;
    }

    public function rules(): array
    {
        return [
            'tenant_id' => 'prohibited',
            'order_number' => 'prohibited',
            'status' => 'prohibited',
            'cancelled_by' => 'prohibited',
            'cancelled_at' => 'prohibited',
            'cancellation_reason' => 'prohibited',
            'result' => 'prohibited',
            'results' => 'prohibited',
            'result_value' => 'prohibited',
            'result_notes' => 'prohibited',
            'branch_id' => 'required|integer',
            'patient_id' => 'required|integer',
            'doctor_id' => 'required|integer',
            'appointment_id' => 'nullable|integer',
            'order_date' => 'required|date_format:Y-m-d',
            'priority' => ['required', Rule::in(array_keys(config('laboratory.priorities')))],
            'clinical_indication' => 'nullable|string|max:4000',
            'notes' => 'nullable|string|max:4000',
            'items' => 'required|array|min:1|max:50',
            'items.*' => 'array:lab_test_id,test_name,test_code,category,specimen_type,unit_price,instructions',
            'items.*.lab_test_id' => 'nullable|integer',
            'items.*.test_name' => 'required|string|max:255',
            'items.*.test_code' => 'nullable|string|max:50',
            'items.*.category' => 'nullable|string|max:100',
            'items.*.specimen_type' => 'nullable|string|max:100',
            'items.*.unit_price' => 'nullable|numeric|decimal:0,2|min:0|max:9999999.99',
            'items.*.instructions' => 'nullable|string|max:2000',
        ];
    }
}
