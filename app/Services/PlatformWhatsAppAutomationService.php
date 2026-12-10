<?php

namespace App\Services;

use App\Models\{Plan, PlatformWhatsAppAutomationRule, PlatformWhatsAppConnection, PlatformWhatsAppMessage, PlatformWhatsAppTemplate, Tenant};
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PlatformWhatsAppAutomationService
{
    public const EVENTS = ['welcome', 'trial_reminder', 'overdue'];

    public const EVENT_PURPOSES = [
        'welcome' => 'welcome',
        'trial_reminder' => 'trial',
        'overdue' => 'subscription',
    ];

    public const DEFAULT_DAYS = [
        'welcome' => 0,
        'trial_reminder' => 3,
        'overdue' => 0,
    ];

    public const AVAILABLE_FIELDS = [
        ['key' => 'customer_name', 'label' => 'Owner / Customer Name'],
        ['key' => 'business_name', 'label' => 'Business Name'],
        ['key' => 'business_code', 'label' => 'Business Code'],
        ['key' => 'plan_name', 'label' => 'Subscription Plan'],
        ['key' => 'trial_ends_at', 'label' => 'Trial End Date'],
        ['key' => 'days_remaining', 'label' => 'Days Remaining'],
        ['key' => 'days_overdue', 'label' => 'Days Overdue'],
        ['key' => 'custom', 'label' => 'Custom Static Text'],
    ];

    public function rules(): array
    {
        $stored = PlatformWhatsAppAutomationRule::with('template')->get()->keyBy('event_key');
        $meta = [
            'welcome' => [
                'label' => 'New Account Welcome',
                'description' => 'Sent automatically when a new business registers or is provisioned.',
                'supports_days' => false,
                'days_label' => null,
            ],
            'trial_reminder' => [
                'label' => 'Trial Reminder',
                'description' => 'Sent once before a business trial expires.',
                'supports_days' => true,
                'days_label' => 'Days before trial ends',
            ],
            'overdue' => [
                'label' => 'Overdue / Expired Notice',
                'description' => 'Sent once after a trial expires or a subscription becomes overdue.',
                'supports_days' => true,
                'days_label' => 'Days after expiry',
            ],
        ];

        return collect(self::EVENTS)->map(function (string $key) use ($stored, $meta) {
            $rule = $stored->get($key);
            return [
                'event_key' => $key,
                'label' => $meta[$key]['label'],
                'description' => $meta[$key]['description'],
                'supports_days' => $meta[$key]['supports_days'],
                'days_label' => $meta[$key]['days_label'],
                'enabled' => (bool) ($rule?->enabled ?? false),
                'platform_whatsapp_template_id' => $rule?->platform_whatsapp_template_id,
                'template_name' => $rule?->template?->name,
                'days_offset' => $rule?->days_offset ?? self::DEFAULT_DAYS[$key],
                'parameter_map' => $rule?->parameter_map ?? ['header' => [], 'body' => []],
                'last_run_at' => $rule?->last_run_at,
            ];
        })->values()->all();
    }

    public function saveRule(string $eventKey, array $input): array
    {
        if (!in_array($eventKey, self::EVENTS, true)) {
            throw ValidationException::withMessages(['event_key' => 'Unsupported automation event.']);
        }

        $enabled = (bool) ($input['enabled'] ?? false);
        $templateId = $input['platform_whatsapp_template_id'] ?? null;
        $daysOffset = max(0, min(60, (int) ($input['days_offset'] ?? self::DEFAULT_DAYS[$eventKey])));
        $rawMap = $input['parameter_map'] ?? ['header' => [], 'body' => []];
        $allowedSources = array_column(self::AVAILABLE_FIELDS, 'key');

        $cleanMap = ['header' => [], 'body' => []];
        if ($templateId) {
            $connection = PlatformWhatsAppConnection::first();
            $template = $connection
                ? PlatformWhatsAppTemplate::where('platform_whatsapp_connection_id', $connection->id)->find($templateId)
                : null;
            if (!$template || ($enabled && !$template->sendable())) {
                throw ValidationException::withMessages(['platform_whatsapp_template_id' => 'Select an approved, supported platform template.']);
            }
            $schema = $template->parameterSchema();
            if ($enabled && !$schema) {
                throw ValidationException::withMessages(['platform_whatsapp_template_id' => 'Selected template format is not supported.']);
            }
            if ($schema) {
                foreach (['header', 'body'] as $part) {
                    $entries = $rawMap[$part] ?? [];
                    for ($i = 0; $i < $schema[$part]; $i++) {
                        $entry = $entries[$i] ?? [];
                        $source = is_array($entry) ? ($entry['source'] ?? '') : '';
                        $value = is_array($entry) ? trim((string) ($entry['value'] ?? '')) : '';
                        if (!in_array($source, $allowedSources, true)) {
                            $defaultName = $schema[$part.'_names'][$i] ?? null;
                            if ($defaultName && in_array($defaultName, $allowedSources, true) && $defaultName !== 'custom') {
                                $source = $defaultName;
                            } elseif ($enabled) {
                                throw ValidationException::withMessages(['parameter_map.'.$part => 'Map all '.$part.' variables before enabling this automation.']);
                            } else {
                                $source = 'business_name';
                            }
                        }
                        if ($source === 'custom' && $value === '' && $enabled) {
                            throw ValidationException::withMessages(['parameter_map.'.$part => 'Provide custom text for custom '.$part.' variables.']);
                        }
                        $cleanMap[$part][] = ['source' => $source, 'value' => $source === 'custom' ? substr($value, 0, 1000) : ''];
                    }
                }
            }
        } elseif ($enabled) {
            throw ValidationException::withMessages(['platform_whatsapp_template_id' => 'Select an approved template before enabling this automation.']);
        }

        PlatformWhatsAppAutomationRule::updateOrCreate(
            ['event_key' => $eventKey],
            [
                'enabled' => $enabled,
                'platform_whatsapp_template_id' => $templateId,
                'days_offset' => $eventKey === 'welcome' ? 0 : $daysOffset,
                'parameter_map' => $cleanMap,
            ]
        );

        return collect($this->rules())->firstWhere('event_key', $eventKey);
    }

    public function dispatchWelcome(int $tenantId): ?PlatformWhatsAppMessage
    {
        return $this->dispatchForTenant('welcome', $tenantId, 'signup');
    }

    public function runScheduledReminders(): array
    {
        $counts = ['trial_reminder' => 0, 'overdue' => 0];
        $now = now();

        $trialRule = PlatformWhatsAppAutomationRule::where('event_key', 'trial_reminder')->first();
        if ($trialRule && $trialRule->enabled) {
            $days = max(1, (int) $trialRule->days_offset);
            $until = $now->copy()->addDays($days);
            $rows = DB::table('subscriptions')
                ->join('tenants', 'tenants.id', '=', 'subscriptions.tenant_id')
                ->where('tenants.status', 'active')
                ->where('subscriptions.status', 'trial')
                ->whereNotNull('subscriptions.trial_ends_at')
                ->where('subscriptions.trial_ends_at', '>', $now)
                ->where('subscriptions.trial_ends_at', '<=', $until)
                ->get(['subscriptions.tenant_id', 'subscriptions.trial_ends_at']);

            foreach ($rows as $row) {
                $cycle = Carbon::parse($row->trial_ends_at)->toDateString();
                if ($this->dispatchForTenant('trial_reminder', (int) $row->tenant_id, $cycle)) {
                    $counts['trial_reminder']++;
                }
            }
            $trialRule->update(['last_run_at' => $now]);
        }

        $overdueRule = PlatformWhatsAppAutomationRule::where('event_key', 'overdue')->first();
        if ($overdueRule && $overdueRule->enabled) {
            $days = max(0, (int) $overdueRule->days_offset);
            $cutoff = $now->copy()->subDays($days);
            $rows = DB::table('subscriptions')
                ->join('tenants', 'tenants.id', '=', 'subscriptions.tenant_id')
                ->where('tenants.status', 'active')
                ->where(function ($query) use ($cutoff) {
                    $query->where(function ($q) use ($cutoff) {
                        $q->where('subscriptions.status', 'trial')
                            ->whereNotNull('subscriptions.trial_ends_at')
                            ->where('subscriptions.trial_ends_at', '<=', $cutoff);
                    })->orWhereIn('subscriptions.status', ['past_due', 'overdue']);
                })
                ->get(['subscriptions.tenant_id', 'subscriptions.status', 'subscriptions.trial_ends_at']);

            foreach ($rows as $row) {
                $cycle = $row->trial_ends_at
                    ? Carbon::parse($row->trial_ends_at)->toDateString()
                    : (string) $row->status;
                if ($this->dispatchForTenant('overdue', (int) $row->tenant_id, $cycle)) {
                    $counts['overdue']++;
                }
            }
            $overdueRule->update(['last_run_at' => $now]);
        }

        return $counts;
    }

    public function dispatchForTenant(string $eventKey, int $tenantId, string $cycleKey): ?PlatformWhatsAppMessage
    {
        if (!app(SystemSettingsService::class)->get('notifications.whatsapp_enabled', false)) {
            return null;
        }
        $connection = PlatformWhatsAppConnection::first();
        if (!$connection || $connection->status !== 'configured') {
            return null;
        }
        $rule = PlatformWhatsAppAutomationRule::where('event_key', $eventKey)->first();
        if (!$rule || !$rule->enabled || !$rule->platform_whatsapp_template_id) {
            return null;
        }
        $template = PlatformWhatsAppTemplate::where('platform_whatsapp_connection_id', $connection->id)
            ->find($rule->platform_whatsapp_template_id);
        if (!$template || !$template->sendable()) {
            return null;
        }
        $recipient = $this->resolveTenantRecipient($tenantId);
        if (!$recipient) {
            return null;
        }
        $context = $this->buildContext($tenantId);
        if (!$context) {
            return null;
        }
        $parameters = $this->resolveParameters($rule, $template, $context);

        return DB::transaction(function () use ($eventKey, $tenantId, $cycleKey, $recipient, $template, $parameters) {
            $inserted = DB::table('platform_whatsapp_automation_dispatches')->insertOrIgnore([
                'event_key' => $eventKey,
                'tenant_id' => $tenantId,
                'cycle_key' => substr($cycleKey, 0, 64),
                'dispatched_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            if (!$inserted) {
                return null;
            }
            $message = app(PlatformWhatsAppService::class)->send(
                [
                    'recipient' => $recipient,
                    'template_id' => $template->id,
                    'parameters' => $parameters,
                ],
                self::EVENT_PURPOSES[$eventKey] ?? 'general'
            );
            DB::table('platform_whatsapp_automation_dispatches')
                ->where('event_key', $eventKey)
                ->where('tenant_id', $tenantId)
                ->where('cycle_key', substr($cycleKey, 0, 64))
                ->update(['platform_whatsapp_message_id' => $message->id, 'updated_at' => now()]);

            return $message;
        });
    }

    public function resolveTenantRecipient(int $tenantId): ?string
    {
        $owner = DB::table('tenant_memberships as tm')
            ->join('users as u', 'u.id', '=', 'tm.user_id')
            ->where('tm.tenant_id', $tenantId)
            ->where('tm.role', 'owner')
            ->where('tm.status', 'active')
            ->orderBy('tm.id')
            ->first(['tm.phone as membership_phone', 'u.phone as user_phone']);

        $generalPhone = app(ClinicSettingsService::class)->get($tenantId, 'general.phone');
        $branchPhone = DB::table('branches')
            ->where('tenant_id', $tenantId)
            ->where('status', 'active')
            ->whereNotNull('phone')
            ->orderBy('id')
            ->value('phone');

        $candidates = [
            $owner?->membership_phone,
            $owner?->user_phone,
            $generalPhone,
            $branchPhone,
        ];

        $normalizer = app(WhatsAppMessageService::class);
        foreach ($candidates as $candidate) {
            if (!is_string($candidate) || trim($candidate) === '') {
                continue;
            }
            try {
                return $normalizer->normalizeRecipient($candidate);
            } catch (ValidationException) {
                continue;
            }
        }

        return null;
    }

    private function buildContext(int $tenantId): ?array
    {
        $tenant = Tenant::find($tenantId);
        if (!$tenant) {
            return null;
        }
        $ownerName = DB::table('tenant_memberships as tm')
            ->join('users as u', 'u.id', '=', 'tm.user_id')
            ->where('tm.tenant_id', $tenantId)
            ->where('tm.role', 'owner')
            ->orderBy('tm.id')
            ->value('u.name');
        $subscription = DB::table('subscriptions')->where('tenant_id', $tenantId)->first();
        $plan = $subscription ? Plan::find($subscription->plan_id) : null;
        $trialEndsAt = $subscription?->trial_ends_at ? Carbon::parse($subscription->trial_ends_at) : null;
        $today = now()->startOfDay();

        return [
            'customer_name' => $ownerName ?: 'Business Owner',
            'business_name' => $tenant->name,
            'business_code' => $tenant->slug,
            'plan_name' => $plan?->name ?? 'Plan',
            'trial_ends_at' => $trialEndsAt ? $trialEndsAt->toDateString() : '—',
            'days_remaining' => (string) ($trialEndsAt ? max(0, $today->diffInDays($trialEndsAt->copy()->startOfDay(), false)) : 0),
            'days_overdue' => (string) ($trialEndsAt ? max(0, $trialEndsAt->copy()->startOfDay()->diffInDays($today, false)) : 0),
        ];
    }

    private function resolveParameters(PlatformWhatsAppAutomationRule $rule, PlatformWhatsAppTemplate $template, array $context): array
    {
        $schema = $template->parameterSchema() ?? ['header' => 0, 'body' => 0, 'format' => 'positional', 'header_names' => [], 'body_names' => []];
        $map = $rule->parameter_map ?? [];
        $resolved = ['header' => [], 'body' => []];

        foreach (['header', 'body'] as $part) {
            for ($i = 0; $i < $schema[$part]; $i++) {
                $entry = $map[$part][$i] ?? null;
                $value = null;
                if (is_array($entry)) {
                    $source = $entry['source'] ?? '';
                    if ($source === 'custom') {
                        $value = trim((string) ($entry['value'] ?? ''));
                    } elseif (isset($context[$source])) {
                        $value = (string) $context[$source];
                    }
                }
                if (($value === null || $value === '') && ($schema['format'] ?? 'positional') === 'named') {
                    $name = $schema[$part.'_names'][$i] ?? '';
                    if ($name !== '' && isset($context[$name])) {
                        $value = (string) $context[$name];
                    }
                }
                $resolved[$part][] = ($value !== null && $value !== '') ? $value : ($context['business_name'] ?? '—');
            }
        }

        return $resolved;
    }
}
