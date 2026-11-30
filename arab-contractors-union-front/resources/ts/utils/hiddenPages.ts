// صفحات الموقع العام المخفية على بيئة معيّنة: VITE_HIDDEN_PAGES=training-center,condolences,congratulations
// (أسماء صفحات /landing/* مفصولة بفواصل). فاضي = كل الصفحات ظاهرة.
// القيمة بتنحط بـ .env.production على السيرفر نفسه (الإنتاج بس)، والـ rsync ما بيلمسه، فالمزامنة من staging ما بترجّع الصفحات.
const HIDDEN = new Set(
  String(import.meta.env.VITE_HIDDEN_PAGES ?? '')
    .split(',')
    .map(s => s.trim().replace(/^\/+|\/+$/g, ''))
    .filter(Boolean)
    .map(slug => `/landing/${slug}`),
)

export function isPageHidden(path: string): boolean {
  return HIDDEN.size > 0 && HIDDEN.has(path.replace(/\/+$/, ''))
}
