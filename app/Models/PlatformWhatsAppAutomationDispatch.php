<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PlatformWhatsAppAutomationDispatch extends Model
{
    protected $table = 'platform_whatsapp_automation_dispatches';
    protected $guarded = ['id'];
    protected $casts = ['dispatched_at' => 'datetime'];
}
