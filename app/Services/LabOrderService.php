<?php

namespace App\Services;

use App\Models\{Appointment, Doctor, LabOrder, LabTest, Patient, Tenant};
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class LabOrderService
{
    public function visible(array $c)
    {
        $q = LabOrder::whereIn('branch_id', $c['branches']->pluck('id'));
        if (! app(ClinicAccessService::class)->can($c['permissions'], 'laboratory.view_all_doctors')) {
            $q->whereHas('doctor', fn ($d) => $d->where('user_id', request()->user()->id));
        }

        return $q;
    }

    public function find(array $c, int $id): LabOrder
    {
        return $this->visible($c)
            ->with(['items', 'patient', 'doctor.specialties', 'branch', 'appointment', 'invoice'])
            ->findOrFail($id);
    }

    public function audit(LabOrder $order, string $event): void
    {
        app(PlatformService::class)->audit(
            request()->user()->id,
            'lab_order.'.$event,
            'tenant',
            $order->tenant_id,
            ['lab_order_id' => $order->id, 'branch_id' => $order->branch_id, 'patient_id' => $order->patient_id]
        );
    }

    public function save(array $c, array $data, ?int $id = null): LabOrder
    {
        return DB::transaction(function () use ($c, $data, $id) {
            $tenant = Tenant::lockForUpdate()->findOrFail($c['clinic']->id);
            $order = $id ? $this->visible($c)->lockForUpdate()->findOrFail($id) : new LabOrder;

            if ($id && $order->status !== 'ordered') {
                throw ValidationException::withMessages(['status' => 'Cancelled laboratory orders cannot be edited.']);
            }
            if (! $c['branches']->contains('id', (int) $data['branch_id'])) {
                throw ValidationException::withMessages(['branch_id' => 'Select an accessible branch.']);
            }
            if (! Patient::whereKey($data['patient_id'])->whereIn('registration_branch_id', $c['branches']->pluck('id'))->where('status', 'active')->exists()) {
                throw ValidationException::withMessages(['patient_id' => 'Select an active patient in an accessible branch.']);
            }

            $doctor = Doctor::whereKey($data['doctor_id'])
                ->where('status', 'active')
                ->whereHas('branches', fn ($q) => $q->where('branches.id', $data['branch_id']));
            if (! app(ClinicAccessService::class)->can($c['permissions'], 'laboratory.view_all_doctors')) {
                $doctor->where('user_id', request()->user()->id);
            }
            if (! $doctor->exists()) {
                throw ValidationException::withMessages(['doctor_id' => 'Select an authorized active doctor in this branch.']);
            }

            if (! empty($data['appointment_id']) && ! Appointment::whereKey($data['appointment_id'])
                ->where('branch_id', $data['branch_id'])
                ->where('patient_id', $data['patient_id'])
                ->where('doctor_id', $data['doctor_id'])
                ->exists()) {
                throw ValidationException::withMessages(['appointment_id' => 'The appointment must match this patient, doctor and branch.']);
            }

            foreach ($data['items'] as $i => $item) {
                if (! empty($item['lab_test_id']) && ! LabTest::whereKey($item['lab_test_id'])->where('active', true)->exists()) {
                    throw ValidationException::withMessages(["items.$i.lab_test_id" => 'Select an active laboratory test from this clinic.']);
                }
            }

            $items = $data['items'];
            unset($data['items']);

            $order->fill($data);
            $order->updated_by = request()->user()->id;
            if (! $id) {
                $tenant->increment('lab_order_sequence');
                $order->order_number = 'LAB-'.str_pad($tenant->lab_order_sequence, 6, '0', STR_PAD_LEFT);
                $order->status = 'ordered';
                $order->created_by = request()->user()->id;
            }
            $order->save();
            $order->items()->delete();

            foreach ($items as $item) {
                if (! empty($item['lab_test_id'])) {
                    $test = LabTest::findOrFail($item['lab_test_id']);
                    $item['test_name'] = $test->name;
                    $item['test_code'] = $item['test_code'] ?? $test->code;
                    $item['category'] = $item['category'] ?? $test->category;
                    $item['specimen_type'] = $item['specimen_type'] ?? $test->specimen_type;
                    $item['unit_price'] = $item['unit_price'] ?? $test->price ?? 0;
                }
                $item['unit_price'] = $item['unit_price'] ?? 0;
                $order->items()->create($item);
            }

            $this->audit($order, $id ? 'updated' : 'created');

            return $this->find($c, $order->id);
        }, 3);
    }

    public function cancel(array $c, int $id, string $reason): LabOrder
    {
        return DB::transaction(function () use ($c, $id, $reason) {
            $order = $this->visible($c)->lockForUpdate()->findOrFail($id);
            if ($order->status !== 'ordered') {
                throw ValidationException::withMessages(['status' => 'This laboratory order is already cancelled.']);
            }

            $order->status = 'cancelled';
            $order->cancelled_by = request()->user()->id;
            $order->cancelled_at = now();
            $order->cancellation_reason = $reason;
            $order->updated_by = request()->user()->id;
            $order->save();

            $this->audit($order, 'cancelled');

            return $this->find($c, $id);
        }, 3);
    }
}
