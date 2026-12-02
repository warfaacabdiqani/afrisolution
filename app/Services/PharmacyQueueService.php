<?php

namespace App\Services;

use App\Models\PharmacyBatch;
use App\Models\Prescription;
use App\Support\PrescriptionStatus;
use Illuminate\Support\Facades\DB;

class PharmacyQueueService
{
    public const QUEUE_STATUSES = [
        PrescriptionStatus::PENDING,
        PrescriptionStatus::PARTIALLY_DISPENSED,
        PrescriptionStatus::DISPENSED,
    ];

    public function visible(array $context)
    {
        return Prescription::whereIn('branch_id', $context['branches']->pluck('id'))
            ->whereIn('status', self::QUEUE_STATUSES);
    }

    public function list(array $context, array $filters)
    {
        $query = $this->visible($context);
        $branchId = !empty($filters['branch_id']) ? (int) $filters['branch_id'] : (int) $context['branch']->id;
        abort_unless($context['branches']->contains('id', $branchId), 403);
        $query->where('branch_id', $branchId);

        if (!empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (!empty($filters['from'])) {
            $query->whereDate('prescription_date', '>=', $filters['from']);
        }
        if (!empty($filters['to'])) {
            $query->whereDate('prescription_date', '<=', $filters['to']);
        }
        foreach (preg_split('/\s+/', trim($filters['search'] ?? '')) as $word) {
            if ($word === '') {
                continue;
            }
            $like = '%'.$word.'%';
            $query->where(function ($q) use ($like) {
                $q->where('prescription_number', 'like', $like)
                    ->orWhereHas('patient', fn ($p) => $p->where(function ($p) use ($like) {
                        foreach (['first_name', 'middle_name', 'last_name', 'patient_number', 'phone'] as $field) {
                            $p->orWhere($field, 'like', $like);
                        }
                    }))
                    ->orWhereHas('doctor', fn ($d) => $d->where(function ($d) use ($like) {
                        foreach (['first_name', 'middle_name', 'last_name'] as $field) {
                            $d->orWhere($field, 'like', $like);
                        }
                    }))
                    ->orWhereHas('items', fn ($i) => $i->where('medication_name', 'like', $like));
            });
        }

        return $query->with(['items.medication', 'patient', 'doctor.specialties', 'branch', 'appointment'])
            ->orderByRaw("case when status = 'pending' then 0 when status = 'partially_dispensed' then 1 else 2 end")
            ->orderByDesc('prescription_date')
            ->orderByDesc('id')
            ->paginate((int) ($filters['per_page'] ?? 20));
    }

    public function find(array $context, int $id): Prescription
    {
        return $this->visible($context)
            ->with(['items.medication', 'patient', 'doctor.specialties', 'branch', 'appointment'])
            ->findOrFail($id);
    }

    public function stats(array $context, ?int $branchId = null): array
    {
        $resolvedBranch = $branchId ?: (int) $context['branch']->id;
        abort_unless($context['branches']->contains('id', $resolvedBranch), 403);
        $base = $this->visible($context)->where('branch_id', $resolvedBranch);

        return [
            'pending' => (clone $base)->where('status', PrescriptionStatus::PENDING)->count(),
            'partially_dispensed' => (clone $base)->where('status', PrescriptionStatus::PARTIALLY_DISPENSED)->count(),
            'dispensed' => (clone $base)->where('status', PrescriptionStatus::DISPENSED)->count(),
            'today' => (clone $base)->whereDate('prescription_date', $context['today'])->count(),
        ];
    }

    public function formatPrescription(array $context, Prescription $prescription): array
    {
        $includeStock = !empty($context['features']['medicine_inventory']);
        $stockByMed = [];
        if ($includeStock) {
            $medIds = $prescription->items->pluck('medication_id')->filter()->unique()->values()->all();
            if ($medIds) {
                $today = $context['today'];
                $stockByMed = PharmacyBatch::where('branch_id', $prescription->branch_id)
                    ->whereIn('medication_id', $medIds)
                    ->where('status', 'active')
                    ->where('quantity_on_hand', '>', 0)
                    ->where(fn ($q) => $q->whereNull('expiry_date')->orWhereDate('expiry_date', '>=', $today))
                    ->select('medication_id', DB::raw('sum(quantity_on_hand) as available_quantity'))
                    ->groupBy('medication_id')
                    ->pluck('available_quantity', 'medication_id')
                    ->all();
            }
        }

        $includeClinicalInternal = app(PharmacyAccessService::class)->can($context, 'prescriptions.view');
        $sale = DB::table('pharmacy_sales')
            ->where('tenant_id', $context['clinic']->id)
            ->where('prescription_id', $prescription->id)
            ->where('status', '!=', 'cancelled')
            ->first(['id', 'sale_number', 'status']);

        return [
            'id' => $prescription->id,
            'branch_id' => $prescription->branch_id,
            'patient_id' => $prescription->patient_id,
            'doctor_id' => $prescription->doctor_id,
            'prescription_number' => $prescription->prescription_number,
            'prescription_date' => $prescription->prescription_date->toDateString(),
            'expires_on' => $prescription->expires_on,
            'status' => $prescription->status,
            'notes' => $prescription->notes,
            'internal_notes' => $includeClinicalInternal ? $prescription->internal_notes : null,
            'patient' => [
                'id' => $prescription->patient->id,
                'full_name' => $prescription->patient->full_name,
                'patient_number' => $prescription->patient->patient_number,
                'phone' => $prescription->patient->phone,
                'age' => $prescription->patient->age,
                'gender' => $prescription->patient->gender,
            ],
            'doctor' => [
                'id' => $prescription->doctor->id,
                'full_name' => $prescription->doctor->full_name,
                'specialty' => $prescription->doctor->specialties->pluck('name')->join(', '),
            ],
            'branch' => ['id' => $prescription->branch->id, 'name' => $prescription->branch->name],
            'pharmacy_sale' => $sale ? ['id' => $sale->id, 'sale_number' => $sale->sale_number, 'status' => $sale->status] : null,
            'items' => $prescription->items->map(function ($item) use ($includeStock, $stockByMed) {
                $med = $item->medication;
                return [
                    'id' => $item->id,
                    'medication_id' => $item->medication_id,
                    'medication_name' => $item->medication_name,
                    'strength' => $item->strength,
                    'dosage_form' => $item->dosage_form,
                    'dose' => $item->dose,
                    'route' => $item->route,
                    'frequency' => $item->frequency,
                    'custom_frequency' => $item->custom_frequency,
                    'duration' => $item->duration,
                    'quantity' => $item->quantity,
                    'dispensed_quantity' => $item->dispensed_quantity,
                    'instructions' => $item->instructions,
                    'status' => $item->status,
                    'track_inventory' => $med ? (bool) $med->track_inventory : false,
                    'default_selling_price' => $med?->default_selling_price,
                    'available_stock' => $includeStock && $item->medication_id
                        ? (float) ($stockByMed[$item->medication_id] ?? 0)
                        : null,
                ];
            })->values()->all(),
        ];
    }
}
