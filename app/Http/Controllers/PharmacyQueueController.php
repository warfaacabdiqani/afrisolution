<?php

namespace App\Http\Controllers;

use App\Services\{PharmacyAccessService, PharmacyQueueService, PrescriptionDispensingService};
use App\Support\PrescriptionStatus;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PharmacyQueueController extends Controller
{
    public function options(Request $request, PharmacyAccessService $access)
    {
        $context = $access->context($request);
        $settings = $access->settings($context);
        $billing = app(\App\Services\ClinicSettingsService::class)->section((int) $context['clinic']->id, 'billing');

        return response()->json([
            'data' => [
                'currency' => $access->currency($context),
                'settings' => $settings,
                'billing' => [
                    'tax_rate' => (float) ($billing['tax_rate'] ?? 0),
                    'payment_methods' => $billing['payment_methods'] ?? ['cash'],
                    'partial_payments' => (bool) ($billing['partial_payments'] ?? true),
                ],
                'statuses' => collect(PharmacyQueueService::QUEUE_STATUSES)
                    ->mapWithKeys(fn ($s) => [$s => config("prescriptions.statuses.$s", ucfirst(str_replace('_', ' ', $s)))])
                    ->all(),
                'movement_types' => [
                    'purchase_receive' => 'Purchase Received',
                    'prescription_dispense' => 'Prescription Dispensed',
                    'direct_sale' => 'Pharmacy Sale',
                    'adjustment_in' => 'Stock In Adjustment',
                    'adjustment_out' => 'Stock Out Adjustment',
                    'expired_writeoff' => 'Expired Write-off',
                    'return_in' => 'Return In',
                ],
                'today' => $context['today'],
            ],
        ]);
    }

    public function stats(Request $request, PharmacyAccessService $access, PharmacyQueueService $queue)
    {
        $context = $access->context($request);
        $data = $request->validate(['branch_id' => 'nullable|integer']);

        return response()->json(['data' => $queue->stats($context, $data['branch_id'] ?? null)]);
    }

    public function patients(Request $request, PharmacyAccessService $access)
    {
        $context = $access->context($request);
        $request->validate(['search' => 'nullable|string|max:100', 'id' => 'nullable|integer']);
        $query = \App\Models\Patient::whereIn('registration_branch_id', $context['branches']->pluck('id'))
            ->where('status', 'active');
        if ($request->filled('id')) {
            $query->whereKey($request->integer('id'));
        }
        foreach (preg_split('/\s+/', trim($request->input('search', ''))) as $word) {
            if ($word === '') {
                continue;
            }
            $like = '%'.$word.'%';
            $query->where(function ($q) use ($like) {
                foreach (['first_name', 'middle_name', 'last_name', 'patient_number', 'phone'] as $field) {
                    $q->orWhere($field, 'like', $like);
                }
            });
        }

        return response()->json([
            'data' => $query->orderBy('first_name')->limit(20)->get()
                ->map(fn ($p) => [
                    'id' => $p->id,
                    'full_name' => $p->full_name,
                    'patient_number' => $p->patient_number,
                    'phone' => $p->phone,
                ]),
        ]);
    }

    public function posCatalog(Request $request, PharmacyAccessService $access)
    {
        $context = $access->context($request);
        $data = $request->validate(['search' => 'nullable|string|max:150', 'branch_id' => 'nullable|integer']);
        $branchId = $access->branchId($context, $data['branch_id'] ?? null);

        $query = \App\Models\Medication::where('active', true);
        if (!empty($data['search'])) {
            $like = '%'.trim($data['search']).'%';
            $query->where(fn ($q) => $q->where('name', 'like', $like)
                ->orWhere('generic_name', 'like', $like)
                ->orWhere('sku', 'like', $like)
                ->orWhere('barcode', 'like', $like));
        }

        $meds = $query->orderBy('name')->limit(40)->get();
        $stockMap = [];
        if (!empty($context['features']['medicine_inventory']) && $meds->isNotEmpty()) {
            $stockMap = \App\Models\PharmacyBatch::where('branch_id', $branchId)
                ->whereIn('medication_id', $meds->pluck('id'))
                ->where('status', 'active')
                ->where('quantity_on_hand', '>', 0)
                ->where(fn ($q) => $q->whereNull('expiry_date')->orWhereDate('expiry_date', '>=', $context['today']))
                ->select('medication_id', \Illuminate\Support\Facades\DB::raw('sum(quantity_on_hand) as stock_on_hand'))
                ->groupBy('medication_id')
                ->pluck('stock_on_hand', 'medication_id')
                ->all();
        }

        return response()->json([
            'data' => $meds->map(fn ($m) => [
                'id' => $m->id,
                'name' => $m->name,
                'generic_name' => $m->generic_name,
                'strength' => $m->strength,
                'dosage_form' => $m->dosage_form,
                'sku' => $m->sku,
                'barcode' => $m->barcode,
                'unit' => $m->unit,
                'default_selling_price' => $m->default_selling_price,
                'track_inventory' => (bool) $m->track_inventory,
                'is_controlled' => (bool) $m->is_controlled,
                'branch_stock' => !empty($context['features']['medicine_inventory']) ? round((float) ($stockMap[$m->id] ?? 0), 2) : null,
            ])->values()->all(),
        ]);
    }

    public function index(Request $request, PharmacyAccessService $access, PharmacyQueueService $queue)
    {
        $context = $access->context($request);
        $filters = $request->validate([
            'search' => 'nullable|string|max:200',
            'status' => ['nullable', Rule::in(PharmacyQueueService::QUEUE_STATUSES)],
            'branch_id' => 'nullable|integer',
            'from' => 'nullable|date_format:Y-m-d',
            'to' => array_filter(['nullable', 'date_format:Y-m-d', $request->filled('from') ? 'after_or_equal:from' : null]),
            'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|between:1,100',
        ]);

        $page = $queue->list($context, $filters);
        $page->through(fn ($prescription) => $queue->formatPrescription($context, $prescription));

        return response()->json(['data' => $page]);
    }

    public function show(Request $request, int $prescription, PharmacyAccessService $access, PharmacyQueueService $queue)
    {
        $context = $access->context($request);
        $record = $queue->find($context, $prescription);

        return response()->json(['data' => $queue->formatPrescription($context, $record)]);
    }

    public function dispense(Request $request, int $prescription, PharmacyAccessService $access, PharmacyQueueService $queue, PrescriptionDispensingService $dispensing)
    {
        $context = $access->context($request, 'prescriptions.dispense');
        $data = $request->validate([
            'items' => 'required|array|min:1|max:50',
            'items.*.id' => 'required|integer',
            'items.*.dispensed_quantity' => 'required|numeric|min:0|max:999999',
        ]);

        $updated = $dispensing->dispense($context, $prescription, $data['items'], true);

        return response()->json(['data' => $queue->formatPrescription($context, $updated)]);
    }
}
