<?php

namespace Tests\Feature;

use App\Models\{BusinessType, Plan, User};
use App\Services\PlatformService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB, Schema};
use Tests\TestCase;

class LaboratoryOrdersTest extends TestCase
{
    use RefreshDatabase;

    private const ROOT = '/api/v1/clinic/laboratory/orders';

    private function select(User $user, int $tenant): void
    {
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $this->withHeader('Origin', 'http://localhost')
            ->actingAs($user, 'web')
            ->postJson('/api/v1/session/clinic', ['clinic_id' => $tenant])
            ->assertOk();
    }

    private function clinic(string $slug = 'alpha'): array
    {
        $actor = User::factory()->create();
        $plan = Plan::create([
            'name' => 'Clinical',
            'branch_limit' => 3,
            'member_limit' => 10,
            'doctor_limit' => 10,
            'appointment_limit' => 100,
            'trial_days' => 14,
            'features' => ['appointments' => true, 'patient_management' => true, 'clinicians' => true, 'multi_branch' => true],
        ]);
        $tenant = app(PlatformService::class)->createTenant([
            'name' => $slug,
            'slug' => $slug,
            'timezone' => 'Africa/Nairobi',
            'plan_id' => $plan->id,
            'owner_name' => 'Owner',
            'owner_email' => $slug.'@example.test',
            'owner_password' => 'SecurePass12345',
        ], $actor->id);
        $tenant->update(['slug' => $slug]);
        $owner = User::where('email', $slug.'@example.test')->firstOrFail();
        $this->select($owner, $tenant->id);
        $branch = DB::table('branches')->where('tenant_id', $tenant->id)->value('id');
        $specialty = $this->postJson('/api/v1/clinic/specialties', ['name' => 'General Practice'])->assertCreated()->json('data.id');
        $doctor = $this->postJson('/api/v1/clinic/doctors', [
            'availability_status' => 'available',
            'first_name' => 'Ahmed',
            'last_name' => 'Hassan',
            'primary_branch_id' => $branch,
            'specialty_ids' => [$specialty],
        ])->assertCreated()->json('data.id');
        $patient = $this->postJson('/api/v1/clinic/patients', [
            'first_name' => 'Amina',
            'last_name' => 'Yusuf',
            'gender' => 'female',
        ])->assertCreated()->json('data.id');

        return compact('tenant', 'owner', 'plan', 'branch', 'doctor', 'patient', 'specialty');
    }

    private function payload(array $c, array $extra = []): array
    {
        return array_merge([
            'branch_id' => $c['branch'],
            'patient_id' => $c['patient'],
            'doctor_id' => $c['doctor'],
            'order_date' => now('Africa/Nairobi')->toDateString(),
            'priority' => 'routine',
            'clinical_indication' => 'Fever workup',
            'notes' => 'Collect sample before breakfast',
            'items' => [
                ['test_name' => 'Complete Blood Count (CBC)', 'test_code' => 'CBC', 'category' => 'hematology', 'specimen_type' => 'blood'],
                ['test_name' => 'Malaria RDT / Blood Film', 'test_code' => 'MP', 'category' => 'parasitology', 'specimen_type' => 'blood'],
            ],
        ], $extra);
    }

    public function test_schema_contains_no_lab_result_columns(): void
    {
        foreach (['lab_orders', 'lab_order_items'] as $table) {
            foreach (['result', 'results', 'result_value', 'result_notes', 'reference_range', 'verified_by', 'resulted_at'] as $forbidden) {
                $this->assertFalse(Schema::hasColumn($table, $forbidden), "Unexpected result column {$forbidden} on {$table}");
            }
        }
    }

    public function test_doctor_can_order_edit_view_on_patient_and_print_lab_request(): void
    {
        $c = $this->clinic();
        $test = $this->postJson('/api/v1/clinic/laboratory/tests', [
            'name' => 'Fasting Blood Sugar (FBS)',
            'code' => 'FBS',
            'category' => 'biochemistry',
            'specimen_type' => 'blood',
        ])->assertCreated()->json('data');

        $payload = $this->payload($c);
        $payload['items'][] = ['lab_test_id' => $test['id'], 'test_name' => $test['name'], 'instructions' => 'Fasting 8h'];

        $id = $this->postJson(self::ROOT, $payload)
            ->assertCreated()
            ->assertJsonPath('data.order_number', 'LAB-000001')
            ->assertJsonPath('data.status', 'ordered')
            ->assertJsonCount(3, 'data.items')
            ->json('data.id');

        $this->putJson(self::ROOT.'/'.$id, $this->payload($c, [
            'priority' => 'urgent',
            'clinical_indication' => 'Updated workup',
        ]))->assertOk()
            ->assertJsonPath('data.priority', 'urgent')
            ->assertJsonPath('data.clinical_indication', 'Updated workup');

        $this->getJson(self::ROOT.'?patient_id='.$c['patient'])
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.order_number', 'LAB-000001')
            ->assertJsonPath('data.0.items.0.test_name', 'Complete Blood Count (CBC)');

        $this->get(self::ROOT.'/'.$id.'/print')
            ->assertOk()
            ->assertSee('LAB-000001')
            ->assertSee('Complete Blood Count (CBC)')
            ->assertSee('Malaria RDT / Blood Film');

        $this->getJson(self::ROOT.'/'.$id.'/activity')
            ->assertOk()
            ->assertJsonPath('data.data.0.action', 'lab_order.printed');

        $logs = DB::table('platform_audit_logs')->where('action', 'like', 'lab_order.%')->get()->toJson();
        $this->assertStringNotContainsString('Updated workup', $logs);

        $this->deleteJson(self::ROOT.'/'.$id)->assertMethodNotAllowed();
    }

    public function test_result_and_forbidden_fields_are_rejected(): void
    {
        $c = $this->clinic();
        foreach ([
            ['result' => 'Positive'],
            ['results' => ['CBC' => 'Normal']],
            ['result_value' => '12.5'],
            ['result_notes' => 'Normal'],
            ['status' => 'completed'],
            ['order_number' => 'LAB-999999'],
            ['tenant_id' => 999],
            ['items' => []],
        ] as $invalid) {
            $this->postJson(self::ROOT, $this->payload($c, $invalid))->assertUnprocessable();
        }

        $withItemResult = $this->payload($c);
        $withItemResult['items'][0]['result'] = 'Negative';
        $this->postJson(self::ROOT, $withItemResult)->assertUnprocessable();
    }

    public function test_cancel_requires_reason_retains_order_and_blocks_edits(): void
    {
        $c = $this->clinic();
        $id = $this->postJson(self::ROOT, $this->payload($c))->assertCreated()->json('data.id');

        $this->postJson(self::ROOT.'/'.$id.'/cancel', [])->assertUnprocessable();
        $this->postJson(self::ROOT.'/'.$id.'/cancel', ['reason' => 'Ordered by mistake'])
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled')
            ->assertJsonPath('data.cancellation_reason', 'Ordered by mistake');

        $this->putJson(self::ROOT.'/'.$id, $this->payload($c))->assertUnprocessable();
        $this->postJson(self::ROOT.'/'.$id.'/cancel', ['reason' => 'Again'])->assertUnprocessable();
        $this->assertDatabaseHas('lab_orders', ['id' => $id, 'cancelled_by' => $c['owner']->id]);

        $this->getJson(self::ROOT.'/stats')
            ->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.ordered', 0)
            ->assertJsonPath('data.cancelled', 1);
    }

    public function test_tenant_isolation_and_permissions_are_enforced(): void
    {
        $a = $this->clinic('alpha');
        $id = $this->postJson(self::ROOT, $this->payload($a))->assertCreated()->json('data.id');
        $testId = $this->postJson('/api/v1/clinic/laboratory/tests', ['name' => 'Tenant A Test'])->assertCreated()->json('data.id');

        $b = $this->clinic('beta');
        $this->getJson(self::ROOT.'/'.$id)->assertNotFound();
        $this->putJson(self::ROOT.'/'.$id, $this->payload($b))->assertNotFound();
        $this->postJson(self::ROOT.'/'.$id.'/cancel', ['reason' => 'No'])->assertNotFound();

        foreach (['patient_id' => $a['patient'], 'doctor_id' => $a['doctor'], 'branch_id' => $a['branch']] as $field => $val) {
            $this->postJson(self::ROOT, $this->payload($b, [$field => $val]))->assertUnprocessable();
        }

        $badItem = $this->payload($b);
        $badItem['items'][0]['lab_test_id'] = $testId;
        $this->postJson(self::ROOT, $badItem)->assertUnprocessable();
        $this->getJson('/api/v1/clinic/laboratory/tests?search=Tenant')->assertJsonCount(0, 'data');

        // Read-only staff (e.g., nurse/receptionist) can view patient lab orders but cannot create/edit/cancel
        DB::table('tenant_memberships')
            ->where('tenant_id', $a['tenant']->id)
            ->where('user_id', $a['owner']->id)
            ->update(['permissions' => json_encode(['laboratory.view', 'laboratory.view_all_doctors'])]);
        $this->select($a['owner'], $a['tenant']->id);
        $this->getJson(self::ROOT.'?patient_id='.$a['patient'])->assertOk()->assertJsonCount(1, 'data');
        $this->postJson(self::ROOT, $this->payload($a))->assertForbidden();
        $this->putJson(self::ROOT.'/'.$id, $this->payload($a))->assertForbidden();
        $this->postJson(self::ROOT.'/'.$id.'/cancel', ['reason' => 'No'])->assertForbidden();
        $this->getJson(self::ROOT.'/'.$id.'/print')->assertForbidden();
    }

    public function test_non_clinic_business_types_cannot_access_laboratory(): void
    {
        $this->seed(\Database\Seeders\BusinessTypeSeeder::class);
        $c = $this->clinic('salonx');
        $c['tenant']->update(['business_type_id' => BusinessType::where('slug', 'beauty-salon')->value('id')]);
        $this->getJson(self::ROOT)->assertForbidden()->assertJsonPath('code', 'BUSINESS_MODULE_UNAVAILABLE');
    }
}
