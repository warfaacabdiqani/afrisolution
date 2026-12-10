<?php

namespace Tests\Feature;

use App\Jobs\SendPlatformWhatsAppTemplateMessage;
use App\Models\{BusinessType, Plan, PlatformRole, User};
use App\Services\{ClinicSettingsService, MetaWhatsAppClient, PlatformService, SystemSettingsService};
use Database\Seeders\BusinessTypeSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB, Http, Notification, Queue};
use Tests\TestCase;

class PlatformWhatsAppAutomationsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(BusinessTypeSeeder::class);
        app(SystemSettingsService::class)->setSection('notifications', ['whatsapp_enabled' => true]);
        Notification::fake();
        Http::fake(function ($request) {
            if (str_contains($request->url(), '/message_templates')) {
                return Http::response(['data' => [
                    [
                        'id' => 'tpl-welcome', 'name' => 'welcome_notice', 'language' => 'en_US',
                        'category' => 'UTILITY', 'status' => 'APPROVED',
                        'components' => [['type' => 'BODY', 'text' => 'Welcome {{customer_name}} to {{business_name}}!']],
                    ],
                    [
                        'id' => 'tpl-trial', 'name' => 'trial_ending', 'language' => 'en_US',
                        'category' => 'UTILITY', 'status' => 'APPROVED',
                        'components' => [['type' => 'BODY', 'text' => 'Hi {{1}}, your {{2}} trial ends on {{3}}.']],
                    ],
                    [
                        'id' => 'tpl-overdue', 'name' => 'subscription_overdue', 'language' => 'en_US',
                        'category' => 'UTILITY', 'status' => 'APPROVED',
                        'components' => [['type' => 'BODY', 'text' => 'Reminder: {{business_name}} subscription is overdue by {{days_overdue}} day(s).']],
                    ],
                ]], 200);
            }
            if (str_contains($request->url(), '/messages')) {
                return Http::response(['messages' => [['id' => 'wamid.auto.'.uniqid()]]], 200);
            }
            return Http::response([], 404);
        });
    }

    private function setupPlatformAdminAndTemplates(): array
    {
        $admin = User::factory()->create(['is_platform_admin' => true]);
        $admin->platformRoles()->sync([PlatformRole::where('slug', 'super-administrator')->value('id')]);
        $this->withHeader('Origin', 'http://localhost')->actingAs($admin, 'web');

        $this->putJson('/api/v1/platform/whatsapp/connection', [
            'business_account_id' => 'platform-waba',
            'phone_number_id' => 'platform-phone',
            'display_phone_number' => '+252639487670',
            'access_token' => 'platform-token',
        ])->assertOk();

        $this->postJson('/api/v1/platform/whatsapp/templates/sync')->assertOk()->assertJsonPath('count', 3);

        return [
            $admin,
            DB::table('platform_whatsapp_templates')->pluck('id', 'name')->all(),
        ];
    }

    public function test_welcome_automation_queues_on_registration_with_phone_and_skips_when_missing(): void
    {
        [, $templates] = $this->setupPlatformAdminAndTemplates();

        $this->putJson('/api/v1/platform/whatsapp/automations/welcome', [
            'enabled' => true,
            'platform_whatsapp_template_id' => $templates['welcome_notice'],
            'parameter_map' => [
                'header' => [],
                'body' => [
                    ['source' => 'customer_name', 'value' => ''],
                    ['source' => 'business_name', 'value' => ''],
                ],
            ],
        ])->assertOk()->assertJsonPath('data.enabled', true);

        $type = BusinessType::where('slug', 'clinic')->firstOrFail();
        $plan = Plan::create([
            'name' => 'Pro', 'status' => 'active', 'branch_limit' => 2,
            'member_limit' => 10, 'trial_days' => 14, 'features' => [],
        ]);

        Queue::fake();
        $this->flushSession();
        $this->app['auth']->forgetGuards();

        $this->postJson('/register', [
            'owner_name' => 'Halima Hassan',
            'owner_email' => 'halima@clinic.test',
            'owner_phone' => '+252 63 453 9780',
            'owner_password' => 'SecurePass12345',
            'owner_password_confirmation' => 'SecurePass12345',
            'business_type_id' => $type->id,
            'plan_id' => $plan->id,
            'name' => 'Hargeisa Care',
            'timezone' => 'Africa/Nairobi',
        ])->assertCreated();

        $message = DB::table('platform_whatsapp_messages')->where('purpose', 'welcome')->first();
        $this->assertNotNull($message);
        $this->assertSame('+252634539780', $message->recipient);
        Queue::assertPushed(SendPlatformWhatsAppTemplateMessage::class);

        (new SendPlatformWhatsAppTemplateMessage($message->id))->handle(app(MetaWhatsAppClient::class));
        Http::assertSent(function ($request) {
            if (!str_contains($request->url(), '/platform-phone/messages')) return false;
            $params = $request['template']['components'][0]['parameters'] ?? [];
            return ($params[0]['parameter_name'] ?? null) === 'customer_name'
                && ($params[0]['text'] ?? null) === 'Halima Hassan'
                && ($params[1]['parameter_name'] ?? null) === 'business_name'
                && ($params[1]['text'] ?? null) === 'Hargeisa Care';
        });

        // Registration without a phone number still succeeds cleanly without sending WhatsApp.
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $this->postJson('/register', [
            'owner_name' => 'No Phone',
            'owner_email' => 'nophone@clinic.test',
            'owner_password' => 'SecurePass12345',
            'owner_password_confirmation' => 'SecurePass12345',
            'business_type_id' => $type->id,
            'plan_id' => $plan->id,
            'name' => 'No Phone Clinic',
            'timezone' => 'Africa/Nairobi',
        ])->assertCreated();

        $this->assertDatabaseCount('platform_whatsapp_messages', 1);
    }

    public function test_trial_reminder_and_overdue_automations_are_idempotent_and_respect_permissions(): void
    {
        [$admin, $templates] = $this->setupPlatformAdminAndTemplates();

        $this->putJson('/api/v1/platform/whatsapp/automations/trial_reminder', [
            'enabled' => true,
            'platform_whatsapp_template_id' => $templates['trial_ending'],
            'days_offset' => 3,
            'parameter_map' => [
                'header' => [],
                'body' => [
                    ['source' => 'customer_name', 'value' => ''],
                    ['source' => 'plan_name', 'value' => ''],
                    ['source' => 'trial_ends_at', 'value' => ''],
                ],
            ],
        ])->assertOk();

        $this->putJson('/api/v1/platform/whatsapp/automations/overdue', [
            'enabled' => true,
            'platform_whatsapp_template_id' => $templates['subscription_overdue'],
            'days_offset' => 1,
            'parameter_map' => [
                'header' => [],
                'body' => [
                    ['source' => 'business_name', 'value' => ''],
                    ['source' => 'days_overdue', 'value' => ''],
                ],
            ],
        ])->assertOk();

        $typeId = BusinessType::where('slug', 'clinic')->value('id');
        $plan = Plan::create([
            'name' => 'Standard', 'status' => 'active', 'branch_limit' => 2,
            'member_limit' => 10, 'trial_days' => 14, 'features' => [],
        ]);
        $platform = app(PlatformService::class);

        $expiringTenant = $platform->createTenant([
            'name' => 'Expiring Clinic', 'timezone' => 'Africa/Nairobi', 'business_type_id' => $typeId,
            'plan_id' => $plan->id, 'owner_name' => 'Amina', 'owner_email' => 'expiring@clinic.test',
            'owner_phone' => '+252611111111', 'owner_password' => 'SecurePass12345',
        ], $admin->id);
        DB::table('subscriptions')->where('tenant_id', $expiringTenant->id)->update(['trial_ends_at' => now()->addDays(2)]);

        // Overdue clinic uses general settings phone fallback instead of owner_phone.
        $overdueTenant = $platform->createTenant([
            'name' => 'Overdue Clinic', 'timezone' => 'Africa/Nairobi', 'business_type_id' => $typeId,
            'plan_id' => $plan->id, 'owner_name' => 'Abdi', 'owner_email' => 'overdue@clinic.test',
            'owner_password' => 'SecurePass12345',
        ], $admin->id);
        app(ClinicSettingsService::class)->set($overdueTenant->id, 'general', [
            'name' => 'Overdue Clinic', 'timezone' => 'Africa/Nairobi', 'currency' => 'USD',
            'language' => 'en', 'phone' => '+252622222222',
        ], $admin->id);
        DB::table('subscriptions')->where('tenant_id', $overdueTenant->id)->update(['trial_ends_at' => now()->subDays(2)]);

        // Healthy active subscription should receive neither reminder nor overdue.
        $healthyTenant = $platform->createTenant([
            'name' => 'Healthy Clinic', 'timezone' => 'Africa/Nairobi', 'business_type_id' => $typeId,
            'plan_id' => $plan->id, 'owner_name' => 'Omar', 'owner_email' => 'healthy@clinic.test',
            'owner_phone' => '+252633333333', 'owner_password' => 'SecurePass12345',
        ], $admin->id);
        DB::table('subscriptions')->where('tenant_id', $healthyTenant->id)->update(['status' => 'active']);

        Queue::fake();
        $this->postJson('/api/v1/platform/whatsapp/automations/run')
            ->assertOk()
            ->assertJsonPath('data.trial_reminder', 1)
            ->assertJsonPath('data.overdue', 1);

        $this->assertDatabaseHas('platform_whatsapp_messages', ['recipient' => '+252611111111', 'purpose' => 'trial']);
        $this->assertDatabaseHas('platform_whatsapp_messages', ['recipient' => '+252622222222', 'purpose' => 'subscription']);
        $this->assertDatabaseMissing('platform_whatsapp_messages', ['recipient' => '+252633333333']);

        // Second run in same cycle must not duplicate messages.
        $this->artisan('whatsapp:send-platform-reminders')->assertSuccessful();
        $this->assertDatabaseCount('platform_whatsapp_messages', 2);

        // Extending trial to a new date starts a fresh reminder cycle.
        DB::table('subscriptions')->where('tenant_id', $expiringTenant->id)->update(['trial_ends_at' => now()->addDays(1)]);
        $this->postJson('/api/v1/platform/whatsapp/automations/run')
            ->assertOk()
            ->assertJsonPath('data.trial_reminder', 1)
            ->assertJsonPath('data.overdue', 0);

        $unprivileged = User::factory()->create(['is_platform_admin' => true]);
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $this->actingAs($unprivileged, 'web');
        $this->getJson('/api/v1/platform/whatsapp/automations')->assertForbidden();
        $this->putJson('/api/v1/platform/whatsapp/automations/welcome', ['enabled' => false])->assertForbidden();
        $this->postJson('/api/v1/platform/whatsapp/automations/run')->assertForbidden();
    }
}
