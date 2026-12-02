<?php

namespace App\Services;

use App\Models\{Medication, PharmacyBatch, PharmacyDispenseAllocation, PharmacyStockMovement, Prescription, PrescriptionItem};
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PharmacyInventoryService
{
    public function medications(array $context, array $filters)
    {
        $branchId = app(PharmacyAccessService::class)->branchId($context, !empty($filters['branch_id']) ? (int) $filters['branch_id'] : null);
        $today = $context['today'];
        $query = Medication::query();
        if (!empty($filters['search'])) {
            $like = '%'.trim($filters['search']).'%';
            $query->where(fn ($q) => $q->where('name', 'like', $like)
                ->orWhere('generic_name', 'like', $like)
                ->orWhere('sku', 'like', $like)
                ->orWhere('barcode', 'like', $like)
                ->orWhere('category', 'like', $like));
        }
        if (isset($filters['active'])) {
            $query->where('active', (bool) $filters['active']);
        }

        $page = $query->orderBy('name')->paginate((int) ($filters['per_page'] ?? 25));
        $medIds = collect($page->items())->pluck('id')->all();

        $stockMap = $medIds ? PharmacyBatch::where('branch_id', $branchId)
            ->whereIn('medication_id', $medIds)
            ->where('status', 'active')
            ->where('quantity_on_hand', '>', 0)
            ->where(fn ($q) => $q->whereNull('expiry_date')->orWhereDate('expiry_date', '>=', $today))
            ->select('medication_id', DB::raw('sum(quantity_on_hand) as stock_on_hand'), DB::raw('min(expiry_date) as nearest_expiry'))
            ->groupBy('medication_id')
            ->get()
            ->keyBy('medication_id') : collect();

        $settings = app(PharmacyAccessService::class)->settings($context);
        $defaultThreshold = (float) ($settings['low_stock_threshold'] ?? 10);

        $page->through(function (Medication $med) use ($stockMap, $defaultThreshold) {
            $summary = $stockMap->get($med->id);
            $onHand = (float) ($summary->stock_on_hand ?? 0);
            $threshold = $med->reorder_level !== null ? (float) $med->reorder_level : $defaultThreshold;

            return $med->toArray() + [
                'branch_stock' => round($onHand, 2),
                'nearest_expiry' => $summary?->nearest_expiry,
                'effective_reorder_level' => $threshold,
                'low_stock' => $med->track_inventory && $onHand <= $threshold,
            ];
        });

        return $page;
    }

    public function saveMedication(array $context, array $data, ?int $id = null): Medication
    {
        $medication = $id ? Medication::findOrFail($id) : new Medication;
        $medication->fill($data);
        $medication->save();
        app(PharmacyAccessService::class)->audit($context, $id ? 'medication.updated' : 'medication.created', ['medication_id' => $medication->id]);

        return $medication;
    }

    public function batches(array $context, array $filters)
    {
        $branchId = app(PharmacyAccessService::class)->branchId($context, !empty($filters['branch_id']) ? (int) $filters['branch_id'] : null);
        $query = PharmacyBatch::with(['medication', 'branch'])->where('branch_id', $branchId);
        if (!empty($filters['medication_id'])) {
            $query->where('medication_id', (int) $filters['medication_id']);
        }
        if (!empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (!empty($filters['search'])) {
            $like = '%'.trim($filters['search']).'%';
            $query->where(fn ($q) => $q->where('batch_number', 'like', $like)
                ->orWhereHas('medication', fn ($m) => $m->where('name', 'like', $like)->orWhere('sku', 'like', $like)));
        }

        return $query->orderByRaw('case when expiry_date is null then 1 else 0 end')
            ->orderBy('expiry_date')
            ->orderByDesc('id')
            ->paginate((int) ($filters['per_page'] ?? 25));
    }

    public function addBatch(array $context, array $data, string $movementType = 'adjustment_in', ?string $referenceType = null, ?int $referenceId = null, ?string $reason = null): PharmacyBatch
    {
        return DB::transaction(function () use ($context, $data, $movementType, $referenceType, $referenceId, $reason) {
            $access = app(PharmacyAccessService::class);
            $branchId = $access->branchId($context, (int) ($data['branch_id'] ?? $context['branch']->id));
            $access->activeBranch($context, $branchId);
            $medication = $access->activeMedication((int) $data['medication_id']);
            $settings = $access->settings($context);

            if (!empty($settings['require_batch']) && empty(trim((string) ($data['batch_number'] ?? '')))) {
                throw ValidationException::withMessages(['batch_number' => 'Batch number is required by clinic pharmacy settings.']);
            }
            if (!empty($settings['require_expiry']) && empty($data['expiry_date'])) {
                throw ValidationException::withMessages(['expiry_date' => 'Expiry date is required by clinic pharmacy settings.']);
            }

            $qty = round((float) $data['quantity'], 2);
            $batch = PharmacyBatch::create([
                'branch_id' => $branchId,
                'medication_id' => $medication->id,
                'batch_number' => !empty($data['batch_number']) ? trim((string) $data['batch_number']) : null,
                'expiry_date' => $data['expiry_date'] ?? null,
                'quantity_received' => $qty,
                'quantity_on_hand' => $qty,
                'unit_cost' => round((float) ($data['unit_cost'] ?? $medication->default_cost_price ?? 0), 2),
                'selling_price' => isset($data['selling_price']) ? round((float) $data['selling_price'], 2) : $medication->default_selling_price,
                'status' => !empty($data['expiry_date']) && Carbon::parse($data['expiry_date'])->lt(Carbon::parse($context['today'])) ? 'expired' : 'active',
                'received_at' => now(),
                'created_by' => request()->user()->id,
            ]);

            $this->recordMovement($context, $branchId, $medication->id, $batch->id, $movementType, $qty, $referenceType, $referenceId, $reason ?? 'Batch stock received');
            $access->audit($context, 'batch.created', ['batch_id' => $batch->id, 'medication_id' => $medication->id, 'branch_id' => $branchId]);

            return $batch->load(['medication', 'branch']);
        }, 3);
    }

    public function adjustBatch(array $context, int $batchId, array $data): PharmacyBatch
    {
        return DB::transaction(function () use ($context, $batchId, $data) {
            $access = app(PharmacyAccessService::class);
            $batch = PharmacyBatch::whereIn('branch_id', $context['branches']->pluck('id'))
                ->lockForUpdate()
                ->findOrFail($batchId);

            $type = $data['movement_type'];
            $qty = round((float) ($data['quantity'] ?? 0), 2);
            $delta = 0.0;

            if ($type === 'adjustment_in' || $type === 'return_in') {
                $delta = $qty;
                $batch->quantity_on_hand = round((float) $batch->quantity_on_hand + $qty, 2);
                if ($batch->status === 'depleted' && $batch->quantity_on_hand > 0) {
                    $batch->status = 'active';
                }
            } elseif ($type === 'adjustment_out' || $type === 'expired_writeoff') {
                $settings = $access->settings($context);
                if ((float) $batch->quantity_on_hand < $qty && empty($settings['allow_negative_stock'])) {
                    throw ValidationException::withMessages(['quantity' => 'Batch quantity on hand is insufficient for this adjustment.']);
                }
                $delta = -$qty;
                $batch->quantity_on_hand = round((float) $batch->quantity_on_hand - $qty, 2);
                if ($type === 'expired_writeoff') {
                    $batch->status = 'expired';
                } elseif ((float) $batch->quantity_on_hand <= 0) {
                    $batch->status = 'depleted';
                }
            } elseif ($type === 'quarantine') {
                $batch->status = 'quarantined';
            }

            $batch->save();

            if ($delta != 0.0) {
                $this->recordMovement($context, $batch->branch_id, $batch->medication_id, $batch->id, $type, $delta, 'pharmacy_batch', $batch->id, $data['reason']);
            }
            $access->audit($context, 'batch.adjusted', ['batch_id' => $batch->id, 'movement_type' => $type, 'branch_id' => $batch->branch_id]);

            return $batch->load(['medication', 'branch']);
        }, 3);
    }

    public function movements(array $context, array $filters)
    {
        $branchId = app(PharmacyAccessService::class)->branchId($context, !empty($filters['branch_id']) ? (int) $filters['branch_id'] : null);
        $query = PharmacyStockMovement::with(['medication', 'batch', 'actor'])
            ->where('branch_id', $branchId);
        if (!empty($filters['medication_id'])) {
            $query->where('medication_id', (int) $filters['medication_id']);
        }
        if (!empty($filters['movement_type'])) {
            $query->where('movement_type', $filters['movement_type']);
        }

        return $query->orderByDesc('id')->paginate((int) ($filters['per_page'] ?? 30));
    }

    public function alerts(array $context, ?int $requestedBranchId = null): array
    {
        $access = app(PharmacyAccessService::class);
        $branchId = $access->branchId($context, $requestedBranchId);
        $settings = $access->settings($context);
        $today = Carbon::parse($context['today']);
        $expiryCutoff = $today->copy()->addDays((int) ($settings['expiry_warning_days'] ?? 30))->toDateString();
        $defaultThreshold = (float) ($settings['low_stock_threshold'] ?? 10);

        $stockByMed = PharmacyBatch::where('branch_id', $branchId)
            ->where('status', 'active')
            ->where('quantity_on_hand', '>', 0)
            ->where(fn ($q) => $q->whereNull('expiry_date')->orWhereDate('expiry_date', '>=', $today->toDateString()))
            ->select('medication_id', DB::raw('sum(quantity_on_hand) as stock_on_hand'))
            ->groupBy('medication_id')
            ->pluck('stock_on_hand', 'medication_id')
            ->all();

        $lowStock = Medication::where('active', true)
            ->where('track_inventory', true)
            ->orderBy('name')
            ->get()
            ->map(function (Medication $med) use ($stockByMed, $defaultThreshold) {
                $onHand = round((float) ($stockByMed[$med->id] ?? 0), 2);
                $threshold = $med->reorder_level !== null ? (float) $med->reorder_level : $defaultThreshold;

                return [
                    'medication_id' => $med->id,
                    'name' => $med->name,
                    'sku' => $med->sku,
                    'unit' => $med->unit,
                    'stock_on_hand' => $onHand,
                    'reorder_level' => $threshold,
                    'out_of_stock' => $onHand <= 0,
                ];
            })
            ->filter(fn ($row) => $row['stock_on_hand'] <= $row['reorder_level'])
            ->values()
            ->all();

        $expiringBatches = PharmacyBatch::with('medication')
            ->where('branch_id', $branchId)
            ->where('status', 'active')
            ->where('quantity_on_hand', '>', 0)
            ->whereNotNull('expiry_date')
            ->whereDate('expiry_date', '<=', $expiryCutoff)
            ->orderBy('expiry_date')
            ->get()
            ->map(fn (PharmacyBatch $b) => [
                'batch_id' => $b->id,
                'medication_id' => $b->medication_id,
                'medication_name' => $b->medication->name,
                'batch_number' => $b->batch_number,
                'expiry_date' => $b->expiry_date->toDateString(),
                'quantity_on_hand' => (float) $b->quantity_on_hand,
                'expired' => $b->expiry_date->lt($today),
            ])
            ->values()
            ->all();

        return [
            'branch_id' => $branchId,
            'low_stock_threshold' => $defaultThreshold,
            'expiry_warning_days' => (int) ($settings['expiry_warning_days'] ?? 30),
            'low_stock' => $lowStock,
            'expiring_batches' => $expiringBatches,
        ];
    }

    public function deductForPrescriptionItem(array $context, Prescription $prescription, PrescriptionItem $item, float $delta): void
    {
        if ($delta <= 0 || !$item->medication_id || empty($context['features']['medicine_inventory'])) {
            return;
        }
        $settings = app(PharmacyAccessService::class)->settings($context);
        if (empty($settings['deduct_on_dispensing'])) {
            return;
        }
        $medication = Medication::find($item->medication_id);
        if (!$medication || !$medication->track_inventory) {
            return;
        }

        $this->deductFefo(
            $context,
            (int) $prescription->branch_id,
            $medication,
            $delta,
            'prescription_dispense',
            'prescription_item',
            $item->id,
            'Dispensed for '.$prescription->prescription_number,
            $item->id,
            null,
            (float) ($medication->default_selling_price ?? 0)
        );
    }

    public function deductFefo(
        array $context,
        int $branchId,
        Medication $medication,
        float $quantity,
        string $movementType,
        string $referenceType,
        int $referenceId,
        string $reason,
        ?int $prescriptionItemId = null,
        ?int $saleItemId = null,
        float $unitPrice = 0
    ): void {
        if ($quantity <= 0 || !$medication->track_inventory) {
            return;
        }
        $settings = app(PharmacyAccessService::class)->settings($context);
        $today = $context['today'];

        $batches = PharmacyBatch::where('branch_id', $branchId)
            ->where('medication_id', $medication->id)
            ->where('status', 'active')
            ->where('quantity_on_hand', '>', 0)
            ->where(fn ($q) => $q->whereNull('expiry_date')->orWhereDate('expiry_date', '>=', $today))
            ->orderByRaw('case when expiry_date is null then 1 else 0 end')
            ->orderBy('expiry_date')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $remaining = round($quantity, 2);
        foreach ($batches as $batch) {
            if ($remaining <= 0) {
                break;
            }
            $take = min($remaining, (float) $batch->quantity_on_hand);
            if ($take <= 0) {
                continue;
            }
            $batch->quantity_on_hand = round((float) $batch->quantity_on_hand - $take, 2);
            if ((float) $batch->quantity_on_hand <= 0) {
                $batch->status = 'depleted';
            }
            $batch->save();

            $this->recordMovement($context, $branchId, $medication->id, $batch->id, $movementType, -$take, $referenceType, $referenceId, $reason);

            PharmacyDispenseAllocation::create([
                'branch_id' => $branchId,
                'medication_id' => $medication->id,
                'batch_id' => $batch->id,
                'prescription_item_id' => $prescriptionItemId,
                'sale_item_id' => $saleItemId,
                'quantity' => $take,
                'unit_cost' => (float) $batch->unit_cost,
                'unit_price' => $unitPrice > 0 ? $unitPrice : (float) ($batch->selling_price ?? $medication->default_selling_price ?? 0),
                'actor_id' => request()->user()->id,
                'created_at' => now(),
            ]);

            $remaining = round($remaining - $take, 2);
        }

        if ($remaining > 0) {
            if (empty($settings['allow_negative_stock'])) {
                throw ValidationException::withMessages([
                    'stock' => "Insufficient non-expired stock in this branch for {$medication->name}.",
                ]);
            }

            $this->recordMovement($context, $branchId, $medication->id, null, $movementType, -$remaining, $referenceType, $referenceId, $reason.' (negative stock override)');
            PharmacyDispenseAllocation::create([
                'branch_id' => $branchId,
                'medication_id' => $medication->id,
                'batch_id' => null,
                'prescription_item_id' => $prescriptionItemId,
                'sale_item_id' => $saleItemId,
                'quantity' => $remaining,
                'unit_cost' => (float) ($medication->default_cost_price ?? 0),
                'unit_price' => $unitPrice > 0 ? $unitPrice : (float) ($medication->default_selling_price ?? 0),
                'actor_id' => request()->user()->id,
                'created_at' => now(),
            ]);
        }
    }

    public function branchBalance(int $branchId, int $medicationId): float
    {
        return round((float) PharmacyBatch::where('branch_id', $branchId)
            ->where('medication_id', $medicationId)
            ->where('status', 'active')
            ->sum('quantity_on_hand'), 2);
    }

    private function recordMovement(
        array $context,
        int $branchId,
        int $medicationId,
        ?int $batchId,
        string $movementType,
        float $delta,
        ?string $referenceType,
        ?int $referenceId,
        ?string $reason
    ): PharmacyStockMovement {
        return PharmacyStockMovement::create([
            'branch_id' => $branchId,
            'medication_id' => $medicationId,
            'batch_id' => $batchId,
            'movement_type' => $movementType,
            'quantity_delta' => round($delta, 2),
            'balance_after' => $this->branchBalance($branchId, $medicationId),
            'reference_type' => $referenceType,
            'reference_id' => $referenceId,
            'reason' => $reason,
            'actor_id' => request()->user()->id,
            'created_at' => now(),
        ]);
    }
}
