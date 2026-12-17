// SEO + GEO وقت البناء (Vite plugin) — بيستخدمه vite.config.ts.
//
// الموقع SPA: زواحف معاينة الروابط ومحركات الذكاء الاصطناعي (GPTBot، ClaudeBot، PerplexityBot...) ما بتشغّل JS،
// فبتشوف index.html فاضي. هالـ plugin بيولّد بعد البناء:
//   dist/landing.html و dist/landing/<page>.html  → نفس التطبيق + meta + JSON-LD + نصّ الصفحة بـ HTML دلالي
//   dist/landing/news/<slug>.html                 → لكل خبر (من الـ API وقت البناء؛ إذا فشل الطلب منكمّل بدونها)
//   dist/sitemap.xml و dist/llms.txt و dist/robots.txt
// nginx بيخدم dist/landing/*.html بـ try_files $uri.html، والجذر / بـ dist/landing.html (انظر CLAUDE.md → "SEO / GEO pages").
// المحتوى نفسه بـ resources/ts/seo/sitePages.ts و resources/ts/utils/publicFaqs.ts.

import { existsSync, mkdirSync, readFileSync, writeFileSync } from 'node:fs'
import { dirname, resolve } from 'node:path'
import { loadEnv } from 'vite'
import type { Plugin } from 'vite'
import { HOME_SEO, LANDING_SEO, ORG, landingPath, ORG_SUMMARY, ORG_SUMMARY_EN, SITE_AUTHOR, SITE_NAME, SITE_NAME_EN, SITE_OG_IMAGE, fullTitle } from './resources/ts/seo/sitePages'
import type { SeoPage } from './resources/ts/seo/sitePages'
import { PUBLIC_FAQS } from './resources/ts/utils/publicFaqs'

const SEO_MARKER = '<!-- pcu:seo -->'
const PRERENDER_MARKER = '<!-- pcu:prerender -->'

// زواحف البحث والمساعدات الذكية اللي بنسمحلها صراحةً بالموقع العام
const AI_BOTS = [
  'GPTBot', 'OAI-SearchBot', 'ChatGPT-User',
  'Google-Extended',
  'PerplexityBot', 'Perplexity-User',
  'ClaudeBot', 'Claude-SearchBot', 'Claude-User',
  'Applebot-Extended',
]

interface SeoEnv {
  siteUrl: string
  robots: string
  isProduction: boolean
  apiBase: string
}

interface NewsItem {
  id: number
  title: string
  slug: string
  excerpt: string | null
  image: string | null
  published_at: string | null
  updated_at?: string | null
  body?: string | null
}

// الإنتاج يُعرف من VITE_API_BASE_URL (api-production) لأن .env.production على السيرفر ما فيه متغير للموقع؛
// VITE_SITE_URL / VITE_ROBOTS بتتجاوز الاستنتاج إن لزم. staging والمحلي: noindex دايماً.
export function resolveSeoEnv(env: Record<string, string>): SeoEnv {
  const apiBase = (env.VITE_API_BASE_URL ?? '').replace(/\/$/, '')
  const isProduction = /api-production\./.test(apiBase)
  const siteUrl = (env.VITE_SITE_URL || (isProduction ? 'https://pcu.org.ps' : 'https://staging.pcuorg.cloud')).replace(/\/$/, '')
  const robots = env.VITE_ROBOTS || (isProduction ? 'index, follow, max-image-preview:large, max-snippet:-1' : 'noindex, nofollow')

  return { siteUrl, robots, isProduction, apiBase }
}

// ─── helpers ────────────────────────────────────────────────────────────────

const esc = (s: string) => s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;')

// علامات اتجاه النص (U+2066..2069) مفيدة بالواجهة بس بتوسّخ JSON-LD والنص الخام
const clean = (s: string) => s.replace(/[\u2066-\u2069]/g, '').trim()

const jsonLdScript = (data: unknown) =>
  `<script type="application/ld+json">${JSON.stringify(data).replace(/</g, '\\u003c')}</script>`

function htmlToParagraphs(html: string): string[] {
  return html
    .replace(/<(script|style)[\s\S]*?<\/\1>/gi, '')
    .replace(/<br\s*\/?>/gi, '\n')
    .split(/<\/(?:p|div|li|h[1-6]|blockquote)>|\n/i)
    .map(part => part
      .replace(/<[^>]*>/g, '')
      .replace(/&nbsp;/g, ' ')
      .replace(/&quot;/g, '"')
      .replace(/&#0?39;/g, '\'')
      .replace(/&lt;/g, '<')
      .replace(/&gt;/g, '>')
      .replace(/&amp;/g, '&')
      .replace(/\s+/g, ' ')
      .trim())
    .filter(Boolean)
}

const truncate = (s: string, n: number) => (s.length <= n ? s : `${s.slice(0, n - 1).replace(/\s+\S*$/, '')}…`)

const pageUrl = (env: SeoEnv, slug: string) => `${env.siteUrl}${landingPath(slug)}`

// ─── JSON-LD ────────────────────────────────────────────────────────────────

function orgNodes(env: SeoEnv) {
  return [
    {
      '@type': 'Organization',
      '@id': `${env.siteUrl}/#organization`,
      'name': SITE_NAME,
      'alternateName': [SITE_NAME_EN, 'PCU'],
      'url': `${env.siteUrl}/`,
      'logo': { '@type': 'ImageObject', 'url': `${env.siteUrl}/logo.png?v=2` },
      'image': `${env.siteUrl}${SITE_OG_IMAGE}`,
      'description': ORG_SUMMARY,
      'foundingDate': ORG.foundingDate,
      'email': ORG.email,
      'telephone': ORG.telephone,
      'address': {
        '@type': 'PostalAddress',
        'streetAddress': ORG.street,
        'addressLocality': ORG.city,
        'addressCountry': ORG.country,
      },
      'areaServed': { '@type': 'Country', 'name': 'Palestine' },
      'knowsAbout': ['مقاولات', 'تصنيف المقاولين', 'قطاع الإنشاءات', 'العطاءات والمناقصات', 'إعادة الإعمار'],
      'contactPoint': {
        '@type': 'ContactPoint',
        'contactType': 'customer service',
        'telephone': ORG.telephone,
        'email': ORG.email,
        'availableLanguage': ['ar'],
      },
      'sameAs': ORG.sameAs,
    },
    {
      '@type': 'WebSite',
      '@id': `${env.siteUrl}/#website`,
      'name': SITE_NAME,
      'alternateName': SITE_NAME_EN,
      'url': `${env.siteUrl}/`,
      'inLanguage': 'ar',
      'publisher': { '@id': `${env.siteUrl}/#organization` },
    },
  ]
}

function webPageNodes(env: SeoEnv, page: SeoPage, url: string, crumbs: { name: string; url: string }[]) {
  return [
    {
      '@type': 'WebPage',
      '@id': `${url}#webpage`,
      'url': url,
      'name': fullTitle(page),
      'description': page.description,
      'inLanguage': 'ar',
      'isPartOf': { '@id': `${env.siteUrl}/#website` },
      'about': { '@id': `${env.siteUrl}/#organization` },
      'breadcrumb': { '@id': `${url}#breadcrumb` },
    },
    {
      '@type': 'BreadcrumbList',
      '@id': `${url}#breadcrumb`,
      'itemListElement': crumbs.map((c, i) => ({ '@type': 'ListItem', 'position': i + 1, 'name': c.name, 'item': c.url })),
    },
  ]
}

// ─── head + body ────────────────────────────────────────────────────────────

interface HeadOpts {
  url?: string
  ogType?: 'website' | 'article'
  image?: string
  publishedTime?: string
  jsonLd: unknown[]
}

function headTags(env: SeoEnv, page: SeoPage, opts: HeadOpts): string {
  const title = esc(fullTitle(page))
  const description = esc(page.description)
  const image = esc(opts.image || `${env.siteUrl}${SITE_OG_IMAGE}`)
  const isDefaultImage = !opts.image

  return [
    `<title>${title}</title>`,
    `<meta name="description" content="${description}" />`,
    `<meta name="robots" content="${env.robots}" />`,
    `<meta name="author" content="${SITE_AUTHOR}" />`,
    `<meta name="designer" content="${SITE_AUTHOR}" />`,
    opts.url ? `<link rel="canonical" href="${esc(opts.url)}" />` : '',
    `<link rel="alternate" type="text/plain" title="llms.txt" href="${env.siteUrl}/llms.txt" />`,
    `<meta property="og:type" content="${opts.ogType ?? 'website'}" />`,
    `<meta property="og:site_name" content="${SITE_NAME}" />`,
    `<meta property="og:locale" content="ar_AR" />`,
    `<meta property="og:title" content="${title}" />`,
    `<meta property="og:description" content="${description}" />`,
    opts.url ? `<meta property="og:url" content="${esc(opts.url)}" />` : '',
    `<meta property="og:image" content="${image}" />`,
    isDefaultImage ? `<meta property="og:image:width" content="1200" />` : '',
    isDefaultImage ? `<meta property="og:image:height" content="630" />` : '',
    `<meta property="og:image:alt" content="${title}" />`,
    opts.publishedTime ? `<meta property="article:published_time" content="${esc(opts.publishedTime)}" />` : '',
    `<meta name="twitter:card" content="summary_large_image" />`,
    `<meta name="twitter:title" content="${title}" />`,
    `<meta name="twitter:description" content="${description}" />`,
    `<meta name="twitter:image" content="${image}" />`,
    jsonLdScript({ '@context': 'https://schema.org', '@graph': opts.jsonLd }),
  ].filter(Boolean).join('\n    ')
}

// النصّ اللي بتقرأه الزواحف: header/nav/main/article/section/footer. مخفي بصرياً (.pcu-prerender بـ index.html)
// وبيختفي كلياً لما Vue يركب على #app، فالمستخدم ما بيشوفه أبداً.
function prerenderBody(env: SeoEnv, visible: [string, SeoPage][], heading: string, intro: string, inner: string): string {
  const nav = visible
    .map(([slug, p]) => `<li><a href="${landingPath(slug)}">${esc(slug ? p.title : 'الرئيسية')}</a></li>`)
    .join('')

  return `<div class="pcu-prerender">
        <header><p><a href="/">${SITE_NAME} — ${SITE_NAME_EN}</a></p><nav aria-label="أقسام الموقع"><ul>${nav}</ul></nav></header>
        <main>
          <article>
            <header><h1>${esc(heading)}</h1><p>${esc(intro)}</p></header>
            ${inner}
          </article>
        </main>
        <footer><address>${esc(SITE_NAME)} — ${esc(ORG.city)}، ${esc(ORG.street)} — <a href="tel:${ORG.telephone}">${ORG.telephoneDisplay}</a> — <a href="mailto:${ORG.email}">${ORG.email}</a></address></footer>
      </div>`
}

const sectionsHtml = (page: SeoPage) =>
  (page.sections ?? []).map(s => `<section><h2>${esc(s.heading)}</h2><p>${esc(s.text)}</p></section>`).join('\n            ')

// ─── data from the API ──────────────────────────────────────────────────────

async function fetchJson(url: string): Promise<any> {
  const res = await fetch(url, { headers: { Accept: 'application/json' }, signal: AbortSignal.timeout(15000) })
  if (!res.ok)
    throw new Error(`${res.status} ${url}`)

  return res.json()
}

async function fetchNews(apiBase: string): Promise<NewsItem[]> {
  if (!/^https?:\/\//.test(apiBase))
    return []
  const items: NewsItem[] = []
  for (let page = 1, last = 1; page <= last && page <= 20; page++) {
    const j = await fetchJson(`${apiBase}/api/v1/news?per_page=100&page=${page}`)
    items.push(...(j.items ?? []))
    last = j.meta?.last_page ?? 1
  }
  // نص الخبر الكامل (للزواحف) — الطلبات بالتوازي، والخبر اللي يفشل بنكتفي بملخصه
  await Promise.all(items.map(async item => {
    try {
      const j = await fetchJson(`${apiBase}/api/v1/news/${item.id}`)
      item.body = j.items?.body ?? null
      item.updated_at = j.items?.updated_at ?? null
    }
    catch { /* بنكمّل بالـ excerpt */ }
  }))

  return items.filter(n => /^[\w-]+$/.test(n.slug ?? ''))
}

// ─── text files ─────────────────────────────────────────────────────────────

function robotsTxt(env: SeoEnv): string {
  if (!env.isProduction)
    return '# staging / محلي — ممنوع الفهرسة\nUser-agent: *\nDisallow: /\n'

  return [
    '# الموقع العام (/ و /landing) مفتوح لمحركات البحث ومحركات الذكاء الاصطناعي؛ لوحة التحكم وبوابة المقاول لا.',
    '# الملفات الثابتة (assets, images...) مسموحة عشان جوجل يقدر يرسم الصفحات.',
    ...AI_BOTS.map(bot => `User-agent: ${bot}`),
    'User-agent: *',
    'Allow: /$',
    'Allow: /landing',
    'Allow: /llms.txt',
    'Allow: /sitemap.xml',
    'Allow: /assets/',
    'Allow: /images/',
    'Allow: /videos/',
    'Allow: /favicon',
    'Allow: /*.css$',
    'Allow: /*.png$',
    'Allow: /*.jpg$',
    'Allow: /*.ico$',
    'Allow: /*.ttf$',
    'Disallow: /',
    '',
    `Sitemap: ${env.siteUrl}/sitemap.xml`,
    '',
  ].join('\n')
}

function sitemapXml(env: SeoEnv, visible: [string, SeoPage][], news: NewsItem[]): string {
  const day = (d?: string | null) => (d ? d.slice(0, 10) : null)
  const newest = news.map(n => day(n.published_at)).filter(Boolean).sort().pop()
  const urls = [
    ...visible.map(([slug]) => ({ loc: pageUrl(env, slug), lastmod: slug === 'news' ? newest : null, priority: slug ? '0.8' : '1.0' })),
    ...news.map(n => ({ loc: pageUrl(env, `news/${n.slug}`), lastmod: day(n.updated_at ?? n.published_at), priority: '0.6' })),
  ]

  return `<?xml version="1.0" encoding="UTF-8"?>
<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">
${urls.map(u => `  <url><loc>${esc(u.loc)}</loc>${u.lastmod ? `<lastmod>${u.lastmod}</lastmod>` : ''}<priority>${u.priority}</priority></url>`).join('\n')}
</urlset>
`
}

// https://llmstxt.org — ملخص Markdown للموقع بتقرأه نماذج اللغة
function llmsTxt(env: SeoEnv, visible: [string, SeoPage][], news: NewsItem[]): string {
  const link = (slug: string, p: SeoPage) => `- [${slug ? p.title : 'الرئيسية'}](${pageUrl(env, slug)}): ${p.description}`
  const secondary = new Set(['privacy-policy', 'terms', 'condolences', 'congratulations'])
  const services = LANDING_SEO.services?.sections ?? []
  const latest = [...news].sort((a, b) => String(b.published_at).localeCompare(String(a.published_at))).slice(0, 15)

  return [
    `# ${SITE_NAME} — ${SITE_NAME_EN} (PCU)`,
    '',
    `> ${ORG_SUMMARY}`,
    '',
    ORG_SUMMARY_EN,
    '',
    `- تاريخ التأسيس: 1 حزيران 1994 (تونس)، والقدس مركزه الرئيسي بحسب قرار التأسيس`,
    `- المقر: ${ORG.city} — ${ORG.street}، فلسطين`,
    `- الهاتف: ${ORG.telephoneDisplay} — البريد الإلكتروني: ${ORG.email}`,
    `- ساعات العمل: ${ORG.hours}`,
    `- الموقع الرسمي: ${env.siteUrl}/`,
    `- الحسابات الرسمية: ${ORG.sameAs.join(' ، ')}`,
    '',
    '## الصفحات الرئيسية',
    '',
    ...visible.filter(([slug]) => !secondary.has(slug)).map(([slug, p]) => link(slug, p)),
    '',
    '## خدمات الاتحاد',
    '',
    ...services.map(s => `- **${s.heading}**: ${s.text}`),
    '',
    '## الأسئلة الشائعة',
    '',
    ...PUBLIC_FAQS.map(f => `- ${clean(f.q)} ${clean(f.a)}`),
    '',
    ...(latest.length
      ? ['## آخر الأخبار', '', ...latest.map(n => `- [${clean(n.title)}](${pageUrl(env, `news/${n.slug}`)})${n.published_at ? ` (${n.published_at.slice(0, 10)})` : ''}`), '']
      : []),
    '## Optional',
    '',
    ...visible.filter(([slug]) => secondary.has(slug)).map(([slug, p]) => link(slug, p)),
    '',
  ].join('\n')
}

// ─── plugin ─────────────────────────────────────────────────────────────────

export function seoMetaPages(): Plugin {
  let env = resolveSeoEnv({})
  let outDir = 'dist'
  let hidden = new Set<string>()

  return {
    name: 'pcu-seo-meta',
    // الراوتر بيحدّث canonical / og:url / robots وقت التنقل (resources/ts/seo/applyRouteSeo.ts)
    config(config, { mode }) {
      const { siteUrl, robots } = resolveSeoEnv(loadEnv(mode, config.root ?? process.cwd()))

      return { define: { __SEO_SITE_URL__: JSON.stringify(siteUrl), __SEO_ROBOTS__: JSON.stringify(robots) } }
    },
    configResolved(config) {
      env = resolveSeoEnv(config.env)
      outDir = resolve(config.root, config.build.outDir)
      hidden = new Set(String(config.env.VITE_HIDDEN_PAGES ?? '').split(',').map(s => s.trim()).filter(Boolean))
    },
    // index.html الأساسي (لوحة التحكم + أي مسار ما إله ملف) بياخد meta الصفحة الرئيسية بدون canonical
    transformIndexHtml(html) {
      return html.replace(SEO_MARKER, headTags(env, HOME_SEO, { jsonLd: orgNodes(env) }))
    },
    async closeBundle() {
      const indexPath = resolve(outDir, 'index.html')
      if (!existsSync(indexPath))
        return

      const html = readFileSync(indexPath, 'utf8')
      const baseTags = headTags(env, HOME_SEO, { jsonLd: orgNodes(env) })
      if (!html.includes(baseTags) || !html.includes(PRERENDER_MARKER))
        throw new Error('pcu-seo-meta: SEO/prerender markers not found in dist/index.html')

      const write = (file: string, content: string) => {
        const target = resolve(outDir, file)
        mkdirSync(dirname(target), { recursive: true })
        writeFileSync(target, content)
      }
      const render = (tags: string, body: string) => html.replace(baseTags, tags).replace(PRERENDER_MARKER, body)

      let news: NewsItem[] = []
      try {
        news = await fetchNews(env.apiBase)
      }
      catch (e) {
        console.warn(`[pcu-seo-meta] تعذّر جلب الأخبار من ${env.apiBase} — صفحات الأخبار بدون نسخة ثابتة:`, (e as Error).message)
      }

      const visible = Object.entries(LANDING_SEO).filter(([slug]) => !hidden.has(slug))
      const home = { name: 'الرئيسية', url: pageUrl(env, '') }

      for (const [slug, page] of visible) {
        const url = pageUrl(env, slug)
        const crumbs = slug ? [home, { name: page.title, url }] : [home]
        const jsonLd: unknown[] = [...orgNodes(env), ...webPageNodes(env, page, url, crumbs)]
        let inner = sectionsHtml(page)

        if (slug === 'faq-public') {
          jsonLd.push({
            '@type': 'FAQPage',
            '@id': `${url}#faq`,
            'mainEntity': PUBLIC_FAQS.map(f => ({
              '@type': 'Question',
              'name': clean(f.q),
              'acceptedAnswer': { '@type': 'Answer', 'text': clean(f.a) },
            })),
          })
          inner = PUBLIC_FAQS.map(f => `<section><h2>${esc(clean(f.q))}</h2><p>${esc(clean(f.a))}</p></section>`).join('\n            ')
        }

        if (slug === 'services') {
          jsonLd.push({
            '@type': 'ItemList',
            '@id': `${url}#services`,
            'name': 'خدمات اتحاد المقاولين الفلسطينيين',
            'itemListElement': (page.sections ?? []).map((s, i) => ({
              '@type': 'ListItem',
              'position': i + 1,
              'item': { '@type': 'Service', 'name': s.heading, 'description': s.text, 'provider': { '@id': `${env.siteUrl}/#organization` }, 'areaServed': 'PS' },
            })),
          })
        }

        if (slug === 'news' && news.length) {
          inner += `\n            <section><h2>آخر الأخبار</h2><ul>${news.map(n =>
            `<li><a href="/landing/news/${n.slug}">${esc(clean(n.title))}</a>${n.published_at ? ` — <time datetime="${esc(n.published_at)}">${n.published_at.slice(0, 10)}</time>` : ''}</li>`).join('')}</ul></section>`
        }

        write(`${(slug ? `landing/${slug}` : 'landing')}.html`, render(
          headTags(env, page, { url, jsonLd }),
          prerenderBody(env, visible, slug ? page.title : SITE_NAME, page.description, inner),
        ))
      }

      // صفحة لكل خبر: NewsArticle + النص الكامل
      if (!hidden.has('news')) {
        const newsPage = LANDING_SEO.news
        for (const n of news) {
          // slug الأخبار طويل (عنوان كامل مُرومَن)، وحد اسم الملف على ext4 = 255 بايت؛ الخبر الأطول بيضل على index.html
          if (Buffer.byteLength(`${n.slug}.html`) > 255) {
            console.warn(`[pcu-seo-meta] slug أطول من حد اسم الملف، بدون نسخة ثابتة: news/${n.id}`)
            continue
          }
          const url = pageUrl(env, `news/${n.slug}`)
          const title = clean(n.title)
          const paragraphs = n.body ? htmlToParagraphs(n.body) : []
          const summary = truncate(clean(n.excerpt || paragraphs.join(' ') || title), 200)
          const page: SeoPage = { title, description: summary }
          const crumbs = [home, { name: newsPage.title, url: pageUrl(env, 'news') }, { name: title, url }]
          const jsonLd = [
            ...orgNodes(env),
            ...webPageNodes(env, page, url, crumbs),
            {
              '@type': 'NewsArticle',
              '@id': `${url}#article`,
              'headline': truncate(title, 110),
              'description': summary,
              'image': n.image ? [n.image] : [`${env.siteUrl}${SITE_OG_IMAGE}`],
              'datePublished': n.published_at ?? undefined,
              'dateModified': n.updated_at ?? n.published_at ?? undefined,
              'inLanguage': 'ar',
              'mainEntityOfPage': { '@id': `${url}#webpage` },
              'author': { '@id': `${env.siteUrl}/#organization` },
              'publisher': { '@id': `${env.siteUrl}/#organization` },
              'about': [{ '@id': `${env.siteUrl}/#organization` }, { '@type': 'Thing', 'name': 'قطاع المقاولات في فلسطين' }],
            },
          ]
          const inner = [
            n.published_at ? `<p><time datetime="${esc(n.published_at)}">${n.published_at.slice(0, 10)}</time></p>` : '',
            ...paragraphs.map(p => `<p>${esc(p)}</p>`),
            `<p><a href="/landing/news">كل أخبار ${SITE_NAME}</a></p>`,
          ].filter(Boolean).join('\n            ')

          write(`landing/news/${n.slug}.html`, render(
            headTags(env, page, { url, ogType: 'article', image: n.image ?? undefined, publishedTime: n.published_at ?? undefined, jsonLd }),
            prerenderBody(env, visible, title, summary, inner),
          ))
        }
      }

      write('sitemap.xml', sitemapXml(env, visible, hidden.has('news') ? [] : news))
      write('llms.txt', llmsTxt(env, visible, hidden.has('news') ? [] : news))
      write('robots.txt', robotsTxt(env))
      console.log(`[pcu-seo-meta] ${visible.length} صفحة + ${news.length} خبر، sitemap.xml، llms.txt، robots.txt (${env.siteUrl}, robots: ${env.robots})`)
    },
  }
}
