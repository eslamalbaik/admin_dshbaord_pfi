<?php

namespace Tests\Feature;

use App\Models\Contractor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * التصنيف العام (contractors.classification) = رمز أعلى درجة بين التخصصات، يُشتق عند الحفظ.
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
        // نفس مثال الشاشة: طرق رابعة، ابنية ثانية، مياه خامسة → ثانية
        $contractor = $this->contractor([
            ['field_lk_type' => 20, 'specialization_lk_type' => 20, 'classification' => 'رابعة'],
            ['field_lk_type' => 30, 'specialization_lk_type' => 60, 'classification' => 'ثانية'],
            ['field_lk_type' => 40, 'specialization_lk_type' => 80, 'classification' => 'خامسة'],
        ], 'خامسة')->fresh();

        $this->assertSame('ثانية', $contractor->classification);
        $this->assertSame('الدرجة الثانية', $contractor->classification_label);
    }

    public function test_first_grade_keeps_its_sub_grade(): void
    {
        $this->assertSame('اولى ب', $this->contractor([
            ['field_lk_type' => 30, 'specialization_lk_type' => 60, 'classification' => 'ثالثة'],
            ['field_lk_type' => 20, 'specialization_lk_type' => 20, 'classification' => 'اولى ب'],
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

        $this->assertSame('خامسة', $contractor->fresh()->classification);
    }

    public function test_manual_value_is_kept_when_it_cannot_be_derived(): void
    {
        $this->assertSame('ثالثة', $this->contractor([], 'ثالثة')->fresh()->classification);

        // درجة غير معروفة بجدول الدرجات: لا تخمين
        $this->assertSame('رابعة', $this->contractor([
            ['field_lk_type' => 20, 'specialization_lk_type' => 20, 'classification' => 'غير معروفة'],
        ], 'رابعة')->fresh()->classification);
    }

    public function test_legacy_letter_still_has_a_label(): void
    {
        $contractor = $this->contractor([], 'ب')->fresh();

        $this->assertSame('درجة ثانية', $contractor->classification_label);
    }

    public function test_sync_command_is_dry_run_unless_fix(): void
    {
        $contractor = $this->contractor([
            ['field_lk_type' => 20, 'specialization_lk_type' => 20, 'classification' => 'ثالثة'],
        ]);
        // سجل قديم بتصنيف لا يطابق تخصصاته (كما تركه الاستيراد، أو حرف قديم) — يُكتب مباشرة لتجاوز الاشتقاق
        DB::table('contractors')->where('id', $contractor->id)->update(['classification' => 'ب']);

        $this->artisan('contractor:sync-overall-classification')->assertSuccessful();
        $this->assertSame('ب', $contractor->fresh()->classification);

        $this->artisan('contractor:sync-overall-classification', ['--fix' => true])->assertSuccessful();
        $this->assertSame('ثالثة', $contractor->fresh()->classification);
    }
}
