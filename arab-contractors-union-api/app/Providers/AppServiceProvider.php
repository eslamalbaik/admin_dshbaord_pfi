<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // مرسل SMS قابل للتوصيل — يبدأ بوضع log ويُستبدل بمزود فعلي عبر SMS_DRIVER
        $this->app->bind(
            \App\Services\Sms\SmsSenderInterface::class,
            fn () => match (config('services.sms.driver', 'log')) {
                'hotsms' => new \App\Services\Sms\HotSmsSender(
                    config('services.sms.hotsms.api_token'),
                    config('services.sms.hotsms.sender'),
                    config('services.sms.hotsms.api', 'v1'),
                    (string) config('services.sms.hotsms.type', '2'),
                    config('services.sms.hotsms.intl_api_token'),
                    config('services.sms.hotsms.intl_sender'),
                ),
                default => new \App\Services\Sms\LogSmsSender(),
            },
        );

        // مرسل Push (FCM) — log إلى أن يُعرَّف ملف اعتماد Firebase عبر FIREBASE_CREDENTIALS
        $this->app->bind(
            \App\Services\Push\PushSenderInterface::class,
            function () {
                $credentials = config('services.firebase.credentials');

                if (! $credentials || ! file_exists($credentials)) {
                    return new \App\Services\Push\LogPushSender();
                }

                $messaging = (new \Kreait\Firebase\Factory())
                    ->withServiceAccount($credentials)
                    ->createMessaging();

                return new \App\Services\Push\FirebasePushSender($messaging);
            },
        );
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        \Illuminate\Support\Facades\RateLimiter::for('analytics', function (\Illuminate\Http\Request $request) {
            return \Illuminate\Cache\RateLimiting\Limit::perMinute(60)->by($request->user()?->id ?: $request->ip());
        });

        \Illuminate\Support\Facades\RateLimiter::for('api', function (\Illuminate\Http\Request $request) {
            return \Illuminate\Cache\RateLimiting\Limit::perMinute(60)->by($request->user()?->id ?: $request->ip());
        });

        \Illuminate\Support\Facades\RateLimiter::for('auth', function (\Illuminate\Http\Request $request) {
            return \Illuminate\Cache\RateLimiting\Limit::perMinute(5)->by($request->ip()); // 5 requests per minute for auth endpoints
        });

        \App\Models\User::observe(\App\Observers\UserObserver::class);

        // سجل تغييرات حقول المقاول (قبل/بعد/مين) من أي مصدر — صفحة «سجل التغييرات»
        \App\Models\Contractor::observe(\App\Observers\ContractorFieldHistoryObserver::class);

        // جبر كسور رصيد المقاول لدينار صحيح بعد كل حركة مالية تمسّ الرصيد
        foreach ([\App\Models\ContractorDue::class, \App\Models\ContractorCredit::class, \App\Models\Payment::class, \App\Models\Penalty::class] as $model) {
            $model::observe(\App\Observers\BalanceRoundingObserver::class);
        }

        // حالة المقاول وعضوية السنة بتمشي ورا الحالة المعروضة بالأرصدة بعد كل حركة مالية
        foreach ([\App\Models\ContractorDue::class, \App\Models\ContractorCredit::class, \App\Models\Payment::class] as $model) {
            $model::observe(\App\Observers\MembershipBalanceObserver::class);
        }

        // Register event listeners for app notifications
        \Illuminate\Support\Facades\Event::listen(
            \App\Events\AnnouncementPublished::class,
            \App\Listeners\SendAnnouncementNotifications::class,
        );
    }
}
