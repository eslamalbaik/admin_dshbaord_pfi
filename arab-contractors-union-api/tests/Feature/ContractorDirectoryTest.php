<?php

namespace Tests\Feature;

use App\Models\Contractor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ContractorDirectoryTest extends TestCase
{
    use RefreshDatabase;

    private function contractor(string $name, string $number, string $status = 'active', array $attrs = []): Contractor
    {
        return Contractor::create(array_merge([
            'name'              => $name,
            'membership_number' => $number,
            'status'            => $status,
            'is_frozen'         => false,
            'phone'             => '0599000000',
            'email'             => $number . '@example.com',
        ], $attrs));
    }

    public function test_search_by_name_returns_public_fields_only(): void
    {
        $this->contractor('شركة البناء الحديث', '901_g', 'active', ['city' => 'غزة']);
        $this->contractor('شركة الأمل للمقاولات', '902_g');

        $res = $this->getJson('/api/v1/contractors-directory?search=البناء')->assertOk();

        $res->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.name', 'شركة البناء الحديث')
            ->assertJsonPath('items.0.membership_number', '901_g')
            ->assertJsonPath('items.0.city', 'غزة');

        $item = $res->json('items.0');
        $this->assertArrayNotHasKey('phone', $item);
        $this->assertArrayNotHasKey('email', $item);
        $this->assertArrayNotHasKey('id', $item);
    }

    public function test_search_by_membership_number_with_or_without_suffix(): void
    {
        $this->contractor('شركة الرقم', '184_g');
        $this->contractor('شركة أخرى', '1840_g');

        $this->getJson('/api/v1/contractors-directory?search=184')
            ->assertOk()->assertJsonCount(1, 'items')->assertJsonPath('items.0.membership_number', '184_g');
        $this->getJson('/api/v1/contractors-directory?search=184_g')
            ->assertOk()->assertJsonCount(1, 'items');
    }

    public function test_pending_contractors_are_hidden(): void
    {
        $this->contractor('شركة قيد المراجعة', '903_g', 'pending');

        $this->getJson('/api/v1/contractors-directory?search=المراجعة')
            ->assertOk()->assertJsonCount(0, 'items');
    }

    public function test_filters_by_status_and_specialization(): void
    {
        $this->contractor('شركة طرق', '911_g', 'active', ['specialties' => [
            ['field_lk_type' => 20, 'specialization_lk_type' => 20, 'classification' => 'ثانية'],
        ]]);
        $this->contractor('شركة أبنية', '912_g', 'active', ['specialties' => [
            ['field_lk_type' => 30, 'specialization_lk_type' => 60, 'classification' => 'ثالثة'],
        ]]);
        $this->contractor('شركة منتهية', '913_g', 'expired', ['specialties' => [
            ['field_lk_type' => 20, 'specialization_lk_type' => 20, 'classification' => 'ثانية'],
        ]]);

        $this->getJson('/api/v1/contractors-directory?specialization=20')
            ->assertOk()->assertJsonPath('meta.total', 2);
        $this->getJson('/api/v1/contractors-directory?field=30')
            ->assertOk()->assertJsonCount(1, 'items')->assertJsonPath('items.0.name', 'شركة أبنية');
        $this->getJson('/api/v1/contractors-directory?status=active&specialization=20')
            ->assertOk()->assertJsonCount(1, 'items')->assertJsonPath('items.0.name', 'شركة طرق');
        $this->getJson('/api/v1/contractors-directory?status=expired')
            ->assertOk()->assertJsonCount(1, 'items')->assertJsonPath('items.0.name', 'شركة منتهية');

        $item = $this->getJson('/api/v1/contractors-directory?field=30')->json('items.0');
        $this->assertArrayNotHasKey('_field_ids', $item);
        $this->assertArrayNotHasKey('phone', $item);
    }

    public function test_app_card_fields_and_registered_total(): void
    {
        $this->contractor('شركة متعددة', '921_g', 'active', ['specialties' => [
            ['field_lk_type' => 30, 'specialization_lk_type' => 60, 'classification' => 'ثالثة'],
            ['field_lk_type' => 30, 'specialization_lk_type' => 80, 'classification' => 'اولى ب'],
            ['field_lk_type' => 20, 'specialization_lk_type' => 20, 'classification' => 'ثانية'],
        ]]);
        $this->contractor('شركة ثانية', '922_g');
        $this->contractor('شركة قيد المراجعة', '923_g', 'pending');

        $res = $this->getJson('/api/v1/contractors-directory?search=متعددة')->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('meta.registered_total', 2);

        $fields = collect($res->json('items.0.fields'))->keyBy('code');
        $this->assertSame('أولى ب', $fields[30]['top_grade']);
        $this->assertSame('ثانية', $fields[20]['top_grade']);
    }

    public function test_directory_filters_endpoint_lists_options(): void
    {
        $this->getJson('/api/v1/contractors-directory/filters')
            ->assertOk()
            ->assertJsonStructure(['items' => ['fields', 'grades', 'statuses']]);
    }

    public function test_test_accounts_are_hidden_from_directory_search_and_member_count(): void
    {
        $this->contractor('شركة تجريبية للاختبار', '936_g', 'active', ['is_test' => true]);
        $this->contractor('شركة حقيقية', '937_g');

        $this->getJson('/api/v1/contractors-directory')
            ->assertOk()->assertJsonCount(1, 'items')->assertJsonPath('items.0.membership_number', '937_g');
        $this->getJson('/api/v1/contractors-directory?search=936')
            ->assertOk()->assertJsonCount(0, 'items');
        $this->getJson('/api/v1/contractors-directory?search=تجريبية')
            ->assertOk()->assertJsonCount(0, 'items');

        \Illuminate\Support\Facades\Cache::flush();
        $this->getJson('/api/v1/landing/home')->assertOk()->assertJsonPath('items.stats.members_count', 1);
    }

    public function test_staging_host_reads_production_public_directory(): void
    {
        \Illuminate\Support\Facades\Cache::flush();
        \Illuminate\Support\Facades\Http::fake(['api-production.pcuorg.cloud/*' => \Illuminate\Support\Facades\Http::response([
            'items' => [
                ['name' => 'شركة إنتاج', 'membership_number' => '575_g', 'membership_status' => 'active', 'status_label' => 'عضوية سارية', 'city' => null, 'fields' => [['name' => 'طرق', 'grades' => ['الدرجة الثانية']]]],
            ],
            'meta' => ['last_page' => 1],
        ])]);
        $this->contractor('شركة تجريبية', '2001_g');

        $res = $this->withServerVariables(['HTTP_HOST' => 'api.pcuorg.cloud'])
            ->getJson('http://api.pcuorg.cloud/api/v1/contractors-directory')->assertOk();

        $res->assertJsonCount(1, 'items')->assertJsonPath('items.0.membership_number', '575_g')
            ->assertJsonPath('meta.registered_total', 1)
            ->assertJsonPath('items.0.fields.0.code', 20)
            ->assertJsonPath('items.0.fields.0.top_grade', 'ثانية');
    }
}
