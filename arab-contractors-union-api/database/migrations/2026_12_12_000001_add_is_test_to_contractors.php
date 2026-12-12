<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * حساب تجريبي: مقاول للاختبار ما بيظهر بدليل "أعضاء الاتحاد" العام ولا ببحثه ولا بعدّاد الأعضاء
 * بالصفحة الرئيسية، ورقم عضويته برا تسلسل المقاولين (T1، T2...). بيحل محل قائمة الأرقام الثابتة
 * بالكود (HIDDEN_FROM_DIRECTORY = ['936_g']): الحساب هاد بيتعلّم تجريبي وبياخد رقم T التالي.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contractors', function (Blueprint $table) {
            $table->boolean('is_test')->default(false)->after('is_frozen')->index();
        });

        if (DB::table('contractors')->where('membership_number', '936_g')->exists()) {
            DB::table('contractors')->where('membership_number', '936_g')->update([
                'is_test'           => true,
                'membership_number' => \App\Models\Contractor::nextTestMembershipNumber(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('contractors', function (Blueprint $table) {
            $table->dropColumn('is_test');
        });
    }
};
