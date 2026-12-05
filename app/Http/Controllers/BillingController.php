<?php

namespace App\Http\Controllers;

use App\Http\Requests\{BillingInvoiceIndexRequest, BillingPaymentRequest, BillingSourceRequest};
use App\Http\Resources\{BillingInvoiceResource, SalonBillingSourceResource};
use App\Models\{BillingPayment, Patient, SalonClient};
use App\Services\{BillingService, ClinicAccessService, ClinicDocumentService, ClinicSettingsService};
use App\Services\Billing\{BillingCustomerResolver, BillingDepositService, SalonBillingAdapter};
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

class BillingController extends Controller
{
    private function billingSettings(array $context): array
    {
        return app(ClinicSettingsService::class)->section($context['clinic']->id, 'billing');
    }

    private function methods(array $context): array
    {
        return $this->billingSettings($context)['payment_methods'] ?? ['cash'];
    }

    private function publicSettings(array $context): array
    {
        $s = $this->billingSettings($context);

        return [
            'currency' => $s['currency'] ?? 'USD',
            'tax_rate' => $s['tax_rate'] ?? 0,
            'discount_policy' => $s['discount_policy'] ?? 'approval_required',
            'partial_payments' => (bool) ($s['partial_payments'] ?? true),
            'refunds' => (bool) ($s['refunds'] ?? false),
        ];
    }

    public function index(BillingInvoiceIndexRequest $request, BillingService $billing)
    {
        $context = app(ClinicAccessService::class)->authorize($request, 'billing');
        $query = $billing->visible($context)->with('branch');
        $filter = $request->validated();

        if (isset($filter['customer_type'], $filter['customer_id'])) {
            [$column, $customerId] = app(BillingCustomerResolver::class)->historyFilter(
                \App\Models\Tenant::findOrFail($context['clinic']->id),
                $filter['customer_type'],
                (int) $filter['customer_id'],
                $context['branches']->pluck('id')->all()
            );
            $query->where($column, $customerId);
        }

        if (! empty($filter['status'])) {
            $query->where('status', $filter['status']);
        }
        if (! empty($filter['source_type'])) {
            $query->where('source_type', $filter['source_type']);
        }
        if (! empty($filter['branch_id'])) {
            abort_unless($context['branches']->contains('id', (int) $filter['branch_id']), 403);
            $query->where('branch_id', (int) $filter['branch_id']);
        }
        $timezone = $context['clinic']->timezone;
        if (! empty($filter['from'])) {
            $start = Carbon::createFromFormat('!Y-m-d', $filter['from'], $timezone)->utc()->format('Y-m-d H:i:s');
            $query->whereRaw('COALESCE(issued_at, created_at) >= ?', [$start]);
        }
        if (! empty($filter['to'])) {
            $end = Carbon::createFromFormat('!Y-m-d', $filter['to'], $timezone)->addDay()->utc()->format('Y-m-d H:i:s');
            $query->whereRaw('COALESCE(issued_at, created_at) < ?', [$end]);
        }
        if (! empty($filter['search'])) {
            $term = '%'.trim($filter['search']).'%';
            $query->where(fn ($q) => $q->where('number', 'like', $term)->orWhere('customer_name', 'like', $term));
        }

        $stats = $billing->stats($context, $query);
        $page = $query->latest('id')->paginate(50)->withQueryString();
        $page->setCollection($page->getCollection()->map(fn ($invoice) => (new BillingInvoiceResource($invoice))->resolve($request)));

        return response()->json([
            'data' => $page,
            'methods' => $this->methods($context),
            'stats' => $stats,
            'settings' => $this->publicSettings($context),
        ]);
    }

    public function show(Request $request, int $id, BillingService $billing)
    {
        $context = app(ClinicAccessService::class)->authorize($request, 'billing');
        $invoice = $billing->visible($context)->with(['branch', 'items', 'payments.receipt', 'payments.recordedBy', 'payments.reversal', 'voidedBy'])->findOrFail($id);

        return (new BillingInvoiceResource($invoice))->additional([
            'methods' => $this->methods($context),
            'settings' => $this->publicSettings($context),
        ]);
    }

    public function store(Request $request, BillingService $billing)
    {
        $context = app(ClinicAccessService::class)->authorize($request, 'billing', 'billing.create');
        $data = $request->validate([
            'tenant_id' => 'prohibited',
            'branch_id' => ['required', 'integer', Rule::in($context['branches']->pluck('id')->all())],
            'customer_type' => ['required', Rule::in(['patient', 'salon_client', 'walk_in'])],
            'customer_id' => ['required_unless:customer_type,walk_in', 'nullable', 'integer', 'min:1'],
            'customer_name' => ['required_if:customer_type,walk_in', 'nullable', 'string', 'max:150'],
            'discount' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:9999999.99'],
            'items' => ['required', 'array', 'min:1', 'max:50'],
            'items.*.description' => ['required', 'string', 'max:255'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:1000000'],
            'items.*.unit_price' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:9999999.99'],
        ]);

        return (new BillingInvoiceResource($billing->createManual($context, $data)))
            ->response()
            ->setStatusCode(201);
    }

    public function customers(Request $request)
    {
        $context = app(ClinicAccessService::class)->authorize($request, 'billing', 'billing.create');
        $data = $request->validate([
            'type' => ['required', Rule::in(['patient', 'salon_client'])],
            'search' => ['nullable', 'string', 'max:100'],
            'branch_id' => ['nullable', 'integer'],
        ]);

        $search = trim((string) ($data['search'] ?? ''));
        $branchIds = $context['branches']->pluck('id')->all();

        if ($data['type'] === 'patient') {
            abort_unless(! empty($context['business_modules']['clinical']), 403);
            $q = Patient::whereIn('registration_branch_id', $branchIds)->where('status', 'active');
            foreach (preg_split('/\s+/', $search) as $word) {
                if ($word !== '') {
                    $q->where(fn ($sub) => $sub
                        ->orWhere('first_name', 'like', "%$word%")
                        ->orWhere('middle_name', 'like', "%$word%")
                        ->orWhere('last_name', 'like', "%$word%")
                        ->orWhere('patient_number', 'like', "%$word%")
                        ->orWhere('phone', 'like', "%$word%"));
                }
            }

            return response()->json([
                'data' => $q->orderBy('first_name')->limit(20)->get()->map(fn ($p) => [
                    'id' => $p->id,
                    'name' => $p->full_name,
                    'code' => $p->patient_number,
                    'phone' => $p->phone,
                ]),
            ]);
        }

        abort_unless(($context['business_type']['slug'] ?? null) === 'beauty-salon', 403);
        $q = SalonClient::whereIn('branch_id', $branchIds)->where('status', 'active');
        if (! empty($data['branch_id'])) {
            abort_unless(in_array((int) $data['branch_id'], $branchIds, true), 403);
            $q->where('branch_id', (int) $data['branch_id']);
        }
        if ($search !== '') {
            $q->where(fn ($sub) => $sub
                ->where('first_name', 'like', "%$search%")
                ->orWhere('last_name', 'like', "%$search%")
                ->orWhere('client_number', 'like', "%$search%")
                ->orWhere('phone', 'like', "%$search%"));
        }

        return response()->json([
            'data' => $q->orderBy('first_name')->limit(20)->get()->map(fn ($c) => [
                'id' => $c->id,
                'name' => $c->full_name,
                'code' => $c->client_number,
                'phone' => $c->phone,
            ]),
        ]);
    }

    public function pending(Request $request, BillingService $billing)
    {
        $context = app(ClinicAccessService::class)->authorize($request, 'billing', 'billing.create');

        return response()->json(['data' => $billing->pendingSources($context)]);
    }

    public function fromSource(BillingSourceRequest $request, string $sourceType, int $sourceId, BillingService $billing)
    {
        $context = app(ClinicAccessService::class)->authorize($request, 'billing', 'billing.create');
        abort_unless(in_array($sourceType, ['clinic_appointment', 'lab_order', 'pharmacy_sale', 'salon_appointment'], true), 404);

        return (new BillingInvoiceResource($billing->createFromSource($context, $sourceType, $sourceId)))
            ->response()
            ->setStatusCode(201);
    }

    public function fromLabOrder(BillingSourceRequest $request, int $order, BillingService $billing)
    {
        $access = app(ClinicAccessService::class);
        $context = $access->authorize($request, 'laboratory');
        $access->authorize($request, 'billing', 'billing.create');

        return (new BillingInvoiceResource($billing->createFromSource($context, 'lab_order', $order)))
            ->response()
            ->setStatusCode(201);
    }

    public function invoicePrint(Request $request, int $id, BillingService $billing, ClinicDocumentService $docs)
    {
        $context = app(ClinicAccessService::class)->authorize($request, 'billing');
        $invoice = $billing->visible($context)->with(['branch', 'items', 'payments.receipt', 'voidedBy'])->findOrFail($id);
        $identity = $invoice->document_snapshot;
        $docData = $docs->data($context['clinic']->id, 'invoice');

        return (new BillingInvoiceResource($invoice))->additional([
            'document' => [
                'identity' => $identity ?? app(BillingDocumentSnapshot::class)->identity(
                    $context,
                    $invoice->branch->name,
                    $invoice->salon_client_id ? 'salon_client' : ($invoice->patient_id ? 'patient' : 'walk_in')
                ),
                'historical_identity_available' => $identity !== null,
                'logo' => $docData['logo'],
                'stamp' => $docData['stamp'],
                'header' => $docData['documents']['invoice_header'] ?? 'Invoice',
                'footer' => $docData['documents']['invoice_footer'] ?? '',
                'show_address' => (bool) ($docData['documents']['show_address'] ?? true),
                'show_phone' => (bool) ($docData['documents']['show_phone'] ?? true),
                'show_email' => (bool) ($docData['documents']['show_email'] ?? true),
            ],
        ]);
    }

    public function receipt(Request $request, int $id, ClinicDocumentService $docs)
    {
        $context = app(ClinicAccessService::class)->authorize($request, 'billing');
        $payment = BillingPayment::whereHas('invoice', fn ($query) => $query->whereIn('branch_id', $context['branches']->pluck('id')))
            ->with('receipt')
            ->findOrFail($id);
        abort_unless($payment->receipt, 404, 'No receipt was issued for this historical payment.');
        $docData = $docs->data($context['clinic']->id, 'receipt');

        return response()->json([
            'data' => [
                'id' => $payment->receipt->id,
                'number' => $payment->receipt->number,
                'payment_id' => $payment->id,
                'invoice_id' => $payment->invoice_id,
                'type' => $payment->type ?? 'payment',
                'snapshot' => $payment->receipt->snapshot,
                'document' => [
                    'logo' => $docData['logo'],
                    'stamp' => $docData['stamp'],
                    'footer' => $docData['documents']['receipt_footer'] ?? '',
                    'show_address' => (bool) ($docData['documents']['show_address'] ?? true),
                    'show_phone' => (bool) ($docData['documents']['show_phone'] ?? true),
                    'show_email' => (bool) ($docData['documents']['show_email'] ?? true),
                ],
            ],
        ]);
    }

    public function fromSalon(BillingSourceRequest $request, int $id, BillingService $billing)
    {
        $context = app(SalonBillingAdapter::class)->context($request);
        return (new BillingInvoiceResource($billing->createFromSource($context, 'salon_appointment', $id)))->response()->setStatusCode(201);
    }

    public function salonDeposit(BillingPaymentRequest $request, int $id, BillingDepositService $deposits)
    {
        $context = app(SalonBillingAdapter::class)->context($request);
        app(ClinicAccessService::class)->authorize($request, 'billing', 'billing.payments');
        return new BillingInvoiceResource($deposits->collect($context, 'salon_appointment_deposit', $id, $request->validated()));
    }

    public function clinicDeposit(BillingPaymentRequest $request, int $appointment, BillingDepositService $deposits)
    {
        $access = app(ClinicAccessService::class);
        $context = $access->authorize($request, 'appointments');
        $access->authorizeBusiness($context, 'consultations');
        $access->authorize($request, 'billing', 'billing.create');
        $access->authorize($request, 'billing', 'billing.payments');
        return new BillingInvoiceResource($deposits->collect($context, 'clinic_appointment_deposit', $appointment, $request->validated()));
    }

    public function salonSources(Request $request, SalonBillingAdapter $adapter)
    {
        $context = $adapter->context($request);
        $request->validate(['page' => 'sometimes|integer|min:1']);
        return SalonBillingSourceResource::collection($adapter->pending($context));
    }

    public function fromClinic(BillingSourceRequest $request, int $appointment, BillingService $billing)
    {
        $access = app(ClinicAccessService::class);
        $context = $access->authorize($request, 'appointments');
        $access->authorizeBusiness($context, 'consultations');
        $access->authorize($request, 'billing', 'billing.create');
        return (new BillingInvoiceResource($billing->createFromSource($context, 'clinic_appointment', $appointment)))->response()->setStatusCode(201);
    }

    public function payment(BillingPaymentRequest $request, int $id, BillingService $billing)
    {
        $context = app(ClinicAccessService::class)->authorize($request, 'billing', 'billing.payments');
        return new BillingInvoiceResource($billing->payment($context, $id, $request->validated()));
    }

    public function voidInvoice(Request $request, int $id, BillingService $billing)
    {
        $context = app(ClinicAccessService::class)->authorize($request, 'billing', 'billing.create');
        $data = $request->validate([
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        return new BillingInvoiceResource($billing->voidInvoice($context, $id, $data['reason']));
    }

    public function refund(Request $request, int $id, BillingService $billing)
    {
        $context = app(ClinicAccessService::class)->authorize($request, 'billing', 'billing.payments');
        $data = $request->validate([
            'reason' => ['required', 'string', 'max:1000'],
            'idempotency_key' => ['required', 'string', 'max:80'],
        ]);

        return new BillingInvoiceResource($billing->refundPayment($context, $id, $data));
    }
}
