<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PharmacySupplier extends Model
{
    use BelongsToTenant;

    protected $guarded = ['id', 'tenant_id'];

    public function purchases(): HasMany
    {
        return $this->hasMany(PharmacyPurchase::class, 'supplier_id');
    }
}
