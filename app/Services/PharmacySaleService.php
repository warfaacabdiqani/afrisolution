<?php

namespace App\Services;

use App\Models\{BillingInvoice, Medication, PharmacyDispenseAllocation, PharmacySale, PharmacySaleItem, Prescription, Tenant};
use App\Services\Billing\{BillingLock, BillingMoney};
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PharmacySaleService
{
    public function list(array $context, array $filters)
    {
        $branchId = app(PharmacyAccessService::class)->branchId($context, !empty($filters['branch_id']) ? (int) $filters['branch_id'] : null);
        $query = PharmacySale::with(['patient', 'branch', 'prescription', 'items.medication'])
            ->where('branch_id', $branchId);

        if (!empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (!empty($filters['patient_id'])) {
            $query->where('patient_id', (int) $filters['patient_id']);
        }
        if (!empty($filters['search'])) {
            $like = '%'.trim($filters['search']).'%';
            $query->where(fn ($q) => $q->where('sale_number', 'like', $like)
                ->orWhere('customer_name', 'like', $like)
                ->orWhere('customer_phone', 'like', $like)
                ->orWhereHas('patient', fn ($p) => $p->where('first_name', 'like', $like)
                    ->orWhere('last_name', 'like', $like)
                    ->orWhere('patient_number', 'like', $like)));
        }

        $page = $query->orderByDesc('sale_date')->orderByDesc('id')->paginate((int) ($filters['per_page'] ?? 20));
        $saleIds = collect($page->items())->pluck('id')->all();
        $invoices = $saleIds ? BillingInvoice::where('source_type', 'pharmacy_sale')
            ->whereIn('source_id', $saleIds)
            ->get(['id', 'source_id', 'number', 'status', 'total', 'paid'])
            ->keyBy('source_id') : collect();

        $page->through(function (PharmacySale $sale) use ($invoices) {
            $invoice = $invoices->get($sale->id);

            return array_merge($sale->toArray(), [
                'patient' => $sale->patient ? [
                    'id' => $sale->patient->id,
                    'full_name' => $sale->patient->full_name,
                    'patient_number' => $sale->patient->patient_number,
                ] : null,
                'invoice' => $invoice ? [
                    'id' => $invoice->id,
                    'number' => $invoice->number,
                    'status' => $invoice->status,
                    'total' => $invoice->total,
                    'paid' => $invoice->paid,
                ] : null,
            ]);
        });

        return $page;
    }

    public function find(array $context, int $id): PharmacySale
    {
        $sale = PharmacySale::with(['patient', 'branch', 'prescription', 'items.medication'])
            ->whereIn('branch_id', $context['branches']->pluck('id'))
            ->findOrFail($id);

        $invoice = BillingInvoice::where('source_type', 'pharmacy_sale')->where('source_id', $sale->id)->first();
        $sale->setAttribute('invoice', $invoice?->only(['id', 'number', 'status', 'total', 'paid']));

        return $sale;
    }

    public function create(array $context, array $data): PharmacySale
    {
        return DB::transaction(function () use ($context, $data) {
            $access = app(PharmacyAccessService::class);
            $tenant = Tenant::lockForUpdate()->findOrFail($context['clinic']->id);
            $branchId = $access->branchId($context, (int) ($data['branch_id'] ?? $context['branch']->id));
            $access->activeBranch($context, $branchId);

            $prescription = null;
            $customerType = $data['customer_type'] ?? (!empty($data['patient_id']) || !empty($data['prescription_id']) ? 'patient' : 'walk_in');
            $customerName = null;
            $customerPhone = $data['customer_phone'] ?? null;

            if (!empty($data['prescription_id'])) {
                $prescription = Prescription::with('items.medication')
                    ->where('branch_id', $branchId)
                    ->findOrFail((int) $data['prescription_id']);
                $patientId = (int) $prescription->patient_id;
                $customerType = 'patient';
                $customerName = $prescription->patient?->full_name;
            } elseif ($customerType === 'walk_in') {
                $patientId = null;
                $name = trim((string) ($data['customer_name'] ?? ''));
                $customerName = $name !== '' ? $name : 'Walk-in Customer';
            } else {
                $patient = $access->activePatient((int) $data['patient_id']);
                $patientId = $patient->id;
                $customerName = $patient->full_name;
            }

            $billing = app(ClinicSettingsService::class)->section($tenant->id, 'billing');
            $taxRate = (float) ($billing['tax_rate'] ?? 0);
            $currency = (string) ($billing['currency'] ?? 'USD');

            $prepared = [];
            $subtotalCents = 0;

            foreach ($data['items'] as $row) {
                $medication = !empty($row['medication_id']) ? $access->activeMedication((int) $row['medication_id']) : null;
                $prescriptionItem = null;
                if (!empty($row['prescription_item_id'])) {
                    if (!$prescription) {
                        throw ValidationException::withMessages(['items' => 'Prescription item requires a matching prescription.']);
                    }
                    $prescriptionItem = $prescription->items->firstWhere('id', (int) $row['prescription_item_id']);
                    if (!$prescriptionItem) {
                        throw ValidationException::withMessages(['items' => 'Invalid prescription item reference.']);
                    }
                    if (!$medication && $prescriptionItem->medication_id) {
                        $medication = Medication::find($prescriptionItem->medication_id);
                    }
                }
                if ($customerType === 'walk_in' && $medication && $medication->is_controlled) {
                    throw ValidationException::withMessages([
                        'items' => "{$medication->name} is a controlled medication and requires a registered patient and prescription.",
                    ]);
                }

                $qty = round((float) $row['quantity'], 2);
                $price = isset($row['unit_price'])
                    ? round((float) $row['unit_price'], 2)
                    : (float) ($medication?->default_selling_price ?? 0);
                $description = trim((string) ($row['description'] ?? $prescriptionItem?->medication_name ?? $medication?->name ?? ''));
                if ($description === '') {
                    throw ValidationException::withMessages(['items' => 'Each pharmacy sale item requires a description or medication.']);
                }

                $lineCents = (int) round($qty * BillingMoney::cents(number_format($price, 2, '.', '')));
                $subtotalCents += $lineCents;
                $prepared[] = [
                    'medication_id' => $medication?->id,
                    'prescription_item_id' => $prescriptionItem?->id,
                    'description' => $description,
                    'quantity' => $qty,
                    'unit_price' => $price,
                    'line_total' => BillingMoney::decimal($lineCents),
                ];
            }

            $discountCents = min($subtotalCents, BillingMoney::cents(number_format((float) ($data['discount'] ?? 0), 2, '.', '')));
            $taxableCents = max(0, $subtotalCents - $discountCents);
            $rateBps = BillingMoney::cents(number_format($taxRate, 2, '.', ''));
            $taxCents = intdiv($taxableCents * $rateBps + 5000, 10000);
            $totalCents = $taxableCents + $taxCents;

            $tenant->increment('pharmacy_sale_sequence');
            $sale = PharmacySale::create([
                'branch_id' => $branchId,
                'patient_id' => $patientId,
                'customer_type' => $customerType,
                'customer_name' => $customerName,
                'customer_phone' => $customerPhone,
                'prescription_id' => $prescription?->id,
                'sale_number' => 'PHM-'.str_pad((string) $tenant->pharmacy_sale_sequence, 6, '0', STR_PAD_LEFT),
                'sale_date' => $data['sale_date'] ?? $context['today'],
                'status' => 'draft',
                'currency' => $currency,
                'subtotal' => BillingMoney::decimal($subtotalCents),
                'discount' => BillingMoney::decimal($discountCents),
                'tax_rate' => $taxRate,
                'tax_amount' => BillingMoney::decimal($taxCents),
                'total' => BillingMoney::decimal($totalCents),
                'notes' => $data['notes'] ?? null,
                'created_by' => request()->user()->id,
            ]);

            $sale->items()->createMany($prepared);
            $access->audit($context, 'sale.created', ['sale_id' => $sale->id, 'branch_id' => $branchId]);

            if (!empty($data['complete'])) {
                return $this->complete($context, $sale->id);
            }

            return $this->find($context, $sale->id);
        }, 3);
    }

    public function complete(array $context, int $id): PharmacySale
    {
        return DB::transaction(function () use ($context, $id) {
            $access = app(PharmacyAccessService::class);
            $inventory = app(PharmacyInventoryService::class);

            $sale = PharmacySale::with('items')
                ->whereIn('branch_id', $context['branches']->pluck('id'))
                ->lockForUpdate()
                ->findOrFail($id);

            if ($sale->status === 'completed') {
                return $this->find($context, $sale->id);
            }
            if ($sale->status !== 'draft') {
                throw ValidationException::withMessages(['status' => 'Only draft pharmacy sales can be completed.']);
            }

            if (!empty($context['features']['medicine_inventory'])) {
                foreach ($sale->items as $item) {
                    if (!$item->medication_id) {
                        continue;
                    }
                    // Avoid double-deducting if this prescription item was already deducted in the dispensing queue.
                    if ($item->prescription_item_id && PharmacyDispenseAllocation::where('prescription_item_id', $item->prescription_item_id)->exists()) {
                        continue;
                    }
                    $medication = Medication::find($item->medication_id);
                    if ($medication && $medication->track_inventory) {
                        $inventory->deductFefo(
                            $context,
                            (int) $sale->branch_id,
                            $medication,
                            (float) $item->quantity,
                            'direct_sale',
                            'pharmacy_sale',
                            $sale->id,
                            'Completed sale '.$sale->sale_number,
                            $item->prescription_item_id,
                            $item->id,
                            (float) $item->unit_price
                        );
                    }
                }
            }

            $sale->status = 'completed';
            $sale->completed_by = request()->user()->id;
            $sale->completed_at = now();
            $sale->save();

            $access->audit($context, 'sale.completed', ['sale_id' => $sale->id, 'branch_id' => $sale->branch_id]);

            return $this->find($context, $sale->id);
        }, 3);
    }

    public function cancel(array $context, int $id): PharmacySale
    {
        return DB::transaction(function () use ($context, $id) {
            $sale = PharmacySale::whereIn('branch_id', $context['branches']->pluck('id'))
                ->lockForUpdate()
                ->findOrFail($id);
            if ($sale->status !== 'draft') {
                throw ValidationException::withMessages(['status' => 'Only draft pharmacy sales can be cancelled.']);
            }
            $sale->status = 'cancelled';
            $sale->save();
            app(PharmacyAccessService::class)->audit($context, 'sale.cancelled', ['sale_id' => $sale->id]);

            return $this->find($context, $sale->id);
        }, 3);
    }

    public function posCheckout(array $pharmacyContext, array $billingContext, array $data): array
    {
        return DB::transaction(function () use ($pharmacyContext, $billingContext, $data) {
            app(BillingLock::class)->acquire((int) $pharmacyContext['clinic']->id);

            $sale = $this->create($pharmacyContext, $data + ['complete' => true]);
            $billing = app(BillingService::class);
            $invoice = $billing->createFromSource($billingContext, 'pharmacy_sale', $sale->id);

            $payNow = $data['pay_now'] ?? true;
            if ($payNow && BillingMoney::cents($invoice->total) > 0) {
                $amount = $data['amount'] ?? $invoice->total;
                $invoice = $billing->payment($billingContext, $invoice->id, [
                    'amount' => number_format((float) $amount, 2, '.', ''),
                    'method' => $data['method'] ?? 'cash',
                    'reference' => $data['reference'] ?? null,
                    'idempotency_key' => $data['idempotency_key'] ?? ('pos-'.$sale->id.'-'.Str::uuid()),
                ]);
            }

            return [
                'sale' => $this->find($pharmacyContext, $sale->id),
                'invoice' => $invoice,
            ];
        }, 5);
    }
}
