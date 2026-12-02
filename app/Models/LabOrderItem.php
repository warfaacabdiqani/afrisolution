<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class LabOrderItem extends Model
{
    use BelongsToTenant;

    protected $guarded = ['id', 'tenant_id', 'lab_order_id'];

    public function order()
    {
        return $this->belongsTo(LabOrder::class, 'lab_order_id');
    }

    public function labTest()
    {
        return $this->belongsTo(LabTest::class);
    }
}
