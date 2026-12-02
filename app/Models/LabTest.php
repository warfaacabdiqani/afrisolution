<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class LabTest extends Model
{
    use BelongsToTenant;

    protected $guarded = ['id', 'tenant_id'];

    protected function casts(): array
    {
        return ['active' => 'boolean'];
    }

    public function orderItems()
    {
        return $this->hasMany(LabOrderItem::class);
    }
}
