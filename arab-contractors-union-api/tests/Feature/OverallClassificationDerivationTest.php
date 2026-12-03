<?php

namespace Tests\Feature;

use App\Models\Contractor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * التصنيف العام (contractors.classification) = أعلى درجة بين التخصصات، يُشتق عند الحفظ.
 */
class OverallClassificationDerivationTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 930;

    private function contractor(array $specialties, ?string $classification = null): Contractor
    {
        return Contractor::create([
            'name'              => 'شركة اختبار',
            'membership_number' => ($this->seq++) . '_g',
            'status'            => 'active',
            'is_frozen'         => false,
            'classification'    => $classification,
            'specialties'       => $specialties,
        ]);
    }

    public function test_classification_is_the_highest_grade_across_fields(): void
    {
        // نفس مثال الشاشة: طرق رابعة، ابنية ثانية، مياه خامسة → درجة ثانية
        $contractor = $this->contractor([
            ['field_lk_type' => 20, 'specialization_lk_type' => 20, 'classification' => 'رابعة'],
            ['field_lk_type' => 30, 'specialization_lk_type' => 60, 'classification' => 'ثانية'],
            ['field_lk_type' => 40, 'specialization_lk_type' => 80, 'classification' => 'خامسة'],
        ], 'هـ');

        $this->assertSame('ب', $contractor->fresh()->classification);
    }

    public function test_both_first_grades_map_to_first(): void
    {
        $this->assertSame('أ', $this->contractor([
            ['field_lk_type' => 30, 'specialization_lk_type' => 60, 'classification' => 'اولى ب'],
        ])->fresh()->classification);
    }

    public function test_changing_specialties_recomputes_classification(): void
    {
        $contractor = $this->contractor([
            ['field_lk_type' => 20, 'specialization_lk_type' => 20, 'classification' => 'ثانية'],
        ]);

        $contractor->update(['specialties' => [
            ['field_lk_type' => 20, 'specialization_lk_type' => 20, 'classification' => 'خامسة'],
        ]]);

        $this->assertSame('هـ', $contractor->fresh()->classification);
    }

    public function test_manual_value_is_kept_when_it_cannot_be_derived(): void
    {
        $this->assertSame('ج', $this->contractor([], 'ج')->fresh()->classification);

        // درجة غير معروفة بجدول الدرجات: لا تخمين
        $this->assertSame('د', $this->contractor([
            ['field_lk_type' => 20, 'specialization_lk_type' => 20, 'classification' => 'غير معروفة'],
        ], 'د')->fresh()->classification);
    }

    public function test_sync_command_is_dry_run_unless_fix(): void
    {
        $contractor = $this->contractor([
            ['field_lk_type' => 20, 'specialization_lk_type' => 20, 'classification' => 'ثالثة'],
        ]);
        // سجل قديم بتصنيف لا يطابق تخصصاته (كما تركه الاستيراد) — يُكتب مباشرة لتجاوز الاشتقاق
        DB::table('contractors')->where('id', $contractor->id)->update(['classification' => 'اولى أ']);

        $this->artisan('contractor:sync-overall-classification')->assertSuccessful();
        $this->assertSame('اولى أ', $contractor->fresh()->classification);

        $this->artisan('contractor:sync-overall-classification', ['--fix' => true])->assertSuccessful();
        $this->assertSame('ج', $contractor->fresh()->classification);
    }

    public function test_catalog_exposes_grade_to_overall_map(): void
    {
        $this->getJson('/api/v1/app/specialties-catalog')
            ->assertOk()
            ->assertJsonPath('items.overall_by_grade.اولى أ', 'أ')
            ->assertJsonPath('items.overall_by_grade.ثانية', 'ب')
            ->assertJsonPath('items.overall_by_grade.خامسة', 'هـ');
    }
}
