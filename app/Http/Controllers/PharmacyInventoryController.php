<?php

namespace App\Http\Controllers;

use App\Services\{PharmacyAccessService, PharmacyInventoryService};
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PharmacyInventoryController extends Controller
{
    public function medications(Request $request, PharmacyAccessService $access, PharmacyInventoryService $inventory)
    {
        $context = $access->context($request, null, 'medicine_inventory');
        $filters = $request->validate([
            'search' => 'nullable|string|max:150',
            'active' => 'sometimes|boolean',
            'branch_id' => 'nullable|integer',
            'per_page' => 'nullable|integer|between:1,100',
        ]);

        return response()->json(['data' => $inventory->medications($context, $filters)]);
    }

    public function saveMedication(Request $request, PharmacyAccessService $access, PharmacyInventoryService $inventory, ?int $medication = null)
    {
        $context = $access->context($request, 'pharmacy.inventory.manage', 'medicine_inventory');
        $data = $request->validate([
            'tenant_id' => 'prohibited',
            'name' => 'required|string|max:255',
            'generic_name' => 'nullable|string|max:255',
            'strength' => 'nullable|string|max:100',
            'dosage_form' => 'nullable|string|max:100',
            'sku' => [
                'nullable', 'string', 'max:60', 'regex:/^[A-Za-z0-9._-]+$/D',
                Rule::unique('medications')->where('tenant_id', $context['clinic']->id)->ignore($medication),
            ],
            'barcode' => 'nullable|string|max:80',
            'category' => 'nullable|string|max:100',
            'unit' => 'required|string|max:50',
            'reorder_level' => 'nullable|numeric|decimal:0,2|min:0|max:9999999.99',
            'default_cost_price' => 'nullable|numeric|decimal:0,2|min:0|max:9999999.99',
            'default_selling_price' => 'nullable|numeric|decimal:0,2|min:0|max:9999999.99',
            'track_inventory' => 'required|boolean',
            'is_controlled' => 'required|boolean',
            'active' => 'required|boolean',
        ]);

        $saved = $inventory->saveMedication($context, $data, $medication);

        return response()->json(['data' => $saved], $medication ? 200 : 201);
    }

    public function batches(Request $request, PharmacyAccessService $access, PharmacyInventoryService $inventory)
    {
        $context = $access->context($request, null, 'medicine_inventory');
        $filters = $request->validate([
            'search' => 'nullable|string|max:150',
            'medication_id' => 'nullable|integer',
            'branch_id' => 'nullable|integer',
            'status' => ['nullable', Rule::in(['active', 'depleted', 'expired', 'quarantined'])],
            'per_page' => 'nullable|integer|between:1,100',
        ]);

        return response()->json(['data' => $inventory->batches($context, $filters)]);
    }

    public function storeBatch(Request $request, PharmacyAccessService $access, PharmacyInventoryService $inventory)
    {
        $context = $access->context($request, 'pharmacy.inventory.manage', 'medicine_inventory');
        $data = $request->validate([
            'tenant_id' => 'prohibited',
            'branch_id' => 'nullable|integer',
            'medication_id' => 'required|integer',
            'batch_number' => 'nullable|string|max:80',
            'expiry_date' => 'nullable|date_format:Y-m-d',
            'quantity' => 'required|numeric|decimal:0,2|gt:0|max:9999999.99',
            'unit_cost' => 'nullable|numeric|decimal:0,2|min:0|max:9999999.99',
            'selling_price' => 'nullable|numeric|decimal:0,2|min:0|max:9999999.99',
            'reason' => 'nullable|string|max:500',
        ]);

        $batch = $inventory->addBatch($context, $data, 'adjustment_in', 'manual_batch', null, $data['reason'] ?? 'Opening / manual batch stock');

        return response()->json(['data' => $batch], 201);
    }

    public function adjustBatch(Request $request, int $batch, PharmacyAccessService $access, PharmacyInventoryService $inventory)
    {
        $context = $access->context($request, 'pharmacy.batches.adjust', 'medicine_inventory');
        $data = $request->validate([
            'movement_type' => ['required', Rule::in(['adjustment_in', 'adjustment_out', 'expired_writeoff', 'return_in', 'quarantine'])],
            'quantity' => ['required_unless:movement_type,quarantine', 'nullable', 'numeric', 'decimal:0,2', 'gt:0', 'max:9999999.99'],
            'reason' => 'required|string|max:500',
        ]);

        return response()->json(['data' => $inventory->adjustBatch($context, $batch, $data)]);
    }

    public function movements(Request $request, PharmacyAccessService $access, PharmacyInventoryService $inventory)
    {
        $context = $access->context($request, null, 'medicine_inventory');
        $filters = $request->validate([
            'branch_id' => 'nullable|integer',
            'medication_id' => 'nullable|integer',
            'movement_type' => 'nullable|string|max:30',
            'per_page' => 'nullable|integer|between:1,100',
        ]);

        return response()->json(['data' => $inventory->movements($context, $filters)]);
    }

    public function alerts(Request $request, PharmacyAccessService $access, PharmacyInventoryService $inventory)
    {
        $context = $access->context($request, null, 'stock_alerts');
        $data = $request->validate(['branch_id' => 'nullable|integer']);

        return response()->json(['data' => $inventory->alerts($context, $data['branch_id'] ?? null)]);
    }
}
