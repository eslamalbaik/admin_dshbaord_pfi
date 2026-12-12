<?php

namespace Tests\Feature;

use App\Models\Contractor;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * البحث بالاسم بقائمة المقاولين: باسم الشركة أو اسم المفوّض، كل كلمة بأي ترتيب،
 * ومن غير ما يفرق أ/ا ولا ة/ه ولا ى/ي.
 */
class ContractorSmartSearchTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']), ['*']);

        Contractor::create([
            'name'              => 'شركة الباحة الخضراء للتجارة العامة',
            'membership_number' => '950_g',
            'authorized_person' => 'خالد فتحي ظاهر',
            'status'            => 'active',
            'is_frozen'         => false,
        ]);
        Contractor::create([
            'name'              => 'شركة أخرى للمقاولات',
            'membership_number' => '951_g',
            'authorized_person' => 'مصطفى أحمد',
            'status'            => 'active',
            'is_frozen'         => false,
        ]);
    }

    public static function nameInputs(): array
    {
        return [
            'authorized person full'      => ['خالد فتحي ظاهر', '950_g'],
            'authorized person partial'   => ['خالد ظاهر', '950_g'],
            'authorized words reversed'   => ['ظاهر خالد', '950_g'],
            'company taa marbuta as haa'  => ['الباحه الخضراء', '950_g'],
            'company + authorized mixed'  => ['الباحة خالد', '950_g'],
            'hamza-less alef'             => ['احمد', '951_g'],
            'alef maqsura as yaa'         => ['مصطفي', '951_g'],
        ];
    }

    /** @dataProvider nameInputs */
    public function test_finds_contractor_by_name(string $input, string $expected): void
    {
        $this->getJson('/api/v1/contractors?search='.urlencode($input))
            ->assertOk()
            ->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.membership_number', $expected);
    }

    public function test_unrelated_words_match_nothing(): void
    {
        $this->getJson('/api/v1/contractors?search='.urlencode('خالد أحمد'))
            ->assertOk()
            ->assertJsonCount(0, 'items');
    }
}
