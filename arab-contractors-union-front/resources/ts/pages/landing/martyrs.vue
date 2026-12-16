<script setup lang="ts">
import PublicSocialFollow from '@/components/PublicSocialFollow.vue'
import { CalendarDays, ChevronLeft, ChevronRight, MapPin, User, X } from 'lucide-vue-next'
import { computed, onMounted, ref, watch } from 'vue'
import { martyrs, formatSocialDateLong, type MartyrItem } from '@/utils/socialData'

definePage({ meta: { layout: 'landing', public: true, unauthenticatedOnly: false } })

// خط الآية القرآنية بس، فبنحمّله لحروفها فقط بدل الخط كامل
const VERSE = 'إنّا لله وإنّا إليه راجعون'
onMounted(() => {
  if (document.getElementById('amiri-verse-font')) return
  const link = document.createElement('link')
  link.id = 'amiri-verse-font'
  link.rel = 'stylesheet'
  link.href = `https://fonts.googleapis.com/css2?family=Amiri:wght@700&display=swap&text=${encodeURIComponent(VERSE)}`
  document.head.appendChild(link)
})

type Filter = 'all' | MartyrItem['kind']
const filters: { key: Filter; label: string }[] = [
  { key: 'all', label: 'الكل' },
  { key: 'martyr', label: 'الشهداء' },
  { key: 'deceased', label: 'الفقداء' },
]
const filter = ref<Filter>('all')
const filtered = computed(() => filter.value === 'all' ? martyrs : martyrs.filter(m => m.kind === filter.value))

const PER_PAGE = 8
const page = ref(1)
const pageCount = computed(() => Math.max(1, Math.ceil(filtered.value.length / PER_PAGE)))
const paged = computed(() => filtered.value.slice((page.value - 1) * PER_PAGE, page.value * PER_PAGE))
watch(filter, () => { page.value = 1 })

// أرقام الصفحات مع "..." لما تكثر: 1 2 3 4 5 … 12
const pageItems = computed<(number | '…')[]>(() => {
  const n = pageCount.value
  const p = page.value
  if (n <= 7) return Array.from({ length: n }, (_, i) => i + 1)
  if (p <= 4) return [1, 2, 3, 4, 5, '…', n]
  if (p >= n - 3) return [1, '…', n - 4, n - 3, n - 2, n - 1, n]
  return [1, '…', p - 1, p, p + 1, '…', n]
})

const wallEl = ref<HTMLElement | null>(null)
function goTo(p: number) {
  if (p < 1 || p > pageCount.value || p === page.value) return
  page.value = p
  wallEl.value?.scrollIntoView({ behavior: 'smooth', block: 'start' })
}

const prayer = (m: MartyrItem) => m.kind === 'martyr' ? 'تقبّله الله في الشهداء' : 'رحمه الله وأسكنه فسيح جناته'
const badge = (m: MartyrItem) => m.kind === 'martyr' ? 'شهيد' : 'فقيد'

const selected = ref<MartyrItem | null>(null)
const dialogOpen = computed({
  get: () => selected.value !== null,
  set: (v: boolean) => { if (!v) selected.value = null },
})
</script>

<template>
  <div dir="rtl" class="mr-page">
    <!-- Hero (الخلفية من الهيرو المشترك في layouts/landing.vue) -->
    <div class="page-hero">
      <div class="pub-cont page-hero-inner">
        <div class="page-breadcrumb">
          <RouterLink to="/landing">الرئيسية</RouterLink><span>/</span><span>المركز الإعلامي</span><span>/</span><span class="crumb-current">شهداء المهنة</span>
        </div>
        <h1 class="page-hero-title">سجل الشهداء والوفيات</h1>
        <div class="hero-rule" />
        <p class="page-hero-desc">نستذكر زملاءنا من أسرة اتحاد المقاولين الذين رحلوا، شهداءً وفقداء.</p>
      </div>
      <div class="pub-follow-slot"><PublicSocialFollow /></div>
    </div>

    <div class="pub-cont">
      <!-- كلمة نعي ومواساة -->
      <section class="eulogy">
        <div class="eulogy-text">
          <span class="eulogy-label">كلمة نعي ومواساة</span>
          <p>
            يتقدّم <strong>مجلس إدارة اتحاد المقاولين</strong> الفلسطينيين وكافة هيئاته ومنتسبيه بأحرّ التعازي وأصدق مشاعر
            المواساة إلى عائلات الشهداء والراحلين من أسرة الاتحاد، سائلين المولى عزّ وجل أن يتغمّدهم بواسع رحمته،
            ويُلهم أهلهم وذويهم جميل الصبر وحسن العزاء.
          </p>
        </div>
        <div class="eulogy-verse">
          <span class="verse">{{ VERSE }}</span>
          <span class="verse-ref">سورة البقرة – الآية 156</span>
        </div>
      </section>

      <!-- جدار الذكرى -->
      <div ref="wallEl" class="wall-head">
        <div>
          <h2 class="wall-title">جدار الذكرى</h2>
          <p class="wall-hint">اضغط على أي بطاقة لقراءة كلمة الاتحاد في وداعه</p>
        </div>
        <div class="tabs" role="tablist">
          <button
            v-for="f in filters"
            :key="f.key"
            type="button"
            role="tab"
            class="tab"
            :class="{ active: filter === f.key }"
            :aria-selected="filter === f.key"
            @click="filter = f.key"
          >
            {{ f.label }}
          </button>
        </div>
      </div>

      <div v-if="paged.length" class="grid">
        <article
          v-for="m in paged"
          :key="m.id"
          class="card"
          tabindex="0"
          role="button"
          :aria-label="`كلمة الاتحاد في وداع ${m.name}`"
          @click="selected = m"
          @keydown.enter.prevent="selected = m"
          @keydown.space.prevent="selected = m"
        >
          <div class="photo">
            <span class="flag-bar" aria-hidden="true" />
            <span class="sash" aria-hidden="true" />
            <img v-if="m.photo" :src="m.photo" :alt="m.name" loading="lazy">
            <User v-else class="ph-icon" :size="120" :stroke-width="1" />
            <span class="badge" :class="m.kind">
              <img v-if="m.kind === 'martyr'" src="/images/landing/palestine-flag.gif" alt="" class="badge-flag">
              {{ badge(m) }}
            </span>
          </div>
          <div class="body">
            <h3>{{ m.name }}</h3>
            <span class="prayer">{{ prayer(m) }}</span>
            <span class="role">{{ m.title }}</span>
            <div class="meta">
              <span><MapPin :size="14" />{{ m.location }}</span>
              <span><CalendarDays :size="14" />{{ formatSocialDateLong(m.date) }}</span>
            </div>
          </div>
          <div class="foot">
            <span>كلمة الاتحاد في الوداع</span>
            <ChevronLeft :size="16" />
          </div>
        </article>
      </div>
      <p v-else class="empty">لا توجد أسماء في هذا التصنيف.</p>

      <nav v-if="pageCount > 1" class="pager" aria-label="الصفحات">
        <button type="button" class="pg-arrow" :disabled="page === 1" aria-label="الصفحة السابقة" @click="goTo(page - 1)">
          <ChevronRight :size="18" />
        </button>
        <template v-for="(it, i) in pageItems" :key="i">
          <span v-if="it === '…'" class="pg-dots">…</span>
          <button v-else type="button" class="pg-num" :class="{ active: it === page }" :aria-current="it === page ? 'page' : undefined" @click="goTo(it)">
            {{ it }}
          </button>
        </template>
        <button type="button" class="pg-arrow" :disabled="page === pageCount" aria-label="الصفحة التالية" @click="goTo(page + 1)">
          <ChevronLeft :size="18" />
        </button>
      </nav>
    </div>

    <!-- كلمة الاتحاد في الوداع -->
    <VDialog v-model="dialogOpen" max-width="560">
      <div v-if="selected" dir="rtl" class="tribute">
        <button type="button" class="tribute-close" aria-label="إغلاق" @click="selected = null"><X :size="18" /></button>
        <span class="tribute-label">كلمة الاتحاد في الوداع</span>
        <h3>{{ selected.name }}</h3>
        <span class="tribute-prayer">{{ prayer(selected) }}</span>
        <div class="tribute-meta">
          <span><MapPin :size="14" />{{ selected.location }}</span>
          <span><CalendarDays :size="14" />{{ formatSocialDateLong(selected.date) }}</span>
        </div>
        <p>{{ selected.tribute }}</p>
        <span class="tribute-verse">{{ VERSE }}</span>
      </div>
    </VDialog>
  </div>
</template>

<style scoped>
.mr-page { font-family: 'Tajawal', 'Cairo', sans-serif; direction: rtl; background: #fff; color: #374151; padding-bottom: 4.5rem; }
.pub-cont { max-width: 1240px; margin: 0 auto; padding: 0 1.5rem; }

/* Hero — الخلفية والصورة من layouts/landing.vue */
.page-hero { margin-top: calc(-1 * var(--pub-nav-h, 114px)); padding: calc(var(--pub-nav-h, 114px) + 2.5rem) 0 6.5rem; }
.lp-layout .lp-page .page-hero.page-hero { padding-bottom: 6.5rem; }
.page-hero-inner { position: relative; z-index: 2; }
.page-breadcrumb { display: flex; flex-wrap: wrap; align-items: center; gap: .5rem; font-size: .82rem; color: rgba(255,255,255,.6); margin-bottom: 1rem; }
.page-breadcrumb a { color: rgba(255,255,255,.6); text-decoration: none; }
.page-breadcrumb a:hover { color: #f9a825; }
.crumb-current { color: #f9a825; }
.page-hero-title { font-size: clamp(2rem, 4.5vw, 3.2rem); font-weight: 900; color: #fff; margin: 0 0 .75rem; line-height: 1.25; }
.hero-rule { width: 64px; height: 4px; border-radius: 4px; background: #f9a825; margin-bottom: 1rem; }
.page-hero-desc { font-size: 1.05rem; color: rgba(255,255,255,.82); line-height: 1.8; max-width: 600px; margin: 0; }

/* كلمة نعي ومواساة — بطاقة طالعة فوق الهيرو */
.eulogy {
  position: relative; z-index: 4; margin-top: -4.5rem;
  display: flex; align-items: center; gap: 2rem;
  background: #fff; border-radius: 18px; padding: 2rem 2.25rem;
  box-shadow: 0 18px 50px rgba(10, 20, 64, .13); border: 1px solid #eef1f8;
}
.eulogy-text { flex: 1; min-width: 0; }
.eulogy-label { display: block; color: #d67a00; font-weight: 800; font-size: .92rem; margin-bottom: .6rem; }
.eulogy-text p { margin: 0; line-height: 2.1; color: #4b5563; font-size: 1rem; }
.eulogy-text strong { color: #000068; font-weight: 800; }
.eulogy-verse { flex-shrink: 0; display: flex; flex-direction: column; align-items: center; gap: .5rem; padding-inline-start: 2rem; border-inline-start: 1px solid #e5e7eb; }
.verse { font-family: 'Amiri', 'Traditional Arabic', serif; font-weight: 700; font-size: 1.75rem; color: #000068; white-space: nowrap; }
.verse-ref { font-size: .78rem; color: #9ca3af; }

/* جدار الذكرى */
.wall-head { display: flex; align-items: flex-end; justify-content: space-between; gap: 1rem; flex-wrap: wrap; margin: 2.75rem 0 1.5rem; scroll-margin-top: calc(var(--pub-nav-h, 125px) + 1rem); }
.wall-title { margin: 0 0 .3rem; font-size: 1.6rem; font-weight: 900; color: #000068; }
.wall-hint { margin: 0; font-size: .85rem; color: #6b7280; }
.tabs { display: inline-flex; gap: .25rem; padding: .3rem; border: 1px solid #e5e7eb; border-radius: 999px; background: #fff; box-shadow: 0 2px 10px rgba(10,20,64,.05); }
.tab { border: 0; background: transparent; padding: .5rem 1.4rem; border-radius: 999px; font: inherit; font-weight: 700; font-size: .92rem; color: #374151; cursor: pointer; transition: background .2s, color .2s; }
.tab:hover { color: #000068; }
.tab.active { background: #000068; color: #fff; }

.grid { display: grid; grid-template-columns: repeat(4, 1fr); gap: 1.4rem; }
.card {
  display: flex; flex-direction: column; background: #fff; border: 1px solid #e8ecf6; border-radius: 14px; overflow: hidden;
  cursor: pointer; transition: transform .2s, box-shadow .2s; outline: none;
}
.card:hover, .card:focus-visible { transform: translateY(-4px); box-shadow: 0 16px 36px rgba(10,20,64,.13); }
.card:focus-visible { border-color: #000068; }

.photo { position: relative; aspect-ratio: 1 / 1; overflow: hidden; background: linear-gradient(180deg, #e5e7eb, #c9ccd3); display: flex; align-items: flex-end; justify-content: center; }
.photo img:not(.badge-flag) { width: 100%; height: 100%; object-fit: cover; filter: grayscale(1) contrast(1.05); }
.ph-icon { color: #8b9099; margin-bottom: -10px; }
/* شريط بألوان العلم أعلى الصورة */
.flag-bar { position: absolute; top: 0; inset-inline: 0; height: 5px; z-index: 2; background: linear-gradient(90deg, #ce1126 0 25%, #007a3d 25% 50%, #fff 50% 75%, #111 75% 100%); }
/* شريط الحداد الأسود على الزاوية */
.sash { position: absolute; top: 0; left: 0; width: 90px; height: 90px; z-index: 2; pointer-events: none; background: linear-gradient(135deg, transparent 0 34%, #111 34% 46%, transparent 46%); }
.badge { position: absolute; top: 16px; right: 14px; z-index: 3; display: inline-flex; align-items: center; gap: .35rem; padding: .25rem .7rem; border-radius: 999px; background: rgba(17,17,17,.82); color: #fff; font-size: .78rem; font-weight: 700; }
.badge-flag { width: 18px; height: 12px; object-fit: cover; border-radius: 2px; }

.body { display: flex; flex-direction: column; gap: .3rem; padding: 1.1rem 1.1rem .9rem; }
.body h3 { margin: 0 0 .1rem; font-size: 1.15rem; font-weight: 900; color: #000068; }
.prayer { font-size: .85rem; color: #6b7280; }
.role { font-size: .82rem; color: #6b7280; }
.meta { display: flex; flex-wrap: wrap; gap: .4rem 1rem; margin-top: .35rem; font-size: .78rem; color: #6b7280; }
.meta span { display: inline-flex; align-items: center; gap: .3rem; }
.meta svg { color: #d67a00; }

.foot { margin-top: auto; display: flex; align-items: center; justify-content: space-between; padding: .85rem 1.1rem; border-top: 1px solid #eef0f4; font-size: .85rem; font-weight: 800; color: #000068; }
.foot svg { color: #d67a00; transition: transform .2s; }
.card:hover .foot svg { transform: translateX(-3px); }

.empty { text-align: center; color: #6b7280; padding: 3rem 0; }

/* الترقيم */
.pager { display: flex; justify-content: center; align-items: center; gap: .4rem; margin-top: 2.75rem; }
.pg-num, .pg-arrow { width: 36px; height: 36px; border: 0; border-radius: 50%; background: transparent; font: inherit; font-weight: 700; color: #111827; cursor: pointer; display: inline-flex; align-items: center; justify-content: center; transition: background .2s, color .2s; }
.pg-num:hover, .pg-arrow:not(:disabled):hover { background: #eef1f8; }
.pg-num.active { background: #000068; color: #fff; }
.pg-arrow:disabled { color: #c5c9d2; cursor: default; }
.pg-dots { color: #6b7280; padding: 0 .25rem; }

/* نافذة كلمة الوداع */
.tribute { position: relative; background: #fff; border-radius: 18px; padding: 2rem 2rem 1.75rem; font-family: 'Tajawal', 'Cairo', sans-serif; text-align: center; border-top: 5px solid #000068; }
.tribute-close { position: absolute; top: 12px; left: 12px; width: 34px; height: 34px; border: 0; border-radius: 50%; background: #f3f4f6; color: #374151; cursor: pointer; display: inline-flex; align-items: center; justify-content: center; }
.tribute-close:hover { background: #e5e7eb; }
.tribute-label { display: block; color: #d67a00; font-weight: 800; font-size: .85rem; margin-bottom: .5rem; }
.tribute h3 { margin: 0 0 .25rem; font-size: 1.4rem; font-weight: 900; color: #000068; }
.tribute-prayer { display: block; color: #6b7280; font-size: .9rem; }
.tribute-meta { display: flex; justify-content: center; gap: 1rem; margin: .6rem 0 1rem; font-size: .8rem; color: #6b7280; }
.tribute-meta span { display: inline-flex; align-items: center; gap: .3rem; }
.tribute-meta svg { color: #d67a00; }
.tribute p { margin: 0 0 1.25rem; line-height: 2.1; color: #374151; text-align: justify; }
.tribute-verse { display: block; font-family: 'Amiri', 'Traditional Arabic', serif; font-weight: 700; font-size: 1.4rem; color: #000068; }

@media (max-width: 1100px) { .grid { grid-template-columns: repeat(3, 1fr); } }
@media (max-width: 820px) {
  .grid { grid-template-columns: repeat(2, 1fr); }
  .eulogy { flex-direction: column; align-items: stretch; gap: 1.25rem; padding: 1.5rem; }
  .eulogy-verse { padding-inline-start: 0; border-inline-start: 0; padding-top: 1.1rem; border-top: 1px solid #e5e7eb; }
}
@media (max-width: 520px) {
  .pub-cont { padding: 0 1rem; }
  .grid { grid-template-columns: 1fr; }
  .verse { font-size: 1.5rem; }
  .wall-head { align-items: stretch; }
  .tabs { width: 100%; justify-content: space-between; }
  .tab { flex: 1; padding-inline: .5rem; }
  .tribute { padding: 1.75rem 1.25rem 1.5rem; }
}
</style>
