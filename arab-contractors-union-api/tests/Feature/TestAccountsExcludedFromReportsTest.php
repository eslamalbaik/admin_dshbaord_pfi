<?php

namespace Tests\Feature;

use App\Models\Contractor;
use App\Models\ContractorDue;
use App\Models\Payment;
use App\Models\Penalty;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * دفعات وذمم وغرامات الحسابات التجريبية (is_test) ما بتدخل بالتقارير ولا ملخصات الذمم والأرصدة
 * ولا إحصائيات اللوحة — بس بتضل ظاهرة بالقوائم مع is_test.
 */
class TestAccountsExcludedFromReportsTest extends TestCase
{
    use RefreshDatabase;

    private Contractor $real;
    private Contractor $test;

    protected function setUp(): void
    {
        parent::setUp();
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']), ['*']);

        $this->real = $this->contractorWithMoney('940_g', false, payment: 100, due: 30, penalty: 20);
        $this->test = $this->contractorWithMoney('T1', true, payment: 5000, due: 700, penalty: 900);
    }

    private function contractorWithMoney(string $number, bool $isTest, float $payment, float $due, float $penalty): Contractor
    {
        $c = Contractor::create([
            'name' => 'شركة ' . $number, 'membership_number' => $number, 'status' => 'active',
            'is_frozen' => false, 'is_test' => $isTest, 'phone' => '0599000000',
        ]);
        Payment::create([
            'contractor_id' => $c->id, 'type' => 'membership', 'amount' => $payment, 'amount_jod' => $payment,
            'currency' => 'JOD', 'status' => 'paid', 'payment_method' => 'bank_transfer', 'paid_at' => now(),
        ]);
        ContractorDue::create([
            'contractor_id' => $c->id, 'year' => 2026, 'description' => 'رسوم عضوية 2026',
            'amount_jod' => $due, 'paid_jod' => 0, 'status' => 'unpaid', 'source' => 'manual',
        ]);
        Penalty::create(['contractor_id' => $c->id, 'reason' => 'مخالفة', 'amount' => $penalty, 'status' => 'unpaid']);

        return $c;
    }

    public function test_reports_summary_ignores_test_accounts(): void
    {
        $items = $this->getJson('/api/v1/reports/summary?period=annual&year=' . now()->year)->assertOk()->json();

        $this->assertEquals(100, $items['revenue']);
        $this->assertSame(1, $items['newContractors']);
        $this->assertSame(1, $items['penaltiesIssued']);
        $this->assertEquals(20, $items['penaltiesAmount']);
    }

    public function test_dues_summary_ignores_test_accounts_but_list_flags_them(): void
    {
        $summary = $this->getJson('/api/v1/dashboard/dues/summary')->assertOk()->json('items');
        $this->assertEquals(50, $summary['outstanding_total_jod']);
        $this->assertSame(1, $summary['contractors_with_dues']);
        $this->assertSame(1, $summary['dues_count']);

        $rows = collect($this->getJson('/api/v1/dashboard/dues/by-contractor')->assertOk()->json('items'));
        $this->assertTrue($rows->firstWhere('membership_number', 'T1')['is_test']);
        $this->assertFalse($rows->firstWhere('membership_number', '940_g')['is_test']);
    }

    public function test_balances_summary_ignores_test_accounts_but_list_flags_them(): void
    {
        $summary = $this->getJson('/api/v1/dashboard/balances/summary')->assertOk()->json('items');
        $this->assertSame(1, $summary['debit_count'] + $summary['credit_count'] + $summary['zero_count']);

        $rows = collect($this->getJson('/api/v1/dashboard/balances?per_page=50')->assertOk()->json('items'));
        $this->assertTrue($rows->firstWhere('membership_number', 'T1')['is_test']);
    }

    public function test_dashboard_scopes_drop_test_accounts_records_only(): void
    {
        $this->assertSame(1, Contractor::real()->count());
        $this->assertEquals(100, Payment::excludingTestContractors()->where('status', 'paid')->sum('amount'));
        $this->assertSame(1, Penalty::excludingTestContractors()->count());
        $this->assertSame(1, ContractorDue::excludingTestContractors()->count());
    }
}
