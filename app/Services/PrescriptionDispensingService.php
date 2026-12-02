<?php

namespace App\Services;

use App\Models\Prescription;
use App\Support\PrescriptionStatus;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PrescriptionDispensingService
{
    // Absolute totals make retries safe. Stock movements run through PharmacyInventoryService.
    public function dispense(array $c, int $id, array $items, bool $fromPharmacyQueue = false)
    {
        return DB::transaction(function () use ($c, $id, $items, $fromPharmacyQueue) {
            $service = app(PrescriptionService::class);
            $query = $fromPharmacyQueue
                ? Prescription::whereIn('branch_id', $c['branches']->pluck('id'))
                : $service->visible($c);

            $p = $query->lockForUpdate()->findOrFail($id);

            if (!in_array($p->status, [
                PrescriptionStatus::PENDING,
                PrescriptionStatus::PARTIALLY_DISPENSED,
                PrescriptionStatus::DISPENSED,
            ], true)) {
                throw ValidationException::withMessages(['status' => 'This prescription is not in the dispensing queue.']);
            }

            $inventory = app(PharmacyInventoryService::class);

            foreach ($items as $input) {
                $item = $p->items()->find($input['id']);
                if (!$item || !$item->quantity || $input['dispensed_quantity'] < $item->dispensed_quantity || $input['dispensed_quantity'] > $item->quantity) {
                    throw ValidationException::withMessages(['items' => 'Dispensed totals must increase and cannot exceed the prescribed quantity.']);
                }

                $delta = round((float) $input['dispensed_quantity'] - (float) $item->dispensed_quantity, 2);
                $item->dispensed_quantity = $input['dispensed_quantity'];
                $item->status = $item->dispensed_quantity == $item->quantity
                    ? PrescriptionStatus::DISPENSED
                    : ($item->dispensed_quantity > 0 ? PrescriptionStatus::PARTIALLY_DISPENSED : PrescriptionStatus::PENDING);
                $item->save();

                if ($delta > 0) {
                    $inventory->deductForPrescriptionItem($c, $p, $item, $delta);
                }
            }

            $all = $p->items()->get();
            $p->status = $all->every(fn ($i) => $i->status === PrescriptionStatus::DISPENSED)
                ? PrescriptionStatus::DISPENSED
                : ($all->contains(fn ($i) => $i->dispensed_quantity > 0) ? PrescriptionStatus::PARTIALLY_DISPENSED : PrescriptionStatus::PENDING);
            $p->updated_by = request()->user()->id;
            $p->save();

            $service->audit($p, PrescriptionStatus::DISPENSED);

            return $fromPharmacyQueue
                ? app(PharmacyQueueService::class)->find($c, $id)
                : $service->find($c, $id);
        }, 3);
    }
}
