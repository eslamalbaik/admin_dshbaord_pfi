<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'resend' => [
        'key' => env('RESEND_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'bunny' => [
        'pull_zone'         => env('BUNNY_PULL_ZONE'),
        'token_key'         => env('BUNNY_TOKEN_SECURITY_KEY'),
        'stream_library_id' => env('BUNNY_STREAM_LIBRARY_ID'),
        'stream_api_key'    => env('BUNNY_STREAM_API_KEY'),
        // Storage Zone (raw file storage + CDN delivery)
        'storage_zone'      => env('BUNNY_STORAGE_ZONE'),
        'storage_api_key'   => env('BUNNY_STORAGE_API_KEY'),
        'cdn_url'           => env('BUNNY_CDN_URL'),
    ],

    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect' => env('GOOGLE_REDIRECT_URI', env('APP_URL', 'http://localhost:8000') . '/auth/google/callback'),
    ],

    // مزود الرسائل النصية — log للتجربة، hotsms للإرسال الفعلي عبر hotsms.ps
    'sms' => [
        'driver' => env('SMS_DRIVER', 'log'),

        // رمز OTP ثابت للتجربة (مثلاً 123456 على الستيجنج) — يُتجاهَل دائماً في production
        'fixed_otp' => env('OTP_FIXED_CODE'),

        'hotsms' => [
            'api_token' => env('HOTSMS_API_TOKEN'),
            'sender'    => env('HOTSMS_SENDER', 'PCU'),
            // v1 = sendbulksms.php?api_token=... (حساب الاتحاد)، v2 = REST + Bearer
            'api'       => env('HOTSMS_API', 'v1'),
            // قيمة type بواجهة v1: 0 = GSM (إنجليزي فقط)، 1 = Unicode، 2 = UTF-8 متعدد اللغات (للعربي)
            'type'      => env('HOTSMS_TYPE', '2'),
            // حساب HotSMS الدولي — الحساب الأساسي بيرفض غير فلسطين (5000). فاضي = كل الأرقام من الأساسي
            'intl_api_token' => env('HOTSMS_INTL_API_TOKEN'),
            'intl_sender'    => env('HOTSMS_INTL_SENDER'),
        ],
    ],

    // المساعد الافتراضي بالموقع العام (Google Gemini، طبقة مجانية للتجربة). بدون مفتاح بيشتغل المساعد بالأسئلة الشائعة فقط.
    // المفتاح بيننحط بـ.env على الخادم فقط ولا بينحط أبداً بالواجهة.
    'gemini' => [
        'key'   => env('GEMINI_API_KEY'),
        // أسماء النماذج بتتغير: بنجرّب الأساسي ثم البدائل لو كان مشغولاً (503) أو مسحوباً (404). القائمة الحالية: GET /v1beta/models
        'model'     => env('GEMINI_MODEL', 'gemini-flash-lite-latest'),
        'fallbacks' => array_filter(explode(',', (string) env('GEMINI_FALLBACK_MODELS', 'gemini-3.1-flash-lite,gemini-3.8-flash'))),
    ],

    // Firebase Cloud Messaging — log للتجربة إلى أن يُرفَع ملف اعتماد Service Account
    'firebase' => [
        'credentials' => env('FIREBASE_CREDENTIALS'),
    ],

    // Cloudflare Turnstile (حماية البوتات). المفتاح السري فاضي = معطّل. strict = حتى الطلبات بدون Origin (تطبيق الجوال) لازم تحمل توكن
    'turnstile' => [
        'secret' => env('TURNSTILE_SECRET_KEY'),
        'strict' => (bool) env('TURNSTILE_STRICT', false),
    ],

    // تحويل شهادات DOCX إلى PDF — على لينكس soffice غالباً بالـ PATH، وعلى ويندوز
    // بالمسار الافتراضي لتثبيت LibreOffice
    'libreoffice' => [
        'binary' => env('LIBREOFFICE_BINARY', PHP_OS_FAMILY === 'Windows'
            ? 'C:\Program Files\LibreOffice\program\soffice.exe'
            : 'soffice'),
    ],

];
