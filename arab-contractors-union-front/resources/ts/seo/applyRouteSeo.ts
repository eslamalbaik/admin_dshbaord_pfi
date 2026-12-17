import { SITE_NAME, SITE_OG_IMAGE, fullTitle, resolveLandingSeo } from './sitePages'

// تحديث الـ meta وقت التنقل داخل التطبيق (جوجل بيشغّل JS وبيقرأها). معاينة الروابط بتعتمد على
// ملفات dist/landing/*.html اللي بيولّدها البناء، مش على هاد الملف.

function setMeta(attr: 'name' | 'property', key: string, content: string) {
  let el = document.head.querySelector<HTMLMetaElement>(`meta[${attr}="${key}"]`)
  if (!el) {
    el = document.createElement('meta')
    el.setAttribute(attr, key)
    document.head.appendChild(el)
  }
  el.content = content
}

function setCanonical(href: string | null) {
  let el = document.head.querySelector<HTMLLinkElement>('link[rel="canonical"]')
  if (!href) {
    el?.remove()

    return
  }
  if (!el) {
    el = document.createElement('link')
    el.rel = 'canonical'
    document.head.appendChild(el)
  }
  el.href = href
}

/** بيرجّع عنوان التبويب لصفحات الموقع العام، و null لباقي الصفحات (لوحة التحكم) */
export function applyRouteSeo(path: string): string | null {
  const page = resolveLandingSeo(path)

  if (!page) {
    // لوحة التحكم وصفحات الدخول ما بدنا ياها بنتائج البحث
    setMeta('name', 'robots', 'noindex, nofollow')
    setCanonical(null)

    return null
  }

  const title = fullTitle(page)
  const url = `${__SEO_SITE_URL__}${path === '/' ? '/' : path.replace(/\/+$/, '')}`

  setMeta('name', 'robots', __SEO_ROBOTS__)
  setMeta('name', 'description', page.description)
  setMeta('property', 'og:title', title)
  setMeta('property', 'og:description', page.description)
  setMeta('property', 'og:url', url)
  setMeta('property', 'og:type', 'website')
  setMeta('property', 'og:image', `${__SEO_SITE_URL__}${SITE_OG_IMAGE}`)
  setMeta('name', 'twitter:image', `${__SEO_SITE_URL__}${SITE_OG_IMAGE}`)
  setMeta('name', 'twitter:title', title)
  setMeta('name', 'twitter:description', page.description)
  setCanonical(url)

  return title
}

/** صفحة خبر واحد بعد ما توصل بياناته: عنوان ووصف وصورة الخبر نفسه. بيرجّع عنوان التبويب */
export function applyArticleSeo(path: string, headline: string, excerpt: string | null, image: string | null): string {
  const title = `${headline} | ${SITE_NAME}`
  const description = (excerpt || headline).slice(0, 200)

  setMeta('name', 'description', description)
  setMeta('property', 'og:type', 'article')
  setMeta('property', 'og:title', title)
  setMeta('property', 'og:description', description)
  setMeta('property', 'og:url', `${__SEO_SITE_URL__}${path.replace(/\/+$/, '')}`)
  setMeta('name', 'twitter:title', title)
  setMeta('name', 'twitter:description', description)
  if (image) {
    setMeta('property', 'og:image', image)
    setMeta('name', 'twitter:image', image)
  }
  setCanonical(`${__SEO_SITE_URL__}${path.replace(/\/+$/, '')}`)

  return title
}
