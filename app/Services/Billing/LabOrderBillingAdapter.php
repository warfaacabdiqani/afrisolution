<?php

namespace App\Services\Billing;

use App\Services\{ClinicSettingsService, LabOrderService};
use Illuminate\Validation\ValidationException;

class LabOrderBillingAdapter implements InvoiceSource
{
    public function snapshot(array $context, int $id): array
    {
        abort_unless(!empty($context['business_modules']['clinical']), 403, 'Laboratory billing sources require a healthcare business.');
        $order = app(LabOrderService::class)->find($context, $id);
        if ($order->status === 'cancelled') {
            throw ValidationException::withMessages(['status' => 'Cancelled laboratory orders cannot be invoiced.']);
        }
        if (! $order->patient || (int) $order->patient->tenant_id !== (int) $order->tenant_id) {
            throw ValidationException::withMessages(['patient' => 'The laboratory order must belong to a patient in this business.']);
        }

        $billing = app(ClinicSettingsService::class)->section($order->tenant_id, 'billing');
        $items = $order->items->map(function ($item) {
            $price = BillingMoney::decimal(BillingMoney::cents($item->unit_price ?? '0.00'));

            return [
                'source_type' => 'lab_order_item',
                'source_id' => $item->id,
                'description' => $item->test_name . ($item->test_code ? " ({$item->test_code})" : ''),
                'quantity' => 1,
                'unit_price' => $price,
            ];
        })->values()->all();

        return [
            'tenant_id' => $order->tenant_id,
            'branch_id' => $order->branch_id,
            'source_id' => $order->id,
            'customer_type' => 'patient',
            'customer_id' => $order->patient_id,
            'currency' => $billing['currency'],
            'discount' => '0.00',
            'tax_rate' => $billing['tax_rate'],
            'items' => $items,
            'audit' => [
                'business_type' => $context['business_type']['slug'],
                'lab_order_id' => $order->id,
                'patient_id' => $order->patient_id,
                'branch_id' => $order->branch_id,
            ],
        ];
    }
}
