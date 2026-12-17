import 'vue-router'
declare module 'vue-router' {
  interface RouteMeta {
    action?: string
    subject?: string
    layoutWrapperClasses?: string
    navActiveLink?: RouteLocationRaw
    layout?: 'blank' | 'default'
    unauthenticatedOnly?: boolean
    public?: boolean
  }
}

declare global {
  // معرّف البناء الحالي — يحقنه vite.config.ts
  const __APP_BUILD_ID__: string
  // رابط الموقع العام وقيمة robots للبيئة الحالية — يحقنهم pcu-seo-meta بـ vite.config.ts
  const __SEO_SITE_URL__: string
  const __SEO_ROBOTS__: string
}
