<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Medication extends Model
{
    use BelongsToTenant;

    protected $guarded = ['id', 'tenant_id'];

    protected $casts = [
        'active' => 'boolean',
        'track_inventory' => 'boolean',
        'is_controlled' => 'boolean',
        'reorder_level' => 'decimal:2',
        'default_cost_price' => 'decimal:2',
        'default_selling_price' => 'decimal:2',
    ];

    public function batches(): HasMany
    {
        return $this->hasMany(PharmacyBatch::class);
    }

    public function movements(): HasMany
    {
        return $this->hasMany(PharmacyStockMovement::class);
    }
}
