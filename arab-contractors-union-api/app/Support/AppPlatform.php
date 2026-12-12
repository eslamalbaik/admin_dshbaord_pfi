<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * نوع جهاز المقاول على تطبيق الموبايل: 'android' (Google Play) أو 'ios' (App Store).
 *
 * التطبيق ما بيبعت حقل صريح لنوع الجهاز بكل الطلبات — login بس بيبعت device_name (Android / iPhone).
 * باقي الطلبات (التحقق من الجوال، ضبط كلمة المرور) بنعرفها من User-Agent: التطبيقين مبنيين بنسختين
 * مختلفتين من Flutter، فأندرويد بيبعت "Dart/3.13 (dart:io)" وآيفون "Dart/3.14 (dart:io)".
 * تأكدنا من هالربط 2026-12-12 على 12 عملية دخول نوع جهازها معروف. لما ينبنى أي تطبيق بنسخة Flutter
 * جديدة لازم تنضاف نسخة Dart تبعته لـ DART_VERSIONS، وإلا detectFromUserAgent بيرجّع null (ما بيغلط).
 */
class AppPlatform
{
    public const ANDROID = 'android';
    public const IOS = 'ios';

    private const DART_VERSIONS = [
        '3.13' => self::ANDROID,
        '3.14' => self::IOS,
    ];

    /**
     * الإشارة الصريحة (حقل platform أو device_name) بتغلب على User-Agent.
     *
     * @return array{0: ?string, 1: bool} [النوع، هل الإشارة صريحة]
     */
    public static function detect(Request $request): array
    {
        foreach ([$request->input('platform'), $request->header('X-App-Platform'), $request->input('device_name')] as $hint) {
            if ($platform = self::fromHint($hint)) {
                return [$platform, true];
            }
        }

        return [self::detectFromUserAgent((string) $request->userAgent()), false];
    }

    private static function fromHint(mixed $hint): ?string
    {
        if (! is_string($hint) || $hint === '') {
            return null;
        }

        $hint = strtolower($hint);

        return match (true) {
            str_contains($hint, 'android')                                                          => self::ANDROID,
            str_contains($hint, 'iphone'), str_contains($hint, 'ipad'), str_contains($hint, 'ios') => self::IOS,
            default                                                                                 => null,
        };
    }

    private static function detectFromUserAgent(string $userAgent): ?string
    {
        if (! preg_match('#^Dart/(\d+\.\d+)#', $userAgent, $m)) {
            return null;
        }

        return self::DART_VERSIONS[$m[1]] ?? null;
    }
}
