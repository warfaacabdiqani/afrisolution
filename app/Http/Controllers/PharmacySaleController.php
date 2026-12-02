<?php

namespace App\Http\Controllers;

use App\Http\Resources\BillingInvoiceResource;
use App\Services\{BillingService, ClinicAccessService, PharmacyAccessService, PharmacySaleService};
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PharmacySaleController extends Controller
{
    public function index(Request $request, PharmacyAccessService $access, PharmacySaleService $sales)
    {
        $context = $access->context($request);
        $filters = $request->validate([
            'search' => 'nullable|string|max:150',
            'branch_id' => 'nullable|integer',
            'patient_id' => 'nullable|integer',
            'status' => ['nullable', Rule::in(['draft', 'completed', 'cancelled'])],
            'per_page' => 'nullable|integer|between:1,100',
        ]);

        return response()->json(['data' => $sales->list($context, $filters)]);
    }

    public function show(Request $request, int $sale, PharmacyAccessService $access, PharmacySaleService $sales)
    {
        $context = $access->context($request);

        return response()->json(['data' => $sales->find($context, $sale)]);
    }

    public function store(Request $request, PharmacyAccessService $access, PharmacySaleService $sales)
    {
        $context = $access->context($request, 'pharmacy.sales.create');
        $data = $request->validate([
            'tenant_id' => 'prohibited',
            'branch_id' => 'nullable|integer',
            'customer_type' => ['nullable', Rule::in(['patient', 'walk_in'])],
            'patient_id' => 'nullable|integer',
            'customer_name' => 'nullable|string|max:150',
            'customer_phone' => 'nullable|string|max:40',
            'prescription_id' => 'nullable|integer',
            'sale_date' => 'nullable|date_format:Y-m-d',
            'discount' => 'nullable|numeric|decimal:0,2|min:0|max:9999999.99',
            'notes' => 'nullable|string|max:2000',
            'complete' => 'sometimes|boolean',
            'items' => 'required|array|min:1|max:50',
            'items.*.medication_id' => 'nullable|integer',
            'items.*.prescription_item_id' => 'nullable|integer',
            'items.*.description' => 'nullable|string|max:255',
            'items.*.quantity' => 'required|numeric|decimal:0,2|gt:0|max:999999.99',
            'items.*.unit_price' => 'nullable|numeric|decimal:0,2|min:0|max:9999999.99',
        ]);

        if (($data['customer_type'] ?? 'patient') === 'patient' && empty($data['patient_id']) && empty($data['prescription_id'])) {
            return response()->json([
                'message' => 'Select a patient or choose Walk-in customer.',
                'errors' => ['patient_id' => ['Select a patient or choose Walk-in customer.']],
            ], 422);
        }

        return response()->json(['data' => $sales->create($context, $data)], 201);
    }

    public function posCheckout(Request $request, PharmacyAccessService $access, PharmacySaleService $sales)
    {
        $pharmacyContext = $access->context($request, 'pharmacy.sales.create');
        $billingAccess = app(ClinicAccessService::class);
        $billingContext = $billingAccess->authorize($request, 'billing', 'billing.create');

        $data = $request->validate([
            'tenant_id' => 'prohibited',
            'branch_id' => 'nullable|integer',
            'customer_type' => ['required', Rule::in(['patient', 'walk_in'])],
            'patient_id' => 'required_if:customer_type,patient|nullable|integer',
            'customer_name' => 'nullable|string|max:150',
            'customer_phone' => 'nullable|string|max:40',
            'prescription_id' => 'nullable|integer',
            'discount' => 'nullable|numeric|decimal:0,2|min:0|max:9999999.99',
            'notes' => 'nullable|string|max:2000',
            'pay_now' => 'sometimes|boolean',
            'method' => ['required_unless:pay_now,false', 'nullable', Rule::in(['cash', 'card', 'mobile_money', 'bank_transfer'])],
            'amount' => 'nullable|numeric|decimal:0,2|gt:0|max:9999999.99',
            'reference' => 'nullable|string|max:100',
            'idempotency_key' => 'nullable|string|max:100',
            'items' => 'required|array|min:1|max:50',
            'items.*.medication_id' => 'nullable|integer',
            'items.*.prescription_item_id' => 'nullable|integer',
            'items.*.description' => 'nullable|string|max:255',
            'items.*.quantity' => 'required|numeric|decimal:0,2|gt:0|max:999999.99',
            'items.*.unit_price' => 'nullable|numeric|decimal:0,2|min:0|max:9999999.99',
        ]);

        if (($data['pay_now'] ?? true) === true) {
            $billingAccess->authorize($request, 'billing', 'billing.payments');
        }

        $result = $sales->posCheckout($pharmacyContext, $billingContext, $data);

        return response()->json([
            'data' => [
                'sale' => $result['sale'],
                'invoice' => (new BillingInvoiceResource($result['invoice']))->resolve($request),
            ],
        ], 201);
    }

    public function complete(Request $request, int $sale, PharmacyAccessService $access, PharmacySaleService $sales)
    {
        $context = $access->context($request, 'pharmacy.sales.create');

        return response()->json(['data' => $sales->complete($context, $sale)]);
    }

    public function cancel(Request $request, int $sale, PharmacyAccessService $access, PharmacySaleService $sales)
    {
        $context = $access->context($request, 'pharmacy.sales.create');

        return response()->json(['data' => $sales->cancel($context, $sale)]);
    }

    public function invoice(Request $request, int $sale, PharmacyAccessService $access, BillingService $billing)
    {
        $access->context($request, 'pharmacy.sales.create');
        $billingContext = app(ClinicAccessService::class)->authorize($request, 'billing', 'billing.create');
        $invoice = $billing->createFromSource($billingContext, 'pharmacy_sale', $sale);

        return (new BillingInvoiceResource($invoice))->response()->setStatusCode(201);
    }
}
