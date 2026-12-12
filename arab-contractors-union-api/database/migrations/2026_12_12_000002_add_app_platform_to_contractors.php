<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * نوع جهاز المقاول على تطبيق الموبايل ('android' / 'ios') — لبطاقة "مستخدمو التطبيق" بلوحة التحكم.
 * بيتعبّى من AppPlatform::detect عند التحقق من الجوال وضبط/استعادة كلمة المرور والدخول.
 *
 * التعبئة الأولية من اسم جلسة الدخول الحالية: login بيسمّي التوكن بـ device_name اللي بيبعته
 * التطبيق (Android / iPhone)، أما جلسات التسجيل فاسمها 'mobile' وما فيها نوع جهاز.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contractors', function (Blueprint $table) {
            $table->string('app_platform', 10)->nullable()->after('fcm_token');
        });

        foreach (['Android' => 'android', 'iPhone' => 'ios'] as $tokenName => $platform) {
            $ids = DB::table('personal_access_tokens')
                ->where('tokenable_type', (new \App\Models\Contractor)->getMorphClass())
                ->where('name', $tokenName)
                ->pluck('tokenable_id');

            DB::table('contractors')->whereIn('id', $ids)->update(['app_platform' => $platform]);
        }
    }

    public function down(): void
    {
        Schema::table('contractors', function (Blueprint $table) {
            $table->dropColumn('app_platform');
        });
    }
};
