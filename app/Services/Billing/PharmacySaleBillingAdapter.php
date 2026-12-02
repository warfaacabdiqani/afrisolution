<?php

namespace App\Services\Billing;

use App\Services\PharmacySaleService;
use Illuminate\Validation\ValidationException;

class PharmacySaleBillingAdapter implements InvoiceSource
{
    public function snapshot(array $context, int $id): array
    {
        abort_unless(!empty($context['business_modules']['pharmacy']), 403, 'Pharmacy billing requires a healthcare business.');
        $sale = app(PharmacySaleService::class)->find($context, $id);
        if ($sale->status !== 'completed') {
            throw ValidationException::withMessages(['status' => 'Complete the pharmacy sale before creating its invoice.']);
        }

        $items = $sale->items->map(function ($item) {
            $qty = (float) $item->quantity;
            $isWhole = abs($qty - round($qty)) < 0.00001 && $qty >= 1;

            return [
                'source_type' => 'pharmacy_sale',
                'source_id' => $item->id,
                'description' => $isWhole ? $item->description : "{$item->description} ({$item->quantity})",
                'quantity' => $isWhole ? (int) round($qty) : 1,
                'unit_price' => $isWhole ? number_format((float) $item->unit_price, 2, '.', '') : number_format((float) $item->line_total, 2, '.', ''),
            ];
        })->values()->all();

        return [
            'tenant_id' => $sale->tenant_id,
            'branch_id' => $sale->branch_id,
            'source_id' => $sale->id,
            'customer_type' => $sale->customer_type === 'walk_in' ? 'walk_in' : 'patient',
            'customer_id' => $sale->patient_id,
            'customer_name' => $sale->customer_name,
            'currency' => $sale->currency,
            'discount' => number_format((float) $sale->discount, 2, '.', ''),
            'tax_rate' => number_format((float) $sale->tax_rate, 2, '.', ''),
            'items' => $items,
            'expected_totals' => [
                'subtotal' => number_format((float) $sale->subtotal, 2, '.', ''),
                'discount' => number_format((float) $sale->discount, 2, '.', ''),
                'tax' => number_format((float) $sale->tax_amount, 2, '.', ''),
                'total' => number_format((float) $sale->total, 2, '.', ''),
            ],
            'audit' => [
                'business_type' => $context['business_type']['slug'],
                'sale_id' => $sale->id,
                'patient_id' => $sale->patient_id,
                'branch_id' => $sale->branch_id,
            ],
        ];
    }
}
