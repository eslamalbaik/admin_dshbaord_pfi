<?php

namespace Tests\Feature;

use App\Models\Contractor;
use App\Models\User;
use App\Rules\MembershipNumber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * الحسابات التجريبية (is_test): رقم عضويتها برا تسلسل المقاولين (T1، T2...) وما بتحجز ولا بتأثر
 * على رقم المقاول الحقيقي التالي.
 */
class ContractorTestAccountTest extends TestCase
{
    use RefreshDatabase;

    private function contractor(string $number, array $attrs = []): Contractor
    {
        return Contractor::create(array_merge([
            'name'              => 'شركة ' . $number,
            'membership_number' => $number,
            'status'            => 'active',
            'is_frozen'         => false,
            'phone'             => '0599000000',
        ], $attrs));
    }

    public function test_marking_test_moves_number_out_of_sequence_and_unmarking_gives_next_real_number(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']), ['*']);
        $this->contractor('940_g');
        $c = $this->contractor('941_g');

        $this->patchJson("/api/v1/contractors/{$c->id}/test-account", ['is_test' => true])
            ->assertOk()->assertJsonPath('items.membership_number', 'T1')->assertJsonPath('items.is_test', true);
        $this->assertSame('T1', $c->fresh()->membership_number);

        // T1 ما بيدخل بحساب التسلسل: أعلى رقم حقيقي صار 940_g
        $this->assertSame('941_g', Contractor::nextMembershipNumber());
        $this->assertSame('T2', Contractor::nextTestMembershipNumber());

        $this->patchJson("/api/v1/contractors/{$c->id}/test-account", ['is_test' => false])
            ->assertOk()->assertJsonPath('items.membership_number', '941_g')->assertJsonPath('items.is_test', false);
    }

    public function test_test_numbers_are_not_counted_in_the_real_sequence(): void
    {
        $this->contractor('950_g');
        $this->contractor('T7', ['is_test' => true]);
        $this->contractor('T9_deleted_3', ['is_test' => true])->delete();

        $this->assertSame('951_g', Contractor::nextMembershipNumber());
        $this->assertSame('T10', Contractor::nextTestMembershipNumber());
    }

    public function test_number_format_rules(): void
    {
        $this->assertTrue(MembershipNumber::isTestNumber('T1'));
        $this->assertFalse(MembershipNumber::isTestNumber('T0'));
        $this->assertFalse(MembershipNumber::isTestNumber('1_g'));
        $this->assertFalse(MembershipNumber::isValid('T1'));
        $this->assertSame('T5', MembershipNumber::normalize('t5'));
        $this->assertSame('184_g', MembershipNumber::normalize('184'));
    }

    public function test_test_account_logs_in_with_its_t_number(): void
    {
        $this->contractor('T3', [
            'is_test' => true, 'password' => Hash::make('Secret@1234'), 'phone_verified_at' => now(), 'profile_completed' => true,
        ]);

        $this->postJson('/api/v1/contractor/auth/login', ['identifier' => 't3', 'password' => 'Secret@1234'])
            ->assertOk();
    }
}
