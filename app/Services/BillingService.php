<?php

namespace App\Services;

use App\Models\{Appointment, BillingDepositAllocation, BillingInvoice, BillingPayment, BillingReceipt, Branch, LabOrder, PharmacySale, SalonAppointment, Tenant};
use App\Services\Billing\{BillingCustomerResolver, BillingDocumentSnapshot, BillingLock, BillingMoney, InvoiceSource};
use App\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** One financial ledger. Registered adapters resolve business workflow records. */
class BillingService
{
    public function visible(array $context)
    {
        abort_unless((int) $context['clinic']->id === app(TenantContext::class)->id(), 403);
        return BillingInvoice::whereIn('branch_id', $context['branches']->pluck('id'));
    }

    public function stats(array $context, $query): array
    {
        $base = clone $query;
        $nonVoid = (clone $base)->whereNull('voided_at');

        $currencies = (clone $nonVoid)
            ->select('currency')
            ->selectRaw('COUNT(*) AS count, COALESCE(SUM(total), 0) AS invoiced, COALESCE(SUM(paid), 0) AS collected, COALESCE(SUM(total - paid), 0) AS outstanding')
            ->groupBy('currency')
            ->orderBy('currency')
            ->get()
            ->map(fn ($row) => [
                'currency' => $row->currency,
                'total_invoiced' => BillingMoney::decimal(BillingMoney::signedCents($row->invoiced)),
                'total_collected' => BillingMoney::decimal(BillingMoney::signedCents($row->collected)),
                'outstanding' => BillingMoney::decimal(BillingMoney::signedCents($row->outstanding)),
                'invoice_count' => (int) $row->count,
            ])
            ->values()
            ->all();

        $statuses = (clone $base)
            ->select('status')
            ->selectRaw('COUNT(*) AS count')
            ->groupBy('status')
            ->pluck('count', 'status')
            ->all();

        return [
            'currencies' => $currencies,
            'unpaid_count' => (int) ($statuses['unpaid'] ?? 0),
            'partial_count' => (int) ($statuses['partial'] ?? 0),
            'paid_count' => (int) ($statuses['paid'] ?? 0),
            'void_count' => (int) ($statuses['void'] ?? 0),
            'total_count' => array_sum(array_map('intval', $statuses)),
        ];
    }

    private function issueInvoice(array $context, Tenant $tenant, Branch $branch, string $sourceType, int $sourceId, array $customer, array $calculation, string $currency, array $auditMetadata = []): BillingInvoice
    {
        $month = now($tenant->timezone)->startOfMonth()->utc();
        $nextMonth = now($tenant->timezone)->startOfMonth()->addMonth()->utc();
        $limit = $context['limits']['invoice_limit'] ?? null;
        if ($limit !== null && BillingInvoice::where('created_at', '>=', $month)->where('created_at', '<', $nextMonth)->count() >= $limit) {
            throw ValidationException::withMessages(['plan' => 'Your monthly invoice limit has been reached.']);
        }
        abort_unless(preg_match('/^[A-Z]{3}$/D', $currency), 422, 'Invalid invoice currency.');

        $settings = app(ClinicSettingsService::class)->section($tenant->id, 'billing');
        do {
            $tenant->increment('billing_invoice_sequence');
            $number = $settings['invoice_prefix'].str_pad((string) $tenant->billing_invoice_sequence, (int) $settings['number_length'], '0', STR_PAD_LEFT);
        } while (BillingInvoice::where('number', $number)->exists());

        $customerType = ! empty($customer['patient_id']) ? 'patient' : (! empty($customer['salon_client_id']) ? 'salon_client' : 'walk_in');

        $invoice = BillingInvoice::create($customer + $calculation['totals'] + [
            'branch_id' => $branch->id,
            'source_type' => $sourceType,
            'source_id' => $sourceId,
            'number' => $number,
            'currency' => $currency,
            'paid' => '0.00',
            'status' => BillingMoney::cents($calculation['totals']['total']) === 0 ? 'paid' : 'unpaid',
            'issued_at' => now(),
            'snapshot_version' => 2,
            'created_by' => request()->user()->id,
            'document_snapshot' => app(BillingDocumentSnapshot::class)->identity($context, $branch->name, $customerType),
        ]);
        $invoice->items()->createMany($calculation['items']);

        app(PlatformService::class)->audit(
            request()->user()->id,
            'billing.invoice.created',
            'tenant',
            $tenant->id,
            ['invoice_id' => $invoice->id, 'source_type' => $sourceType, 'source_id' => $sourceId] + $auditMetadata
        );

        return $invoice;
    }

    private function createReceipt(array $context, Tenant $tenant, BillingInvoice $invoice, BillingPayment $payment, array $settings, string $previousPaid, array $extra = []): BillingReceipt
    {
        do {
            $tenant->increment('billing_receipt_sequence');
            $number = $settings['receipt_prefix'].str_pad((string) $tenant->billing_receipt_sequence, (int) $settings['number_length'], '0', STR_PAD_LEFT);
        } while (BillingReceipt::where('number', $number)->exists());

        $identity = app(BillingDocumentSnapshot::class)->identity(
            $context,
            $invoice->branch->name,
            $invoice->salon_client_id ? 'salon_client' : ($invoice->patient_id ? 'patient' : 'walk_in')
        );

        $paidCents = BillingMoney::cents($invoice->paid);
        $totalCents = BillingMoney::cents($invoice->total);

        return $payment->receipt()->create([
            'invoice_id' => $invoice->id,
            'number' => $number,
            'snapshot' => $identity + [
                'invoice_number' => $invoice->number,
                'customer_name' => $invoice->customer_name,
                'currency' => $invoice->currency,
                'payment_amount' => BillingMoney::decimal(BillingMoney::signedCents($payment->amount)),
                'payment_method' => $payment->method,
                'payment_reference' => $payment->reference,
                'payment_at' => Carbon::parse($payment->paid_at)->utc()->format('Y-m-d\TH:i:s\Z'),
                'invoice_total' => BillingMoney::decimal($totalCents),
                'previously_paid' => $previousPaid,
                'balance_after' => BillingMoney::decimal($totalCents - $paidCents),
                'recorded_by_name' => request()->user()->name,
            ] + $extra,
        ]);
    }

    public function createFromSource(array $context, string $sourceType, int $sourceId): BillingInvoice
    {
        return DB::transaction(function () use ($context, $sourceType, $sourceId) {
            $tenant = app(BillingLock::class)->acquire((int) $context['clinic']->id);
            $adapterClass = config('billing.sources.'.$sourceType);
            abort_unless($adapterClass && is_a($adapterClass, InvoiceSource::class, true), 422, 'Unsupported billing source.');
            $snapshot = app($adapterClass)->snapshot($context, $sourceId);
            abort_unless((int) $snapshot['tenant_id'] === $tenant->id && (int) $snapshot['source_id'] === $sourceId, 422, 'Invalid billing source ownership.');
            $branch = Branch::whereIn('id', $context['branches']->pluck('id'))->findOrFail($snapshot['branch_id']);
            $existing = $this->visible($context)->where('source_type', $sourceType)->where('source_id', $sourceId)->first();
            if ($existing) return $existing->load(['branch', 'items', 'payments.receipt', 'payments.reversal']);
            $customer = app(BillingCustomerResolver::class)->resolve($tenant, $snapshot['customer_type'], $snapshot['customer_id'] !== null ? (int) $snapshot['customer_id'] : null, $branch->id, $snapshot['customer_name'] ?? null);

            $calculation = app(BillingMoney::class)->calculate($snapshot['items'], $snapshot['discount'], $snapshot['tax_rate'], $snapshot['credit'] ?? '0.00');
            foreach ($snapshot['expected_totals'] ?? [] as $field => $value) {
                if (BillingMoney::cents($calculation['totals'][$field]) !== BillingMoney::cents($value)) {
                    throw ValidationException::withMessages(['source' => 'The charge snapshots do not reconcile with the source totals.']);
                }
            }

            $invoice = $this->issueInvoice($context, $tenant, $branch, $sourceType, $sourceId, $customer, $calculation, $snapshot['currency'], $snapshot['audit'] ?? []);
            if (!empty($snapshot['deposit_invoice_id']) && BillingMoney::cents($calculation['totals']['credit']) > 0) {
                BillingDepositAllocation::create([
                    'deposit_invoice_id' => $snapshot['deposit_invoice_id'],
                    'final_invoice_id' => $invoice->id,
                    'amount' => $calculation['totals']['credit'],
                ]);
            }

            return $invoice->load(['branch', 'items', 'payments.receipt', 'payments.reversal']);
        }, 5);
    }

    public function createManual(array $context, array $data): BillingInvoice
    {
        return DB::transaction(function () use ($context, $data) {
            $tenant = app(BillingLock::class)->acquire((int) $context['clinic']->id);
            $branch = Branch::whereIn('id', $context['branches']->pluck('id'))->findOrFail((int) $data['branch_id']);
            $settings = app(ClinicSettingsService::class)->section($tenant->id, 'billing');

            $discount = $data['discount'] ?? '0.00';
            if (($settings['discount_policy'] ?? 'approval_required') === 'disabled' && BillingMoney::cents($discount) > 0) {
                throw ValidationException::withMessages(['discount' => 'Discounts are disabled in billing settings.']);
            }

            $customer = app(BillingCustomerResolver::class)->resolve(
                $tenant,
                $data['customer_type'],
                isset($data['customer_id']) ? (int) $data['customer_id'] : null,
                $branch->id,
                $data['customer_name'] ?? null,
                true
            );

            $charges = collect($data['items'])->map(fn ($item) => [
                'source_type' => 'manual_item',
                'source_id' => null,
                'description' => trim((string) $item['description']),
                'quantity' => (int) $item['quantity'],
                'unit_price' => $item['unit_price'],
            ])->values()->all();

            $calculation = app(BillingMoney::class)->calculate($charges, $discount, $settings['tax_rate'] ?? '0.00');
            $tenant->increment('billing_manual_sequence');
            $sourceId = (int) $tenant->billing_manual_sequence;

            $invoice = $this->issueInvoice($context, $tenant, $branch, 'manual', $sourceId, $customer, $calculation, $settings['currency'], [
                'business_type' => $context['business_type']['slug'] ?? null,
                'branch_id' => $branch->id,
            ]);

            return $invoice->load(['branch', 'items', 'payments.receipt', 'payments.reversal']);
        }, 5);
    }

    public function payment(array $context, int $id, array $data): BillingInvoice
    {
        return DB::transaction(function () use ($context, $id, $data) {
            $tenant = app(BillingLock::class)->acquire((int) $context['clinic']->id);
            $invoice = $this->visible($context)->with('branch')->findOrFail($id);
            $amount = BillingMoney::cents($data['amount']);
            $duplicate = BillingPayment::where('idempotency_key', $data['idempotency_key'])->first();
            if ($duplicate) {
                abort_unless((int) $duplicate->invoice_id === $invoice->id && BillingMoney::cents($duplicate->amount) === $amount
                    && $duplicate->method === $data['method'] && $duplicate->reference === ($data['reference'] ?? null), 409, 'This payment request key was already used.');
                return $invoice->load(['branch', 'items', 'payments.receipt', 'payments.reversal']);
            }
            if (!in_array($invoice->status, ['unpaid', 'partial'], true) || $invoice->voided_at) {
                throw ValidationException::withMessages(['invoice' => 'This invoice cannot receive payments.']);
            }
            $settings = app(ClinicSettingsService::class)->section($context['clinic']->id, 'billing');
            if (!in_array($data['method'], $settings['payment_methods'], true)) throw ValidationException::withMessages(['method' => 'This payment method is disabled.']);
            $balance = BillingMoney::cents($invoice->total) - BillingMoney::cents($invoice->paid);
            if ($amount > $balance || $amount <= 0) throw ValidationException::withMessages(['amount' => 'Payment must be positive and cannot exceed the outstanding balance.']);
            if (!$settings['partial_payments'] && $amount !== $balance) throw ValidationException::withMessages(['amount' => 'Partial payments are disabled.']);

            $previousPaid = BillingMoney::decimal(BillingMoney::cents($invoice->paid));
            $payment = $invoice->payments()->create([
                'amount' => BillingMoney::decimal($amount), 'method' => $data['method'], 'reference' => $data['reference'] ?? null,
                'idempotency_key' => $data['idempotency_key'], 'recorded_by' => request()->user()->id, 'paid_at' => now(),
            ]);
            $paid = BillingMoney::cents($invoice->paid) + $amount;
            $invoice->update(['paid' => BillingMoney::decimal($paid), 'status' => $paid === BillingMoney::cents($invoice->total) ? 'paid' : 'partial']);

            $receipt = $this->createReceipt($context, $tenant, $invoice, $payment, $settings, $previousPaid);

            app(PlatformService::class)->audit(request()->user()->id, 'billing.payment.recorded', 'tenant', $context['clinic']->id, ['invoice_id' => $id, 'amount' => $amount / 100, 'method' => $data['method']]);
            app(PlatformService::class)->audit(request()->user()->id, 'billing.receipt.created', 'tenant', $context['clinic']->id,
                ['invoice_id' => $id, 'payment_id' => $payment->id, 'receipt_id' => $receipt->id, 'receipt_number' => $receipt->number]);

            return $invoice->load(['branch', 'items', 'payments.receipt', 'payments.reversal']);
        }, 5);
    }

    public function voidInvoice(array $context, int $id, string $reason): BillingInvoice
    {
        return DB::transaction(function () use ($context, $id, $reason) {
            $tenant = app(BillingLock::class)->acquire((int) $context['clinic']->id);
            $invoice = $this->visible($context)->with(['branch', 'items', 'payments.receipt', 'payments.reversal'])->findOrFail($id);

            if ($invoice->voided_at || $invoice->status === 'void') {
                throw ValidationException::withMessages(['invoice' => 'This invoice has already been voided.']);
            }
            if (BillingMoney::cents($invoice->paid) > 0) {
                throw ValidationException::withMessages(['invoice' => 'Refund all recorded payments before voiding this invoice.']);
            }

            $invoice->update([
                'status' => 'void',
                'voided_at' => now(),
                'voided_by' => request()->user()->id,
                'void_reason' => trim($reason),
            ]);

            app(PlatformService::class)->audit(request()->user()->id, 'billing.invoice.voided', 'tenant', $tenant->id, [
                'invoice_id' => $invoice->id,
                'number' => $invoice->number,
            ]);

            return $invoice->fresh(['branch', 'items', 'payments.receipt', 'payments.reversal', 'voidedBy']);
        }, 5);
    }

    public function refundPayment(array $context, int $paymentId, array $data): BillingInvoice
    {
        return DB::transaction(function () use ($context, $paymentId, $data) {
            $tenant = app(BillingLock::class)->acquire((int) $context['clinic']->id);
            $settings = app(ClinicSettingsService::class)->section($tenant->id, 'billing');
            if (empty($settings['refunds'])) {
                throw ValidationException::withMessages(['refund' => 'Refunds are disabled in billing settings.']);
            }

            $original = BillingPayment::whereHas('invoice', fn ($q) => $q->whereIn('branch_id', $context['branches']->pluck('id')))
                ->with(['invoice.branch', 'reversal'])
                ->findOrFail($paymentId);
            $invoice = $original->invoice;

            $duplicate = BillingPayment::where('idempotency_key', $data['idempotency_key'])->first();
            if ($duplicate) {
                abort_unless((int) $duplicate->reverses_payment_id === $original->id, 409, 'This refund request key was already used.');
                return $invoice->load(['branch', 'items', 'payments.receipt', 'payments.reversal', 'voidedBy']);
            }

            if (($original->type ?? 'payment') !== 'payment') {
                throw ValidationException::withMessages(['payment' => 'Only received payments can be refunded.']);
            }
            if ($original->reversal) {
                throw ValidationException::withMessages(['payment' => 'This payment has already been refunded.']);
            }
            if ($invoice->voided_at) {
                throw ValidationException::withMessages(['invoice' => 'Voided invoices cannot be refunded.']);
            }

            $previousPaid = BillingMoney::decimal(BillingMoney::cents($invoice->paid));
            $amount = BillingMoney::cents($original->amount);
            $refund = $invoice->payments()->create([
                'type' => 'refund',
                'reverses_payment_id' => $original->id,
                'amount' => BillingMoney::decimal(-$amount),
                'method' => $original->method,
                'reference' => $data['reason'],
                'idempotency_key' => $data['idempotency_key'],
                'recorded_by' => request()->user()->id,
                'paid_at' => now(),
            ]);

            $paid = max(0, BillingMoney::signedCents((string) $invoice->payments()->sum('amount')));
            $invoice->update([
                'paid' => BillingMoney::decimal($paid),
                'status' => $paid === 0 ? 'unpaid' : ($paid >= BillingMoney::cents($invoice->total) ? 'paid' : 'partial'),
            ]);

            $receipt = $this->createReceipt($context, $tenant, $invoice, $refund, $settings, $previousPaid, [
                'reverses_payment_id' => $original->id,
                'refund_reason' => $data['reason'],
            ]);

            app(PlatformService::class)->audit(request()->user()->id, 'billing.payment.refunded', 'tenant', $tenant->id, [
                'invoice_id' => $invoice->id,
                'payment_id' => $original->id,
                'refund_id' => $refund->id,
                'receipt_id' => $receipt->id,
            ]);

            return $invoice->load(['branch', 'items', 'payments.receipt', 'payments.reversal', 'voidedBy']);
        }, 5);
    }

    public function pendingSources(array $context): array
    {
        $branchIds = $context['branches']->pluck('id')->all();
        $billing = app(ClinicSettingsService::class)->section($context['clinic']->id, 'billing');
        $currency = $billing['currency'] ?? 'USD';
        $items = [];

        if (! empty($context['business_modules']['clinical'])) {
            $appointments = Appointment::whereIn('branch_id', $branchIds)
                ->where('status', 'completed')
                ->whereNotExists(function ($q) use ($context) {
                    $q->select(DB::raw(1))->from('billing_invoices')
                        ->whereColumn('billing_invoices.source_id', 'appointments.id')
                        ->where('billing_invoices.tenant_id', $context['clinic']->id)
                        ->where('billing_invoices.source_type', 'clinic_appointment');
                })
                ->with(['patient', 'doctor', 'branch'])
                ->latest('id')
                ->limit(25)
                ->get();

            foreach ($appointments as $apt) {
                $fee = $apt->doctor?->consultation_fee ?? $billing['consultation_fee'] ?? 0;
                $items[] = [
                    'source_type' => 'clinic_appointment',
                    'source_id' => $apt->id,
                    'reference' => $apt->appointment_number,
                    'label' => 'Consultation',
                    'description' => 'Dr. ' . ($apt->doctor?->full_name ?? 'Clinician'),
                    'customer_name' => $apt->patient?->full_name ?? 'Patient',
                    'branch_name' => $apt->branch?->name,
                    'date' => Carbon::parse($apt->starts_at)->toDateString(),
                    'currency' => $currency,
                    'total' => number_format((float) $fee, 2, '.', ''),
                ];
            }

            $labOrders = LabOrder::whereIn('branch_id', $branchIds)
                ->where('status', 'ordered')
                ->whereNotExists(function ($q) use ($context) {
                    $q->select(DB::raw(1))->from('billing_invoices')
                        ->whereColumn('billing_invoices.source_id', 'lab_orders.id')
                        ->where('billing_invoices.tenant_id', $context['clinic']->id)
                        ->where('billing_invoices.source_type', 'lab_order');
                })
                ->with(['patient', 'branch', 'items'])
                ->latest('id')
                ->limit(25)
                ->get();

            foreach ($labOrders as $order) {
                $total = $order->items->sum('unit_price');
                $items[] = [
                    'source_type' => 'lab_order',
                    'source_id' => $order->id,
                    'reference' => $order->order_number,
                    'label' => 'Laboratory',
                    'description' => $order->items->pluck('test_name')->take(2)->join(', ') . ($order->items->count() > 2 ? ' +' . ($order->items->count() - 2) : ''),
                    'customer_name' => $order->patient?->full_name ?? 'Patient',
                    'branch_name' => $order->branch?->name,
                    'date' => $order->order_date?->toDateString(),
                    'currency' => $currency,
                    'total' => number_format((float) $total, 2, '.', ''),
                ];
            }
        }

        if (! empty($context['business_modules']['pharmacy'])) {
            $sales = PharmacySale::whereIn('branch_id', $branchIds)
                ->where('status', 'completed')
                ->whereNotExists(function ($q) use ($context) {
                    $q->select(DB::raw(1))->from('billing_invoices')
                        ->whereColumn('billing_invoices.source_id', 'pharmacy_sales.id')
                        ->where('billing_invoices.tenant_id', $context['clinic']->id)
                        ->where('billing_invoices.source_type', 'pharmacy_sale');
                })
                ->with(['patient', 'branch'])
                ->latest('id')
                ->limit(25)
                ->get();

            foreach ($sales as $sale) {
                $items[] = [
                    'source_type' => 'pharmacy_sale',
                    'source_id' => $sale->id,
                    'reference' => $sale->sale_number,
                    'label' => 'Pharmacy',
                    'description' => 'Pharmacy Sale',
                    'customer_name' => $sale->patient?->full_name ?? $sale->customer_name ?? 'Walk-in Customer',
                    'branch_name' => $sale->branch?->name,
                    'date' => $sale->sale_date?->toDateString() ?? $sale->created_at?->toDateString(),
                    'currency' => $sale->currency ?? $currency,
                    'total' => number_format((float) $sale->total, 2, '.', ''),
                ];
            }
        }

        if (($context['business_type']['slug'] ?? null) === 'beauty-salon') {
            $salonApts = SalonAppointment::whereIn('branch_id', $branchIds)
                ->where('status', 'completed')
                ->whereDoesntHave('invoice')
                ->with(['client', 'branch'])
                ->latest('id')
                ->limit(25)
                ->get();

            foreach ($salonApts as $apt) {
                $items[] = [
                    'source_type' => 'salon_appointment',
                    'source_id' => $apt->id,
                    'reference' => $apt->appointment_number,
                    'label' => 'Appointment',
                    'description' => 'Salon Service',
                    'customer_name' => $apt->client?->full_name ?? 'Client',
                    'branch_name' => $apt->branch?->name,
                    'date' => Carbon::parse($apt->starts_at)->toDateString(),
                    'currency' => $apt->currency ?? $currency,
                    'total' => number_format((float) $apt->total, 2, '.', ''),
                ];
            }
        }

        usort($items, fn ($a, $b) => strcmp((string) ($b['date'] ?? ''), (string) ($a['date'] ?? '')));

        return $items;
    }

    public function refundDepositPayments(array $context, BillingInvoice $invoice, string $idempotencyKey): BillingInvoice
    {
        return DB::transaction(function () use ($context, $invoice, $idempotencyKey) {
            $tenant = app(BillingLock::class)->acquire((int) $context['clinic']->id);
            $invoice = $this->visible($context)->with(['branch', 'payments.reversal'])->findOrFail($invoice->id);
            $settings = app(ClinicSettingsService::class)->section($tenant->id, 'billing');
            if (empty($settings['refunds'])) throw ValidationException::withMessages(['deposit_disposition' => 'Refunds are disabled in billing settings.']);
            foreach ($invoice->payments->where('type', 'payment')->whereNull('reversal') as $original) {
                $key = $idempotencyKey.'-'.$original->id;
                if (BillingPayment::where('idempotency_key', $key)->exists()) continue;
                $previousPaid = BillingMoney::decimal(BillingMoney::cents($invoice->paid));
                $amount = BillingMoney::cents($original->amount);
                $refund = $invoice->payments()->create(['type' => 'refund', 'reverses_payment_id' => $original->id,
                    'amount' => BillingMoney::decimal(-$amount), 'method' => $original->method, 'reference' => $original->reference,
                    'idempotency_key' => $key, 'recorded_by' => request()->user()->id, 'paid_at' => now()]);
                $this->createReceipt($context, $tenant, $invoice, $refund, $settings, $previousPaid, ['reverses_payment_id' => $original->id]);
            }
            $paid = max(0, BillingMoney::signedCents((string) $invoice->payments()->sum('amount')));
            $invoice->update(['paid' => BillingMoney::decimal($paid), 'status' => $paid > 0 ? 'partial' : 'unpaid']);
            app(PlatformService::class)->audit(request()->user()->id, 'billing.deposit.refunded', 'tenant', $tenant->id, ['invoice_id' => $invoice->id]);
            return $invoice->load(['branch', 'items', 'payments.receipt', 'payments.reversal']);
        }, 5);
    }
}
