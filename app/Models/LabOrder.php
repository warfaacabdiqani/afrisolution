<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class LabOrder extends Model
{
    use BelongsToTenant;

    protected $guarded = ['id', 'tenant_id', 'order_number', 'status', 'cancelled_by', 'cancelled_at', 'cancellation_reason', 'created_by', 'updated_by'];

    protected function casts(): array
    {
        return [
            'order_date' => 'date',
            'cancelled_at' => 'datetime',
        ];
    }

    public function items()
    {
        return $this->hasMany(LabOrderItem::class);
    }

    public function patient()
    {
        return $this->belongsTo(Patient::class);
    }

    public function doctor()
    {
        return $this->belongsTo(Doctor::class);
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function appointment()
    {
        return $this->belongsTo(Appointment::class);
    }

    public function invoice()
    {
        return $this->hasOne(BillingInvoice::class, 'source_id')->where('source_type', 'lab_order');
    }
}
