<?php

namespace Tests\Feature;

use App\Models\{Plan, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PharmacyModuleTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(string $name = 'clinic-pharm', string $business = 'clinic', array $extraFeatures = []): array
    {
        require_once base_path('tests/Support/clinic-billing-fixture.php');
        $f = clinicBillingFixture($name, $business);
        $plan = Plan::findOrFail($f['plan']);
        $features = array_merge($plan->features ?? [], array_fill_keys([
            'prescriptions', 'pharmacy', 'medicine_inventory', 'stock_alerts', 'suppliers', 'purchases',
        ], true), $extraFeatures);
        $plan->update(['features' => $features]);
        $this->login($f);

        return $f;
    }

    private function login(array $f): void
    {
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $this->withHeader('Origin', 'http://localhost')
            ->actingAs(User::findOrFail($f['user']))
            ->postJson('/api/v1/session/clinic', ['clinic_id' => $f['tenant']])
            ->assertOk();
    }

    private function createPrescription(array $f, ?int $medId = null, float $qty = 10): array
    {
        return $this->postJson('/api/v1/clinic/prescriptions', [
            'branch_id' => $f['branch'],
            'patient_id' => $f['patient'],
            'doctor_id' => $f['doctor'],
            'prescription_date' => now()->toDateString(),
            'status' => 'active',
            'items' => [[
                'medication_id' => $medId,
                'medication_name' => 'Amoxicillin 500mg',
                'dose' => '1 capsule',
                'route' => 'oral',
                'frequency' => 'tid',
                'duration' => '5 days',
                'quantity' => $qty,
            ]],
        ])->assertCreated()->json('data');
    }

    public function test_clinic_and_dental_share_pharmacy_while_non_healthcare_and_missing_features_are_blocked(): void
    {
        foreach (['beauty-salon', 'stadium'] as $business) {
            $this->fixture($business, $business);
            $this->getJson('/api/v1/pharmacy/options')->assertForbidden()->assertJsonPath('code', 'BUSINESS_MODULE_UNAVAILABLE');
        }

        foreach (['clinic', 'dental'] as $business) {
            $f = $this->fixture('shared-'.$business, $business);
            $this->getJson('/api/v1/pharmacy/options')->assertOk()->assertJsonPath('data.currency', 'USD');
            $p = $this->createPrescription($f);
            $this->postJson('/api/v1/clinic/prescriptions/'.$p['id'].'/send-to-pharmacy')->assertOk()->assertJsonPath('data.status', 'pending');
            $this->getJson('/api/v1/pharmacy/queue')->assertOk()->assertJsonPath('data.data.0.id', $p['id']);
        }

        $f = $this->fixture('plan-gate', 'dental', ['medicine_inventory' => false, 'suppliers' => false]);
        $this->getJson('/api/v1/pharmacy/medications')->assertForbidden()->assertJsonPath('code', 'PLAN_FEATURE_UNAVAILABLE');
        $this->getJson('/api/v1/pharmacy/suppliers')->assertForbidden()->assertJsonPath('code', 'PLAN_FEATURE_UNAVAILABLE');
        $this->getJson('/api/v1/pharmacy/queue')->assertOk();
    }

    public function test_fefo_inventory_deduction_on_dispensing_and_settings_guards(): void
    {
        $f = $this->fixture('fefo', 'dental');

        $med = $this->postJson('/api/v1/pharmacy/medications', [
            'name' => 'Amoxicillin',
            'generic_name' => 'Amoxicillin',
            'strength' => '500mg',
            'dosage_form' => 'Capsule',
            'sku' => 'AMOX-500',
            'unit' => 'capsule',
            'reorder_level' => 15,
            'default_cost_price' => 0.50,
            'default_selling_price' => 1.25,
            'track_inventory' => true,
            'is_controlled' => false,
            'active' => true,
        ])->assertCreated()->json('data');

        // Missing batch_number / expiry_date rejected by clinic_settings.pharmacy defaults
        $this->postJson('/api/v1/pharmacy/batches', [
            'medication_id' => $med['id'],
            'quantity' => 5,
        ])->assertUnprocessable();

        // Expired batch must be ignored by FEFO
        $this->postJson('/api/v1/pharmacy/batches', [
            'medication_id' => $med['id'],
            'batch_number' => 'EXP-OLD',
            'expiry_date' => now()->subDay()->toDateString(),
            'quantity' => 50,
            'unit_cost' => 0.40,
        ])->assertCreated()->assertJsonPath('data.status', 'expired');

        $b1 = $this->postJson('/api/v1/pharmacy/batches', [
            'medication_id' => $med['id'],
            'batch_number' => 'BATCH-SOON',
            'expiry_date' => now()->addDays(20)->toDateString(),
            'quantity' => 4,
            'unit_cost' => 0.50,
        ])->assertCreated()->json('data');

        $b2 = $this->postJson('/api/v1/pharmacy/batches', [
            'medication_id' => $med['id'],
            'batch_number' => 'BATCH-LATER',
            'expiry_date' => now()->addDays(120)->toDateString(),
            'quantity' => 10,
            'unit_cost' => 0.55,
        ])->assertCreated()->json('data');

        $p = $this->createPrescription($f, $med['id'], 10);
        $this->postJson('/api/v1/clinic/prescriptions/'.$p['id'].'/send-to-pharmacy')->assertOk();

        // Insufficient stock fails cleanly when requesting 15 (only 14 non-expired available)
        DB::table('prescription_items')->where('id', $p['items'][0]['id'])->update(['quantity' => 15]);
        $this->postJson('/api/v1/pharmacy/queue/'.$p['id'].'/dispense', [
            'items' => [['id' => $p['items'][0]['id'], 'dispensed_quantity' => 15]],
        ])->assertUnprocessable();
        $this->assertDatabaseHas('pharmacy_batches', ['id' => $b1['id'], 'quantity_on_hand' => 4]);

        // Restore quantity to 10 and dispense 7 -> consumes all 4 from b1 (depleted) and 3 from b2 (7 left)
        DB::table('prescription_items')->where('id', $p['items'][0]['id'])->update(['quantity' => 10]);
        $this->postJson('/api/v1/pharmacy/queue/'.$p['id'].'/dispense', [
            'items' => [['id' => $p['items'][0]['id'], 'dispensed_quantity' => 7]],
        ])->assertOk()->assertJsonPath('data.status', 'partially_dispensed');

        $this->assertDatabaseHas('pharmacy_batches', ['id' => $b1['id'], 'quantity_on_hand' => 0, 'status' => 'depleted']);
        $this->assertDatabaseHas('pharmacy_batches', ['id' => $b2['id'], 'quantity_on_hand' => 7, 'status' => 'active']);

        // Idempotent retry with same dispensed_quantity does not double-deduct
        $this->postJson('/api/v1/pharmacy/queue/'.$p['id'].'/dispense', [
            'items' => [['id' => $p['items'][0]['id'], 'dispensed_quantity' => 7]],
        ])->assertOk();
        $this->assertDatabaseHas('pharmacy_batches', ['id' => $b2['id'], 'quantity_on_hand' => 7]);

        // Alerts show both low stock (7 <= 15) and expiring batch (<= 30 days)
        $this->postJson('/api/v1/pharmacy/batches/'.$b2['id'].'/adjust', [
            'movement_type' => 'adjustment_out',
            'quantity' => 2,
            'reason' => 'Damaged blister pack',
        ])->assertOk()->assertJsonPath('data.quantity_on_hand', '5.00');

        $alerts = $this->getJson('/api/v1/pharmacy/alerts')->assertOk()->json('data');
        $this->assertSame($med['id'], $alerts['low_stock'][0]['medication_id']);
        $this->assertSame(5.0, (float) $alerts['low_stock'][0]['stock_on_hand']);
        $this->assertCount(1, $this->getJson('/api/v1/pharmacy/movements?movement_type=adjustment_out')->assertOk()->json('data.data'));
    }

    public function test_suppliers_purchases_and_pharmacy_billing_adapter_with_isolation(): void
    {
        $f = $this->fixture('ops', 'clinic');

        $med = $this->postJson('/api/v1/pharmacy/medications', [
            'name' => 'Ibuprofen 400mg',
            'unit' => 'tablet',
            'default_cost_price' => 0.20,
            'default_selling_price' => 1.00,
            'track_inventory' => true,
            'is_controlled' => false,
            'active' => true,
        ])->assertCreated()->json('data');

        $supplier = $this->postJson('/api/v1/pharmacy/suppliers', [
            'name' => 'MedSupply East Africa',
            'code' => 'SUP-01',
            'phone' => '+252612000111',
        ])->assertCreated()->json('data');

        $po = $this->postJson('/api/v1/pharmacy/purchases', [
            'supplier_id' => $supplier['id'],
            'order_date' => now()->toDateString(),
            'status' => 'ordered',
            'items' => [[
                'medication_id' => $med['id'],
                'ordered_quantity' => 20,
                'unit_cost' => 0.20,
                'selling_price' => 1.00,
            ]],
        ])->assertCreated()->assertJsonPath('data.purchase_number', 'PO-000001')->json('data');

        $this->postJson('/api/v1/pharmacy/purchases/'.$po['id'].'/receive', [
            'supplier_invoice_no' => 'SINV-100',
            'items' => [[
                'id' => $po['items'][0]['id'],
                'receive_quantity' => 20,
                'batch_number' => 'IBU-2026',
                'expiry_date' => now()->addYear()->toDateString(),
            ]],
        ])->assertOk()->assertJsonPath('data.status', 'received');

        // Direct sale -> completes -> deducts 3 tablets -> issues billing invoice
        $sale = $this->postJson('/api/v1/pharmacy/sales', [
            'patient_id' => $f['patient'],
            'complete' => true,
            'items' => [[
                'medication_id' => $med['id'],
                'quantity' => 3,
                'unit_price' => 1.00,
            ]],
        ])->assertCreated()->assertJsonPath('data.sale_number', 'PHM-000001')->assertJsonPath('data.status', 'completed')->json('data');

        $this->assertDatabaseHas('pharmacy_batches', ['medication_id' => $med['id'], 'quantity_on_hand' => 17]);

        $inv = $this->postJson('/api/v1/pharmacy/sales/'.$sale['id'].'/invoice')
            ->assertCreated()
            ->assertJsonPath('data.source.type', 'pharmacy_sale')
            ->assertJsonPath('data.total', '3.00')
            ->json('data');

        // Repeated invoice issuance returns the same invoice idempotently
        $inv2 = $this->postJson('/api/v1/pharmacy/sales/'.$sale['id'].'/invoice')->assertCreated()->json('data');
        $this->assertSame($inv['id'], $inv2['id']);

        // Shared billing payment works cleanly
        $this->postJson('/api/v1/billing/invoices/'.$inv['id'].'/payments', [
            'amount' => '3.00',
            'method' => 'cash',
            'idempotency_key' => 'phm-pay-1',
        ])->assertOk()->assertJsonPath('data.status', 'paid');

        // Prescription-linked sale avoids double-deducting items already deducted during queue dispensing
        $p = $this->createPrescription($f, $med['id'], 5);
        $this->postJson('/api/v1/clinic/prescriptions/'.$p['id'].'/send-to-pharmacy')->assertOk();
        $this->postJson('/api/v1/pharmacy/queue/'.$p['id'].'/dispense', [
            'items' => [['id' => $p['items'][0]['id'], 'dispensed_quantity' => 5]],
        ])->assertOk();
        $this->assertDatabaseHas('pharmacy_batches', ['medication_id' => $med['id'], 'quantity_on_hand' => 12]);

        $rxSale = $this->postJson('/api/v1/pharmacy/sales', [
            'prescription_id' => $p['id'],
            'complete' => true,
            'items' => [[
                'medication_id' => $med['id'],
                'prescription_item_id' => $p['items'][0]['id'],
                'quantity' => 5,
                'unit_price' => 1.00,
            ]],
        ])->assertCreated()->json('data');
        $this->assertSame('completed', $rxSale['status']);
        // Still 12 on hand (not deducted twice)
        $this->assertDatabaseHas('pharmacy_batches', ['medication_id' => $med['id'], 'quantity_on_hand' => 12]);

        // Cross-tenant isolation check
        $other = $this->fixture('other-clinic', 'dental');
        $this->getJson('/api/v1/pharmacy/purchases/'.$po['id'])->assertNotFound();
        $this->getJson('/api/v1/pharmacy/sales/'.$sale['id'])->assertNotFound();
        $this->postJson('/api/v1/pharmacy/sales/'.$sale['id'].'/invoice')->assertNotFound();
        $this->assertCount(0, $this->getJson('/api/v1/pharmacy/medications')->assertOk()->json('data.data'));

        // Stale branch header returns 409
        $this->withHeader('X-Branch-Context', '999999')->getJson('/api/v1/pharmacy/queue')->assertStatus(409);
    }

    public function test_walk_in_pos_checkout_controlled_drug_guard_and_receipts(): void
    {
        $f = $this->fixture('walkin-pos', 'clinic');

        $otc = $this->postJson('/api/v1/pharmacy/medications', [
            'name' => 'Paracetamol 500mg',
            'sku' => 'PCM-500',
            'barcode' => '890123456',
            'unit' => 'pack',
            'default_cost_price' => 1.00,
            'default_selling_price' => 2.50,
            'track_inventory' => true,
            'is_controlled' => false,
            'active' => true,
        ])->assertCreated()->json('data');

        $controlled = $this->postJson('/api/v1/pharmacy/medications', [
            'name' => 'Tramadol 50mg',
            'sku' => 'TRM-50',
            'unit' => 'tablet',
            'default_selling_price' => 5.00,
            'track_inventory' => true,
            'is_controlled' => true,
            'active' => true,
        ])->assertCreated()->json('data');

        $this->postJson('/api/v1/pharmacy/batches', [
            'medication_id' => $otc['id'],
            'batch_number' => 'PCM-B1',
            'expiry_date' => now()->addMonths(6)->toDateString(),
            'quantity' => 10,
            'unit_cost' => 1.00,
        ])->assertCreated();

        // Walk-in POS cannot sell controlled medication
        $this->postJson('/api/v1/pharmacy/pos/checkout', [
            'customer_type' => 'walk_in',
            'method' => 'cash',
            'items' => [['medication_id' => $controlled['id'], 'quantity' => 1, 'unit_price' => 5.00]],
        ])->assertUnprocessable();

        // POS catalog search finds by barcode
        $this->getJson('/api/v1/pharmacy/pos/catalog?search=890123456')
            ->assertOk()
            ->assertJsonPath('data.0.id', $otc['id'])
            ->assertJsonPath('data.0.branch_stock', 10);

        // One-step walk-in POS checkout creates completed sale, deducts stock, issues paid invoice & receipt
        $checkout = $this->postJson('/api/v1/pharmacy/pos/checkout', [
            'customer_type' => 'walk_in',
            'customer_name' => 'Walk-in Buyer',
            'customer_phone' => '+252611223344',
            'method' => 'cash',
            'pay_now' => true,
            'items' => [['medication_id' => $otc['id'], 'quantity' => 2, 'unit_price' => 2.50]],
        ])->assertCreated()->json('data');

        $this->assertSame('walk_in', $checkout['sale']['customer_type']);
        $this->assertNull($checkout['sale']['patient_id']);
        $this->assertSame('Walk-in Buyer', $checkout['sale']['customer_name']);
        $this->assertSame('completed', $checkout['sale']['status']);
        $this->assertSame('paid', $checkout['invoice']['status']);
        $this->assertSame('5.00', $checkout['invoice']['total']);
        $this->assertSame('walk_in', $checkout['invoice']['customer']['type']);
        $this->assertNotEmpty($checkout['invoice']['payments'][0]['receipt']['number'] ?? null);
        $this->assertDatabaseHas('pharmacy_batches', ['medication_id' => $otc['id'], 'quantity_on_hand' => 8]);

        // Receipt endpoint works for walk-in invoices
        $paymentId = $checkout['invoice']['payments'][0]['id'];
        $this->getJson('/api/v1/billing/payments/'.$paymentId.'/receipt')
            ->assertOk()
            ->assertJsonPath('data.snapshot.customer_name', 'Walk-in Buyer');

        // Default name falls back to "Walk-in Customer" when omitted
        $anon = $this->postJson('/api/v1/pharmacy/pos/checkout', [
            'customer_type' => 'walk_in',
            'method' => 'cash',
            'items' => [['medication_id' => $otc['id'], 'quantity' => 1, 'unit_price' => 2.50]],
        ])->assertCreated()->json('data');
        $this->assertSame('Walk-in Customer', $anon['sale']['customer_name']);
        $this->assertSame('Walk-in Customer', $anon['invoice']['customer']['name']);
    }
}
