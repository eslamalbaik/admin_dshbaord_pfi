import type { RouteRecordRaw } from 'vue-router/auto'

// 👉 Redirects
export const redirects: RouteRecordRaw[] = [
  {
    // الصفحة الرئيسية صارت على الجذر (pages/landing/index.vue → path: '/')؛ الروابط القديمة لـ /landing بتتحوّل لهون.
    // لوحة التحكم يدخلها الأدمن من /admin/login أو /dashboards مباشرة.
    path: '/landing',
    name: 'home',
    redirect: '/',
  },
]

// 👉 Additional routes (non file-based)
export const routes: RouteRecordRaw[] = []
