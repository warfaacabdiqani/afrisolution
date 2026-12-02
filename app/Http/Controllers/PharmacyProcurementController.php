<?php

namespace App\Http\Controllers;

use App\Services\{PharmacyAccessService, PharmacyProcurementService};
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PharmacyProcurementController extends Controller
{
    public function suppliers(Request $request, PharmacyAccessService $access, PharmacyProcurementService $procurement)
    {
        $context = $access->context($request, null, 'suppliers');
        $filters = $request->validate([
            'search' => 'nullable|string|max:150',
            'status' => ['nullable', Rule::in(['active', 'archived'])],
            'per_page' => 'nullable|integer|between:1,100',
        ]);

        return response()->json(['data' => $procurement->suppliers($context, $filters)]);
    }

    public function saveSupplier(Request $request, PharmacyAccessService $access, PharmacyProcurementService $procurement, ?int $supplier = null)
    {
        $context = $access->context($request, 'pharmacy.suppliers.manage', 'suppliers');
        $data = $request->validate([
            'tenant_id' => 'prohibited',
            'name' => 'required|string|max:150',
            'code' => ['nullable', 'string', 'max:40', 'regex:/^[A-Za-z0-9._-]+$/D', Rule::unique('pharmacy_suppliers')->where('tenant_id', $context['clinic']->id)->ignore($supplier)],
            'contact_name' => 'nullable|string|max:150',
            'phone' => 'nullable|string|max:40',
            'email' => 'nullable|email|max:150',
            'address' => 'nullable|string|max:2000',
            'tax_number' => 'nullable|string|max:80',
            'notes' => 'nullable|string|max:2000',
        ]);

        return response()->json(['data' => $procurement->saveSupplier($context, $data, $supplier)], $supplier ? 200 : 201);
    }

    public function archiveSupplier(Request $request, int $supplier, PharmacyAccessService $access, PharmacyProcurementService $procurement)
    {
        $context = $access->context($request, 'pharmacy.suppliers.manage', 'suppliers');

        return response()->json(['data' => $procurement->archiveSupplier($context, $supplier)]);
    }

    public function purchases(Request $request, PharmacyAccessService $access, PharmacyProcurementService $procurement)
    {
        $context = $access->context($request, null, 'purchases');
        $filters = $request->validate([
            'search' => 'nullable|string|max:150',
            'branch_id' => 'nullable|integer',
            'supplier_id' => 'nullable|integer',
            'status' => ['nullable', Rule::in(['draft', 'ordered', 'partially_received', 'received', 'cancelled'])],
            'per_page' => 'nullable|integer|between:1,100',
        ]);

        return response()->json(['data' => $procurement->purchases($context, $filters)]);
    }

    public function showPurchase(Request $request, int $purchase, PharmacyAccessService $access, PharmacyProcurementService $procurement)
    {
        $context = $access->context($request, null, 'purchases');

        return response()->json(['data' => $procurement->findPurchase($context, $purchase)]);
    }

    public function savePurchase(Request $request, PharmacyAccessService $access, PharmacyProcurementService $procurement, ?int $purchase = null)
    {
        $context = $access->context($request, 'pharmacy.purchases.manage', 'purchases');
        $data = $request->validate([
            'tenant_id' => 'prohibited',
            'branch_id' => 'nullable|integer',
            'supplier_id' => 'required|integer',
            'supplier_invoice_no' => 'nullable|string|max:80',
            'order_date' => 'nullable|date_format:Y-m-d',
            'status' => ['nullable', Rule::in(['draft', 'ordered'])],
            'tax_amount' => 'nullable|numeric|decimal:0,2|min:0|max:9999999.99',
            'notes' => 'nullable|string|max:2000',
            'items' => 'required|array|min:1|max:50',
            'items.*.medication_id' => 'required|integer',
            'items.*.ordered_quantity' => 'required|numeric|decimal:0,2|gt:0|max:9999999.99',
            'items.*.unit_cost' => 'required|numeric|decimal:0,2|min:0|max:9999999.99',
            'items.*.selling_price' => 'nullable|numeric|decimal:0,2|min:0|max:9999999.99',
            'items.*.batch_number' => 'nullable|string|max:80',
            'items.*.expiry_date' => 'nullable|date_format:Y-m-d',
        ]);

        return response()->json(['data' => $procurement->savePurchase($context, $data, $purchase)], $purchase ? 200 : 201);
    }

    public function receivePurchase(Request $request, int $purchase, PharmacyAccessService $access, PharmacyProcurementService $procurement)
    {
        $context = $access->context($request, 'pharmacy.purchases.manage', 'purchases');
        $data = $request->validate([
            'received_date' => 'nullable|date_format:Y-m-d',
            'supplier_invoice_no' => 'nullable|string|max:80',
            'items' => 'required|array|min:1|max:50',
            'items.*.id' => 'required|integer',
            'items.*.receive_quantity' => 'required|numeric|decimal:0,2|gt:0|max:9999999.99',
            'items.*.batch_number' => 'nullable|string|max:80',
            'items.*.expiry_date' => 'nullable|date_format:Y-m-d',
            'items.*.selling_price' => 'nullable|numeric|decimal:0,2|min:0|max:9999999.99',
        ]);

        return response()->json(['data' => $procurement->receivePurchase($context, $purchase, $data)]);
    }

    public function cancelPurchase(Request $request, int $purchase, PharmacyAccessService $access, PharmacyProcurementService $procurement)
    {
        $context = $access->context($request, 'pharmacy.purchases.manage', 'purchases');

        return response()->json(['data' => $procurement->cancelPurchase($context, $purchase)]);
    }
}
