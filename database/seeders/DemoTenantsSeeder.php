<?php

namespace Database\Seeders;

use App\Models\BusinessType;
use App\Models\Plan;
use App\Models\User;
use App\Services\PlatformService;
use App\Services\TenantProvisioningService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class DemoTenantsSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('local')) {
            $this->command?->warn('DemoTenantsSeeder skipped: only runs in the local environment.');

            return;
        }

        $this->call(BusinessTypeSeeder::class);

        $actor = User::query()
            ->where('is_platform_admin', true)
            ->orderBy('id')
            ->firstOrFail();

        $allFeatures = array_fill_keys(config('plan_features'), true);
        $basicFeatures = array_fill_keys([
            'clients', 'services', 'salon_staff',
            'patient_management', 'appointments', 'clinicians',
            'billing', 'invoices', 'payments', 'receipts', 'basic_reports',
        ], true);
        $plusFeatures = array_fill_keys(array_merge(array_keys($basicFeatures), [
            'emr', 'vital_signs', 'prescriptions', 'pharmacy',
            'medicine_inventory', 'stock_alerts', 'advanced_reports', 'email_notifications',
        ]), true);

        $plans = [
            'basic' => Plan::query()->firstOrCreate(
                ['slug' => 'basic'],
                [
                    'name' => 'Basic',
                    'description' => 'Starter plan for single-location clinics and businesses.',
                    'status' => 'active',
                    'price' => 29.00,
                    'currency' => 'USD',
                    'billing_period' => 'monthly',
                    'trial_days' => 14,
                    'branch_limit' => 2,
                    'member_limit' => 10,
                    'doctor_limit' => 5,
                    'patient_limit' => 5000,
                    'storage_limit_gb' => 10,
                    'appointment_limit' => 5000,
                    'invoice_limit' => 5000,
                    'client_limit' => 5000,
                    'service_limit' => 100,
                    'features' => $basicFeatures,
                ]
            ),
            'plus' => Plan::query()->firstOrCreate(
                ['slug' => 'plus'],
                [
                    'name' => 'Plus',
                    'description' => 'Growing multi-staff plan with pharmacy and clinical workflows.',
                    'status' => 'active',
                    'price' => 59.00,
                    'currency' => 'USD',
                    'billing_period' => 'monthly',
                    'trial_days' => 14,
                    'branch_limit' => 5,
                    'member_limit' => 30,
                    'doctor_limit' => 20,
                    'patient_limit' => 25000,
                    'storage_limit_gb' => 25,
                    'appointment_limit' => 25000,
                    'invoice_limit' => 25000,
                    'client_limit' => 25000,
                    'service_limit' => 250,
                    'features' => $plusFeatures,
                ]
            ),
            'pro' => Plan::query()->firstOrCreate(
                ['slug' => 'pro'],
                [
                    'name' => 'Pro',
                    'description' => 'Full operational suite for multi-branch healthcare and service groups.',
                    'status' => 'active',
                    'price' => 89.00,
                    'currency' => 'USD',
                    'billing_period' => 'monthly',
                    'trial_days' => 21,
                    'branch_limit' => 15,
                    'member_limit' => 100,
                    'doctor_limit' => 50,
                    'patient_limit' => 50000,
                    'storage_limit_gb' => 50,
                    'appointment_limit' => 50000,
                    'invoice_limit' => 50000,
                    'client_limit' => 50000,
                    'service_limit' => 500,
                    'features' => $allFeatures,
                ]
            ),
            'full-features' => Plan::query()->where('slug', 'full-features')->first()
                ?? Plan::query()->orderBy('id')->firstOrFail(),
        ];

        $businessTypes = BusinessType::query()->pluck('id', 'slug');
        $platform = app(PlatformService::class);
        $provisioning = app(TenantProvisioningService::class);

        $tenants = [
            // Active tenants with Active subscriptions
            [
                'name' => 'Banadir Dental Care',
                'business_type' => 'dental',
                'plan' => 'pro',
                'owner_name' => 'Dr. Abdikani Ahmed',
                'owner_email' => 'owner.banadir-dental@afrisoclinic.test',
                'owner_phone' => '+252615000101',
                'tenant_status' => 'active',
                'subscription_status' => 'active',
                'trial_days_offset' => null,
                'created_days_ago' => 45,
                'extra_branches' => ['KM4 Branch'],
                'extra_members' => [
                    ['name' => 'Sahra Warsame', 'email' => 'staff.banadir-dental@afrisoclinic.test', 'role' => 'receptionist'],
                ],
            ],
            [
                'name' => 'Qamar Beauty Lounge',
                'business_type' => 'beauty-salon',
                'plan' => 'plus',
                'owner_name' => 'Fartun Hassan',
                'owner_email' => 'owner.qamar-beauty@afrisoclinic.test',
                'owner_phone' => '+252615000102',
                'tenant_status' => 'active',
                'subscription_status' => 'active',
                'trial_days_offset' => null,
                'created_days_ago' => 30,
                'extra_branches' => [],
                'extra_members' => [
                    ['name' => 'Naima Ali', 'email' => 'stylist.qamar@afrisoclinic.test', 'role' => 'receptionist'],
                ],
            ],
            [
                'name' => 'Mogadishu Arena Stadium',
                'business_type' => 'stadium',
                'plan' => 'full-features',
                'owner_name' => 'Abdirahman Mahamed',
                'owner_email' => 'owner.mogadishu-arena@afrisoclinic.test',
                'owner_phone' => '+252615000103',
                'tenant_status' => 'active',
                'subscription_status' => 'active',
                'trial_days_offset' => null,
                'created_days_ago' => 25,
                'extra_branches' => ['North Gate Pitch'],
                'extra_members' => [],
            ],

            // Active tenants on Trial subscriptions (some expiring soon for dashboard widget)
            [
                'name' => 'Hargeisa Medical Center',
                'business_type' => 'clinic',
                'plan' => 'pro',
                'owner_name' => 'Dr. Mohamed Farah',
                'owner_email' => 'owner.hargeisa-med@afrisoclinic.test',
                'owner_phone' => '+252634000104',
                'tenant_status' => 'active',
                'subscription_status' => 'trial',
                'trial_days_offset' => 4,
                'created_days_ago' => 10,
                'extra_branches' => [],
                'extra_members' => [],
            ],
            [
                'name' => 'Nile Smile Dental',
                'business_type' => 'dental',
                'plan' => 'plus',
                'owner_name' => 'Hodan Yusuf',
                'owner_email' => 'owner.nile-smile@afrisoclinic.test',
                'owner_phone' => '+252615000105',
                'tenant_status' => 'active',
                'subscription_status' => 'trial',
                'trial_days_offset' => 9,
                'created_days_ago' => 5,
                'extra_branches' => [],
                'extra_members' => [],
            ],
            [
                'name' => 'Safa Wellness & Salon',
                'business_type' => 'beauty-salon',
                'plan' => 'basic',
                'owner_name' => 'Ifrah Omar',
                'owner_email' => 'owner.safa-salon@afrisoclinic.test',
                'owner_phone' => '+252615000106',
                'tenant_status' => 'active',
                'subscription_status' => 'trial',
                'trial_days_offset' => 22,
                'created_days_ago' => 2,
                'extra_branches' => [],
                'extra_members' => [],
            ],
            [
                'name' => 'Kismayo Sports Complex',
                'business_type' => 'stadium',
                'plan' => 'plus',
                'owner_name' => 'Mukhtaar Abdi',
                'owner_email' => 'owner.kismayo-sports@afrisoclinic.test',
                'owner_phone' => '+252615000107',
                'tenant_status' => 'active',
                'subscription_status' => 'trial',
                'trial_days_offset' => 16,
                'created_days_ago' => 3,
                'extra_branches' => [],
                'extra_members' => [],
            ],

            // Active tenants with Cancelled subscriptions
            [
                'name' => 'Shabelle Family Clinic',
                'business_type' => 'clinic',
                'plan' => 'basic',
                'owner_name' => 'Khadija Noor',
                'owner_email' => 'owner.shabelle-clinic@afrisoclinic.test',
                'owner_phone' => '+252615000108',
                'tenant_status' => 'active',
                'subscription_status' => 'cancelled',
                'trial_days_offset' => null,
                'created_days_ago' => 60,
                'extra_branches' => [],
                'extra_members' => [],
            ],
            [
                'name' => 'Hodan Dental Studio',
                'business_type' => 'dental',
                'plan' => 'pro',
                'owner_name' => 'Liban Jama',
                'owner_email' => 'owner.hodan-dental@afrisoclinic.test',
                'owner_phone' => '+252615000109',
                'tenant_status' => 'active',
                'subscription_status' => 'cancelled',
                'trial_days_offset' => null,
                'created_days_ago' => 50,
                'extra_branches' => [],
                'extra_members' => [],
            ],

            // Suspended tenants
            [
                'name' => 'Baraka PolyClinic',
                'business_type' => 'clinic',
                'plan' => 'plus',
                'owner_name' => 'Ismail Duale',
                'owner_email' => 'owner.baraka-clinic@afrisoclinic.test',
                'owner_phone' => '+252615000110',
                'tenant_status' => 'suspended',
                'subscription_status' => 'active',
                'trial_days_offset' => null,
                'created_days_ago' => 40,
                'extra_branches' => [],
                'extra_members' => [],
            ],
            [
                'name' => 'Jazeera Beauty & Spa',
                'business_type' => 'beauty-salon',
                'plan' => 'basic',
                'owner_name' => 'Muna Hassan',
                'owner_email' => 'owner.jazeera-spa@afrisoclinic.test',
                'owner_phone' => '+252615000111',
                'tenant_status' => 'suspended',
                'subscription_status' => 'cancelled',
                'trial_days_offset' => null,
                'created_days_ago' => 35,
                'extra_branches' => [],
                'extra_members' => [],
            ],
            [
                'name' => 'Banaadir Turf Stadium',
                'business_type' => 'stadium',
                'plan' => 'pro',
                'owner_name' => 'Hassan Guled',
                'owner_email' => 'owner.banaadir-turf@afrisoclinic.test',
                'owner_phone' => '+252615000112',
                'tenant_status' => 'suspended',
                'subscription_status' => 'cancelled',
                'trial_days_offset' => null,
                'created_days_ago' => 28,
                'extra_branches' => [],
                'extra_members' => [],
            ],
        ];

        foreach ($tenants as $spec) {
            if (User::query()->where('email', $spec['owner_email'])->exists()) {
                continue;
            }

            $plan = $plans[$spec['plan']];
            $businessTypeId = $businessTypes[$spec['business_type']];

            $tenant = $platform->createTenant([
                'name' => $spec['name'],
                'timezone' => 'Africa/Mogadishu',
                'business_type_id' => $businessTypeId,
                'plan_id' => $plan->id,
                'owner_name' => $spec['owner_name'],
                'owner_email' => $spec['owner_email'],
                'owner_phone' => $spec['owner_phone'],
                'owner_password' => 'DemoTenantPass123!',
            ], $actor->id);

            foreach ($spec['extra_branches'] as $branchName) {
                $provisioning->addBranch($tenant, ['name' => $branchName], $actor->id);
            }

            foreach ($spec['extra_members'] as $member) {
                if (! User::query()->where('email', $member['email'])->exists()) {
                    $provisioning->addMember($tenant, [
                        'name' => $member['name'],
                        'email' => $member['email'],
                        'role' => $member['role'],
                        'password' => 'DemoTenantPass123!',
                    ], $actor->id);
                }
            }

            if ($spec['tenant_status'] !== 'active') {
                $platform->updateTenant($tenant, [
                    'name' => $tenant->name,
                    'timezone' => $tenant->timezone,
                    'status' => $spec['tenant_status'],
                ], $actor->id);
            }

            $trialEndsAt = $spec['subscription_status'] === 'trial'
                ? now()->addDays($spec['trial_days_offset'] ?? $plan->trial_days)
                : null;

            if ($spec['subscription_status'] !== 'trial' || $spec['trial_days_offset'] !== null) {
                DB::table('subscriptions')->where('tenant_id', $tenant->id)->update([
                    'status' => $spec['subscription_status'],
                    'trial_ends_at' => $trialEndsAt?->utc()->toDateTimeString(),
                    'updated_at' => now(),
                ]);
            }

            $createdAt = now()->subDays($spec['created_days_ago'])->toDateTimeString();
            DB::table('tenants')->where('id', $tenant->id)->update(['created_at' => $createdAt]);
            DB::table('subscriptions')->where('tenant_id', $tenant->id)->update(['created_at' => $createdAt]);
        }
    }
}
