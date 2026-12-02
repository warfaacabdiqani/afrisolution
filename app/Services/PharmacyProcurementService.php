<?php

namespace App\Services;

use App\Models\{PharmacyPurchase, PharmacySupplier, Tenant};
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PharmacyProcurementService
{
    public function suppliers(array $context, array $filters)
    {
        $query = PharmacySupplier::query();
        if (!empty($filters['search'])) {
            $like = '%'.trim($filters['search']).'%';
            $query->where(fn ($q) => $q->where('name', 'like', $like)
                ->orWhere('code', 'like', $like)
                ->orWhere('contact_name', 'like', $like)
                ->orWhere('phone', 'like', $like));
        }
        if (!empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        return $query->orderBy('name')->paginate((int) ($filters['per_page'] ?? 25));
    }

    public function saveSupplier(array $context, array $data, ?int $id = null): PharmacySupplier
    {
        $supplier = $id ? PharmacySupplier::findOrFail($id) : new PharmacySupplier;
        $supplier->fill($data);
        $supplier->save();
        app(PharmacyAccessService::class)->audit($context, $id ? 'supplier.updated' : 'supplier.created', ['supplier_id' => $supplier->id]);

        return $supplier;
    }

    public function archiveSupplier(array $context, int $id): PharmacySupplier
    {
        $supplier = PharmacySupplier::findOrFail($id);
        $supplier->status = $supplier->status === 'archived' ? 'active' : 'archived';
        $supplier->save();
        app(PharmacyAccessService::class)->audit($context, 'supplier.'.$supplier->status, ['supplier_id' => $supplier->id]);

        return $supplier;
    }

    public function purchases(array $context, array $filters)
    {
        $branchId = app(PharmacyAccessService::class)->branchId($context, !empty($filters['branch_id']) ? (int) $filters['branch_id'] : null);
        $query = PharmacyPurchase::with(['supplier', 'branch', 'items.medication'])
            ->where('branch_id', $branchId);

        if (!empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (!empty($filters['supplier_id'])) {
            $query->where('supplier_id', (int) $filters['supplier_id']);
        }
        if (!empty($filters['search'])) {
            $like = '%'.trim($filters['search']).'%';
            $query->where(fn ($q) => $q->where('purchase_number', 'like', $like)
                ->orWhere('supplier_invoice_no', 'like', $like)
                ->orWhereHas('supplier', fn ($s) => $s->where('name', 'like', $like)));
        }

        return $query->orderByDesc('order_date')->orderByDesc('id')->paginate((int) ($filters['per_page'] ?? 20));
    }

    public function findPurchase(array $context, int $id): PharmacyPurchase
    {
        return PharmacyPurchase::with(['supplier', 'branch', 'items.medication', 'creator', 'receiver'])
            ->whereIn('branch_id', $context['branches']->pluck('id'))
            ->findOrFail($id);
    }

    public function savePurchase(array $context, array $data, ?int $id = null): PharmacyPurchase
    {
        return DB::transaction(function () use ($context, $data, $id) {
            $access = app(PharmacyAccessService::class);
            $tenant = Tenant::lockForUpdate()->findOrFail($context['clinic']->id);
            $branchId = $access->branchId($context, (int) ($data['branch_id'] ?? $context['branch']->id));
            $access->activeBranch($context, $branchId);

            $supplier = PharmacySupplier::where('status', 'active')->findOrFail((int) $data['supplier_id']);

            $purchase = $id
                ? PharmacyPurchase::whereIn('branch_id', $context['branches']->pluck('id'))->lockForUpdate()->findOrFail($id)
                : new PharmacyPurchase;

            if ($id && !in_array($purchase->status, ['draft', 'ordered'], true)) {
                throw ValidationException::withMessages(['status' => 'Only draft or ordered purchases can be edited.']);
            }

            $itemsInput = $data['items'];
            $subtotal = 0.0;
            $prepared = [];
            foreach ($itemsInput as $row) {
                $medication = $access->activeMedication((int) $row['medication_id']);
                $qty = round((float) $row['ordered_quantity'], 2);
                $cost = round((float) $row['unit_cost'], 2);
                $subtotal = round($subtotal + ($qty * $cost), 2);
                $prepared[] = [
                    'medication_id' => $medication->id,
                    'ordered_quantity' => $qty,
                    'unit_cost' => $cost,
                    'selling_price' => isset($row['selling_price']) ? round((float) $row['selling_price'], 2) : $medication->default_selling_price,
                    'batch_number' => $row['batch_number'] ?? null,
                    'expiry_date' => $row['expiry_date'] ?? null,
                ];
            }

            $taxAmount = round((float) ($data['tax_amount'] ?? 0), 2);
            $purchase->fill([
                'branch_id' => $branchId,
                'supplier_id' => $supplier->id,
                'supplier_invoice_no' => $data['supplier_invoice_no'] ?? null,
                'order_date' => $data['order_date'] ?? $context['today'],
                'status' => $data['status'] ?? 'ordered',
                'subtotal' => $subtotal,
                'tax_amount' => $taxAmount,
                'total' => round($subtotal + $taxAmount, 2),
                'notes' => $data['notes'] ?? null,
            ]);

            if (!$id) {
                $tenant->increment('pharmacy_purchase_sequence');
                $purchase->purchase_number = 'PO-'.str_pad((string) $tenant->pharmacy_purchase_sequence, 6, '0', STR_PAD_LEFT);
                $purchase->created_by = request()->user()->id;
            }
            $purchase->save();

            $purchase->items()->delete();
            $purchase->items()->createMany($prepared);

            $access->audit($context, $id ? 'purchase.updated' : 'purchase.created', ['purchase_id' => $purchase->id, 'branch_id' => $branchId]);

            return $this->findPurchase($context, $purchase->id);
        }, 3);
    }

    public function receivePurchase(array $context, int $id, array $data): PharmacyPurchase
    {
        return DB::transaction(function () use ($context, $id, $data) {
            $access = app(PharmacyAccessService::class);
            $inventory = app(PharmacyInventoryService::class);

            $purchase = PharmacyPurchase::whereIn('branch_id', $context['branches']->pluck('id'))
                ->lockForUpdate()
                ->findOrFail($id);

            if (!in_array($purchase->status, ['draft', 'ordered', 'partially_received'], true)) {
                throw ValidationException::withMessages(['status' => 'This purchase cannot receive stock.']);
            }

            foreach ($data['items'] as $input) {
                $item = $purchase->items()->find($input['id']);
                $receiveNow = round((float) $input['receive_quantity'], 2);
                if (!$item || $receiveNow <= 0) {
                    throw ValidationException::withMessages(['items' => 'Select valid purchase items with positive receive quantities.']);
                }
                if (round((float) $item->received_quantity + $receiveNow, 2) > (float) $item->ordered_quantity) {
                    throw ValidationException::withMessages(['items' => 'Received quantity cannot exceed ordered quantity.']);
                }

                $batchData = [
                    'branch_id' => $purchase->branch_id,
                    'medication_id' => $item->medication_id,
                    'quantity' => $receiveNow,
                    'unit_cost' => $item->unit_cost,
                    'selling_price' => $input['selling_price'] ?? $item->selling_price,
                    'batch_number' => $input['batch_number'] ?? $item->batch_number,
                    'expiry_date' => $input['expiry_date'] ?? $item->expiry_date,
                ];

                $inventory->addBatch(
                    $context,
                    $batchData,
                    'purchase_receive',
                    'pharmacy_purchase',
                    $purchase->id,
                    'Received from '.$purchase->purchase_number
                );

                $item->received_quantity = round((float) $item->received_quantity + $receiveNow, 2);
                if (!empty($input['batch_number'])) {
                    $item->batch_number = $input['batch_number'];
                }
                if (!empty($input['expiry_date'])) {
                    $item->expiry_date = $input['expiry_date'];
                }
                $item->save();
            }

            $allItems = $purchase->items()->get();
            $purchase->status = $allItems->every(fn ($i) => (float) $i->received_quantity >= (float) $i->ordered_quantity)
                ? 'received'
                : 'partially_received';
            $purchase->received_date = $data['received_date'] ?? $context['today'];
            $purchase->received_by = request()->user()->id;
            if (!empty($data['supplier_invoice_no'])) {
                $purchase->supplier_invoice_no = $data['supplier_invoice_no'];
            }
            $purchase->save();

            $access->audit($context, 'purchase.received', ['purchase_id' => $purchase->id, 'branch_id' => $purchase->branch_id]);

            return $this->findPurchase($context, $purchase->id);
        }, 3);
    }

    public function cancelPurchase(array $context, int $id): PharmacyPurchase
    {
        return DB::transaction(function () use ($context, $id) {
            $purchase = PharmacyPurchase::whereIn('branch_id', $context['branches']->pluck('id'))
                ->lockForUpdate()
                ->findOrFail($id);

            if (!in_array($purchase->status, ['draft', 'ordered'], true)) {
                throw ValidationException::withMessages(['status' => 'Only unreceived draft or ordered purchases can be cancelled.']);
            }
            $purchase->status = 'cancelled';
            $purchase->save();
            app(PharmacyAccessService::class)->audit($context, 'purchase.cancelled', ['purchase_id' => $purchase->id]);

            return $this->findPurchase($context, $purchase->id);
        }, 3);
    }
}
