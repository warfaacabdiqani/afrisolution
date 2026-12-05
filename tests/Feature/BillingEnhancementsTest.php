<?php

namespace Tests\Feature;

use App\Models\{Appointment, BusinessType, Doctor, LabOrder, Patient, Plan, User};
use App\Services\{ClinicSettingsService, PlatformService};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class BillingEnhancementsTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): array
    {
        require_once base_path('tests/Support/clinic-billing-fixture.php');
        $f = clinicBillingFixture('billing-enhancements', 'clinic');
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $this->withHeader('Origin', 'http://localhost')
            ->actingAs(User::findOrFail($f['user']))
            ->postJson('/api/v1/session/clinic', ['clinic_id' => $f['tenant']])
            ->assertOk();

        return $f;
    }

    public function test_manual_invoice_discount_policy_and_customer_search(): void
    {
        $f = $this->fixture();

        $this->getJson('/api/v1/billing/customers?type=patient&search=Amina')
            ->assertOk()
            ->assertJsonPath('data.0.id', $f['patient']);

        // Discount disabled rejects non-zero discount
        app(ClinicSettingsService::class)->set($f['tenant'], 'billing', ['discount_policy' => 'disabled'], $f['user']);
        $this->postJson('/api/v1/billing/invoices', [
            'branch_id' => $f['branch'],
            'customer_type' => 'patient',
            'customer_id' => $f['patient'],
            'discount' => '5.00',
            'items' => [['description' => 'Dressing', 'quantity' => 1, 'unit_price' => '25.00']],
        ])->assertStatus(422)->assertJsonValidationErrors('discount');

        // Re-enable discount and create walk-in + patient manual invoices
        app(ClinicSettingsService::class)->set($f['tenant'], 'billing', ['discount_policy' => 'approval_required', 'tax_rate' => 10], $f['user']);
        $inv = $this->postJson('/api/v1/billing/invoices', [
            'branch_id' => $f['branch'],
            'customer_type' => 'walk_in',
            'customer_name' => 'Walk-in Test',
            'discount' => '5.00',
            'items' => [['description' => 'Medical Certificate', 'quantity' => 2, 'unit_price' => '15.00']],
        ])->assertCreated();

        $inv->assertJsonPath('data.customer.type', 'walk_in')
            ->assertJsonPath('data.customer.name', 'Walk-in Test')
            ->assertJsonPath('data.source.type', 'manual')
            ->assertJsonPath('data.subtotal', '30.00')
            ->assertJsonPath('data.discount', '5.00')
            ->assertJsonPath('data.tax', '2.50')
            ->assertJsonPath('data.total', '27.50');
    }

    public function test_lab_order_pricing_billing_and_pending_queue(): void
    {
        $f = $this->fixture();

        $test = $this->postJson('/api/v1/clinic/laboratory/tests', [
            'name' => 'Complete Blood Count',
            'code' => 'CBC',
            'category' => 'hematology',
            'specimen_type' => 'blood',
            'price' => '12.50',
        ])->assertCreated()->json('data');

        $order = $this->postJson('/api/v1/clinic/laboratory/orders', [
            'branch_id' => $f['branch'],
            'patient_id' => $f['patient'],
            'doctor_id' => $f['doctor'],
            'order_date' => now('Africa/Nairobi')->toDateString(),
            'priority' => 'routine',
            'items' => [
                ['lab_test_id' => $test['id'], 'test_name' => $test['name']],
                ['test_name' => 'Urinalysis', 'unit_price' => '7.50'],
            ],
        ])->assertCreated()->json('data');

        $this->assertSame('20.00', $order['estimated_total']);

        // Pending queue should list both the completed appointment and the lab order
        $pending = $this->getJson('/api/v1/billing/pending')->assertOk()->json('data');
        $sourceTypes = collect($pending)->pluck('source_type')->all();
        $this->assertContains('clinic_appointment', $sourceTypes);
        $this->assertContains('lab_order', $sourceTypes);

        // Invoice the lab order directly
        $labInvoice = $this->postJson('/api/v1/clinic/laboratory/orders/' . $order['id'] . '/invoice')
            ->assertCreated()
            ->assertJsonPath('data.source.type', 'lab_order')
            ->assertJsonPath('data.total', '20.00')
            ->json('data');

        // Lab order now reflects invoice_id and disappears from pending queue
        $this->getJson('/api/v1/clinic/laboratory/orders/' . $order['id'])
            ->assertOk()
            ->assertJsonPath('data.invoice_id', $labInvoice['id']);

        $pendingAfter = $this->getJson('/api/v1/billing/pending')->assertOk()->json('data');
        $this->assertNotContains('lab_order', collect($pendingAfter)->pluck('source_type')->all());
    }

    public function test_invoice_filters_refund_void_and_csv_export(): void
    {
        $f = $this->fixture();

        $invoice = $this->postJson('/api/v1/billing/invoices', [
            'branch_id' => $f['branch'],
            'customer_type' => 'patient',
            'customer_id' => $f['patient'],
            'items' => [['description' => 'Procedure', 'quantity' => 1, 'unit_price' => '40.00']],
        ])->assertCreated()->json('data');

        // Filter by search & status
        $this->getJson('/api/v1/billing/invoices?status=unpaid&search=' . $invoice['number'])
            ->assertOk()
            ->assertJsonPath('stats.unpaid_count', 1)
            ->assertJsonCount(1, 'data.data');

        // Pay invoice
        $paid = $this->postJson('/api/v1/billing/invoices/' . $invoice['id'] . '/payments', [
            'amount' => '40.00',
            'method' => 'cash',
            'idempotency_key' => 'pay-1',
        ])->assertOk()->assertJsonPath('data.status', 'paid')->json('data');

        $paymentId = $paid['payments'][0]['id'];

        // Voiding a paid invoice is rejected
        $this->postJson('/api/v1/billing/invoices/' . $invoice['id'] . '/void', [
            'reason' => 'Mistake',
        ])->assertStatus(422);

        // Refund rejected when disabled
        app(ClinicSettingsService::class)->set($f['tenant'], 'billing', ['refunds' => false], $f['user']);
        $this->postJson('/api/v1/billing/payments/' . $paymentId . '/refund', [
            'reason' => 'Overcharged',
            'idempotency_key' => 'ref-1',
        ])->assertStatus(422);

        // Enable refunds and refund payment
        app(ClinicSettingsService::class)->set($f['tenant'], 'billing', ['refunds' => true], $f['user']);
        $refunded = $this->postJson('/api/v1/billing/payments/' . $paymentId . '/refund', [
            'reason' => 'Duplicate charge',
            'idempotency_key' => 'ref-1',
        ])->assertOk()
            ->assertJsonPath('data.status', 'unpaid')
            ->assertJsonPath('data.paid', '0.00')
            ->assertJsonPath('data.balance', '40.00')
            ->json('data');

        $this->assertCount(2, $refunded['payments']);

        // Double refund rejected
        $this->postJson('/api/v1/billing/payments/' . $paymentId . '/refund', [
            'reason' => 'Again',
            'idempotency_key' => 'ref-2',
        ])->assertStatus(422);

        // CSV Export works before voiding
        $today = now('Africa/Nairobi')->toDateString();
        $csv = $this->get('/api/v1/billing/reports/export?from=' . $today . '&to=' . $today)
            ->assertOk();
        $this->assertStringContainsString($invoice['number'], $csv->streamedContent());

        // Now voiding the refunded/unpaid invoice succeeds
        $this->postJson('/api/v1/billing/invoices/' . $invoice['id'] . '/void', [
            'reason' => 'Cancelled by patient',
        ])->assertOk()
            ->assertJsonPath('data.status', 'void')
            ->assertJsonPath('data.balance', '0.00');
    }
}
