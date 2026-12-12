<?php

namespace Tests\Feature;

use App\Models\Contractor;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * نوع جهاز التطبيق (app_platform) وبطاقة "مستخدمو التطبيق" بلوحة التحكم — راجع AppPlatform.
 */
class ContractorAppPlatformTest extends TestCase
{
    use RefreshDatabase;

    private function contractor(array $attrs = []): Contractor
    {
        // app_platform مش fillable (بيتعبّى بس من recordAppPlatform)
        $contractor = (new Contractor)->forceFill(array_merge([
            'name'              => 'شركة اختبار للمقاولات',
            'membership_number' => '905_g',
            'phone'             => '0590000001',
            'status'            => 'active',
            'is_frozen'         => false,
        ], $attrs));
        $contractor->save();

        return $contractor;
    }

    private function login(array $payload, array $headers = [])
    {
        return $this->withHeaders($headers)->postJson('/api/v1/contractor/auth/login', array_merge([
            'membership_number' => '905_g',
            'password'          => 'Test@1234',
        ], $payload));
    }

    public function test_login_device_name_sets_platform(): void
    {
        $c = $this->contractor(['password' => Hash::make('Test@1234'), 'phone_verified_at' => now()]);

        $this->login(['device_name' => 'iPhone'])->assertOk();
        $this->assertSame('ios', $c->fresh()->app_platform);

        // المقاول غيّر جواله: الإشارة الصريحة بتغيّر القيمة
        $this->login(['device_name' => 'Android'])->assertOk();
        $this->assertSame('android', $c->fresh()->app_platform);
    }

    public function test_user_agent_guess_fills_blank_but_never_overrides_explicit(): void
    {
        $c = $this->contractor(['password' => Hash::make('Test@1234'), 'phone_verified_at' => now()]);

        $this->login([], ['User-Agent' => 'Dart/3.14 (dart:io)'])->assertOk();
        $this->assertSame('ios', $c->fresh()->app_platform);

        $c->forceFill(['app_platform' => 'android'])->saveQuietly();
        $this->login([], ['User-Agent' => 'Dart/3.14 (dart:io)'])->assertOk();
        $this->assertSame('android', $c->fresh()->app_platform);
    }

    public function test_unknown_user_agent_leaves_platform_blank(): void
    {
        $c = $this->contractor(['password' => Hash::make('Test@1234'), 'phone_verified_at' => now()]);

        $this->login([], ['User-Agent' => 'Dart/9.99 (dart:io)'])->assertOk();
        $this->assertNull($c->fresh()->app_platform);
    }

    public function test_verify_otp_records_platform_from_user_agent(): void
    {
        $c = $this->contractor();

        $this->postJson('/api/v1/contractor/auth/verify-identity', ['phone' => '0590000001', 'terms_accepted' => 1]);
        $otp = (string) Cache::get('register_otp_' . $c->id)['otp'];

        $this->withHeaders(['User-Agent' => 'Dart/3.13 (dart:io)'])
            ->postJson('/api/v1/contractor/auth/verify-otp', ['phone' => '0590000001', 'otp' => $otp])
            ->assertOk();

        $this->assertSame('android', $c->fresh()->app_platform);
    }

    public function test_dashboard_app_users_counts_verified_phones_and_splits_by_platform(): void
    {
        // آيفون، أندرويد، مش معروف (بينحسب أندرويد)، تحقق بدون كلمة مرور، حساب تجربة — كلهم محسوبين
        $this->contractor(['membership_number' => '1_g', 'phone' => '0590000011', 'phone_verified_at' => now(), 'password' => 'x', 'app_platform' => 'ios']);
        $this->contractor(['membership_number' => '2_g', 'phone' => '0590000012', 'phone_verified_at' => now(), 'password' => 'x', 'app_platform' => 'android']);
        $this->contractor(['membership_number' => '3_g', 'phone' => '0590000013', 'phone_verified_at' => now(), 'password' => 'x']);
        $this->contractor(['membership_number' => '4_g', 'phone' => '0590000014', 'phone_verified_at' => now()]);
        $this->contractor(['membership_number' => 'T1', 'phone' => '0590000015', 'phone_verified_at' => now(), 'password' => 'x', 'is_test' => true, 'app_platform' => 'ios']);
        // مش محسوبين: ما تحقق من الجوال، ومحذوف
        $this->contractor(['membership_number' => '5_g', 'phone' => '0590000016']);
        $this->contractor(['membership_number' => '6_g', 'phone' => '0590000017', 'phone_verified_at' => now(), 'password' => 'x'])->delete();

        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        // رسم الإيرادات بيستخدم MONTH()/YEAR() تبع MariaDB، و SQLite بالاختبارات ما فيها هالدوال
        Cache::put('union_revenue_chart', array_fill(0, 12, 0), 300);

        $this->getJson('/api/v1/dashboard/stats')
            ->assertOk()
            ->assertJsonPath('items.stats.app_users', 5)
            ->assertJsonPath('items.stats.app_users_ios', 2)
            ->assertJsonPath('items.stats.app_users_android', 3);
    }
}
