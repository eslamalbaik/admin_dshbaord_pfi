// روابط تطبيق المقاول على المتجرين — نفس الروابط الموجودة بقسم "حمّل التطبيق" بالصفحة الرئيسية
export const APP_STORE_URL = 'https://apps.apple.com/us/app/%D8%A7%D8%AA%D8%AD%D8%A7%D8%AF-%D8%A7%D9%84%D9%85%D9%82%D8%A7%D9%88%D9%84%D9%8A%D9%86/id6834750414'
export const PLAY_STORE_URL = 'https://play.google.com/store/apps/details?id=com.pcuorg.pcu_app'

export type DevicePlatform = 'android' | 'ios' | 'desktop'

export function detectPlatform(): DevicePlatform {
  if (typeof navigator === 'undefined') return 'desktop'
  const ua = navigator.userAgent

  if (/android/i.test(ua)) return 'android'
  if (/iPhone|iPad|iPod/i.test(ua)) return 'ios'
  // آيباد بنظام iPadOS 13+ بيعرّف نفسه "Macintosh" بالـuser agent؛ الفرق عن الماك الحقيقي: شاشة لمس
  if (/Macintosh/i.test(ua) && navigator.maxTouchPoints > 1) return 'ios'

  return 'desktop'
}

// رابط المتجر المناسب لجهاز الزائر، أو null على الكمبيوتر (هناك بنكمل لصفحة الدخول بالويب)
export function storeUrlForDevice(): string | null {
  const platform = detectPlatform()
  if (platform === 'android') return PLAY_STORE_URL
  if (platform === 'ios') return APP_STORE_URL

  return null
}
