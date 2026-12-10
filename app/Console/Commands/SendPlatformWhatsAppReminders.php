<?php

namespace App\Console\Commands;

use App\Services\PlatformWhatsAppAutomationService;
use Illuminate\Console\Command;

class SendPlatformWhatsAppReminders extends Command
{
    protected $signature = 'whatsapp:send-platform-reminders';
    protected $description = 'Queue automated platform WhatsApp trial reminder and overdue notifications.';

    public function handle(PlatformWhatsAppAutomationService $service): int
    {
        $counts = $service->runScheduledReminders();
        $this->info("Trial reminders queued: {$counts['trial_reminder']}; Overdue notices queued: {$counts['overdue']}.");
        return self::SUCCESS;
    }
}
