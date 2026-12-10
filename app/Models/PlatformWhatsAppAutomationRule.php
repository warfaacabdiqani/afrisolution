<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PlatformWhatsAppAutomationRule extends Model
{
    protected $table = 'platform_whatsapp_automation_rules';
    protected $guarded = ['id'];
    protected $casts = [
        'enabled' => 'boolean',
        'days_offset' => 'integer',
        'parameter_map' => 'array',
        'last_run_at' => 'datetime',
    ];

    public function template(): BelongsTo
    {
        return $this->belongsTo(PlatformWhatsAppTemplate::class, 'platform_whatsapp_template_id');
    }
}
