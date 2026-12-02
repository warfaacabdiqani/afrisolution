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

        return response()->json([
            'data' => [
                'currency' => $access->currency($context),
                'settings' => $settings,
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
