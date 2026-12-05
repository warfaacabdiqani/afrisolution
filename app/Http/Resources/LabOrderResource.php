<?php

namespace App\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

class LabOrderResource extends JsonResource
{
    public function toArray($request): array
    {
        $order = $this->resource;

        return $order->only([
            'id', 'branch_id', 'patient_id', 'doctor_id', 'appointment_id',
            'order_number', 'priority', 'status', 'clinical_indication',
            'notes', 'cancellation_reason', 'cancelled_at', 'created_at',
        ]) + [
            'order_date' => $order->order_date->toDateString(),
            'editable' => $order->status === 'ordered',
            'invoice_id' => $order->relationLoaded('invoice') ? $order->invoice?->id : null,
            'estimated_total' => number_format((float) $order->items->sum('unit_price'), 2, '.', ''),
            'patient' => [
                'id' => $order->patient->id,
                'full_name' => $order->patient->full_name,
                'patient_number' => $order->patient->patient_number,
                'age' => $order->patient->age,
                'gender' => $order->patient->gender,
                'phone' => $order->patient->phone,
            ],
            'doctor' => [
                'id' => $order->doctor->id,
                'full_name' => $order->doctor->full_name,
                'specialty' => $order->doctor->specialties->pluck('name')->join(', '),
                'license_number' => $order->doctor->license_number,
            ],
            'branch' => [
                'id' => $order->branch->id,
                'name' => $order->branch->name,
            ],
            'appointment' => $order->appointment?->only(['id', 'appointment_number', 'starts_at']),
            'items' => $order->items->map->only([
                'id', 'lab_test_id', 'test_name', 'test_code', 'category', 'specimen_type', 'unit_price', 'instructions',
            ]),
        ];
    }
}
