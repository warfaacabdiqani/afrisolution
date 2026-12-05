<?php

namespace Tests\Feature;

use App\Models\Plan;
use App\Models\Tenant;
use App\Models\User;
use App\Services\PlatformService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ClinicStaffBranchFilterTest extends TestCase
{
    use RefreshDatabase;

    private function createClinic(): array
    {
        $actor = User::factory()->create();
        $plan = Plan::create([
            'name' => 'Professional',
            'branch_limit' => 5,
            'member_limit' => 20,
            'trial_days' => 14,
            'features' => ['multi_branch' => true],
        ]);

        $tenant = app(PlatformService::class)->createTenant([
            'name' => 'Staff Branch Clinic',
            'slug' => 'staff-branch-clinic',
            'timezone' => 'Africa/Nairobi',
            'plan_id' => $plan->id,
            'owner_name' => 'Clinic Owner',
            'owner_email' => 'owner@staffbranch.test',
            'owner_password' => 'SecurePass12345',
        ], $actor->id);

        $owner = User::where('email', 'owner@staffbranch.test')->firstOrFail();

        return [$tenant, $owner];
    }

    private function selectClinic(Tenant $tenant, User $user): void
    {
        $this->withHeader('Origin', 'http://localhost')
            ->actingAs($user)
            ->postJson('/api/v1/session/clinic', ['clinic_id' => $tenant->id])
            ->assertOk();
    }

    public function test_branch_filter_includes_branch_assigned_and_all_branches_staff(): void
    {
        [$tenant, $owner] = $this->createClinic();
        $mainBranchId = (int) DB::table('branches')->where('tenant_id', $tenant->id)->value('id');
        $secondBranchId = (int) DB::table('branches')->insertGetId([
            'tenant_id' => $tenant->id,
            'name' => 'Downtown Branch',
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->selectClinic($tenant, $owner);

        // Staff assigned ONLY to Main Branch
        $mainStaff = $this->withHeader('Origin', 'http://localhost')->postJson('/api/v1/clinic/staff', [
            'first_name' => 'Main',
            'last_name' => 'Only',
            'email' => 'main.only@staffbranch.test',
            'role' => 'receptionist',
            'all_branches' => false,
            'branch_ids' => [$mainBranchId],
        ])->assertCreated()->json('data');

        // Staff assigned ONLY to Downtown Branch
        $downtownStaff = $this->withHeader('Origin', 'http://localhost')->postJson('/api/v1/clinic/staff', [
            'first_name' => 'Downtown',
            'last_name' => 'Only',
            'email' => 'downtown.only@staffbranch.test',
            'role' => 'nurse',
            'all_branches' => false,
            'branch_ids' => [$secondBranchId],
        ])->assertCreated()->json('data');

        // Owner has all_branches = true; Main Branch filter returns Owner + Main Only (2), excludes Downtown Only
        $mainRes = $this->getJson('/api/v1/clinic/staff?branch_id=' . $mainBranchId)
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('stats.total', 3)
            ->assertJsonPath('stats.active', 3)
            ->assertJsonPath('stats.available_seats', 17);

        $mainEmails = collect($mainRes->json('data'))->pluck('email')->all();
        $this->assertContains('owner@staffbranch.test', $mainEmails);
        $this->assertContains('main.only@staffbranch.test', $mainEmails);
        $this->assertNotContains('downtown.only@staffbranch.test', $mainEmails);

        $ownerRow = collect($mainRes->json('data'))->firstWhere('email', 'owner@staffbranch.test');
        $this->assertTrue($ownerRow['all_branches']);
        $this->assertSame('Clinic', $ownerRow['first_name']);
        $this->assertSame('Owner', $ownerRow['last_name']);

        // Downtown Branch filter returns Owner + Downtown Only (2), excludes Main Only
        $downtownRes = $this->getJson('/api/v1/clinic/staff?branch_id=' . $secondBranchId)
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('stats.total', 3);

        $downtownEmails = collect($downtownRes->json('data'))->pluck('email')->all();
        $this->assertContains('owner@staffbranch.test', $downtownEmails);
        $this->assertContains('downtown.only@staffbranch.test', $downtownEmails);
        $this->assertNotContains('main.only@staffbranch.test', $downtownEmails);

        // No branch filter returns all 3
        $this->getJson('/api/v1/clinic/staff')
            ->assertOk()
            ->assertJsonPath('meta.total', 3);

        // Updating Downtown Only to all_branches = true clears branch_memberships and includes them in Main Branch
        $this->withHeader('Origin', 'http://localhost')
            ->putJson('/api/v1/clinic/staff/' . $downtownStaff['id'], [
                'all_branches' => true,
            ])
            ->assertOk()
            ->assertJsonPath('data.all_branches', true);

        $this->assertDatabaseMissing('branch_memberships', [
            'tenant_id' => $tenant->id,
            'membership_id' => $downtownStaff['id'],
        ]);

        $this->getJson('/api/v1/clinic/staff?branch_id=' . $mainBranchId)
            ->assertOk()
            ->assertJsonPath('meta.total', 3);
    }

    public function test_staff_options_exposes_operational_and_admin_permission_groups(): void
    {
        [$tenant, $owner] = $this->createClinic();
        $this->selectClinic($tenant, $owner);

        $res = $this->getJson('/api/v1/clinic/staff/options')->assertOk();
        $data = $res->json('data');

        $this->assertContains('patients.view', $data['patient_permissions']);
        $this->assertContains('appointments.create', $data['appointment_permissions']);
        $this->assertContains('doctors.view', $data['doctor_permissions']);
        $this->assertContains('consultations.view', $data['consultation_permissions']);
        $this->assertContains('reports.view', $data['report_permissions']);
        $this->assertContains('staff.view', $data['staff_permissions']);
        $this->assertContains('clinic_settings.view', $data['settings_permissions']);
        $this->assertContains('support.tickets.view_clinic', $data['support_permissions']);
    }

    public function test_updating_staff_password_allows_login_with_new_password(): void
    {
        [$tenant, $owner] = $this->createClinic();
        $mainBranchId = (int) DB::table('branches')->where('tenant_id', $tenant->id)->value('id');
        $this->selectClinic($tenant, $owner);

        $created = $this->withHeader('Origin', 'http://localhost')->postJson('/api/v1/clinic/staff', [
            'first_name' => 'Amina',
            'last_name' => 'Hassan',
            'email' => 'amina.pass@staffbranch.test',
            'role' => 'doctor',
            'all_branches' => false,
            'branch_ids' => [$mainBranchId],
            'password' => 'InitialPass123!',
        ])->assertCreated()->json('data');

        $this->withHeader('Origin', 'http://localhost')
            ->putJson('/api/v1/clinic/staff/' . $created['id'], [
                'first_name' => 'Amina',
                'last_name' => 'Hassan',
                'password' => 'NewSecretPass123!',
            ])
            ->assertOk();

        // Blank password update should preserve the existing password
        $this->withHeader('Origin', 'http://localhost')
            ->putJson('/api/v1/clinic/staff/' . $created['id'], [
                'first_name' => 'Amina',
                'last_name' => 'Hassan',
                'password' => '',
            ])
            ->assertOk();

        $user = User::where('email', 'amina.pass@staffbranch.test')->firstOrFail();
        $this->assertTrue(\Illuminate\Support\Facades\Hash::check('NewSecretPass123!', $user->password));
        $this->assertFalse(\Illuminate\Support\Facades\Hash::check('InitialPass123!', $user->password));
    }
}
