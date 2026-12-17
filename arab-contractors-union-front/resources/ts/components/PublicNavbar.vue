<script setup lang="ts">
import PublicSocialIcon from '@/components/PublicSocialIcon.vue'
import { PUBLIC_SOCIAL_LINKS } from '@/utils/publicSocialLinks'
import { isPageHidden } from '@/utils/hiddenPages'
import { storeUrlForDevice } from '@/utils/mobileApp'
import { ref, computed, watch, nextTick, onMounted, onUnmounted } from 'vue'
import { useRouter, useRoute } from 'vue-router'
import { Menu, X, ChevronDown, LayoutDashboard, User, LogOut, Bell, Mail, Phone, MapPin } from 'lucide-vue-next'
import PublicLoginButton from '@/components/PublicLoginButton.vue'
import PublicAppDownloadDialog from '@/components/PublicAppDownloadDialog.vue'
import axios from 'axios'

const BASE = import.meta.env.VITE_API_BASE_URL ?? ''

defineProps<{
  contractorProfile?: any
}>()

// same contact details as PublicFooter.vue — keep them in sync
const contact = {
  email: 'info@pcu.org.ps',
  phone: '+970 597 233 422',
  address: 'غزة - الرمال',
}

const router = useRouter()
const route = useRoute()
const mobileOpen = ref(false)

const localProfile = ref<any>(null)


const allNavLinks = [
  { label: 'الرئيسية', href: '/landing' },
  {
    label: 'عن الاتحاد', href: '#',
    children: [
      { label: 'عن الاتحاد', href: '/landing/about' },
      { label: 'مجلس الإدارة', href: '/landing/board' },
      { label: 'اللجان', href: '/landing/committees' },
      { label: 'أعضاء الاتحاد', href: '/landing/members' },
    ],
  },
  {
    label: 'خدمات الاتحاد', href: '#',
    children: [
      { label: 'الخدمات الإلكترونية', href: '/landing/services' },
      { label: 'التدريب والتأهيل', href: '/landing/training-center' },
      { label: 'التشريعات', href: '/landing/legislation' },
      { label: 'مكتبة الملفات', href: '/landing/library' },
    ],
  },
  { label: 'المناقصات والعطاءات', href: '/landing/public-tenders' },
  {
    label: 'المركز الإعلامي', href: '#',
    children: [
      { label: 'الأخبار', href: '/landing/news' },
      { label: 'الفعاليات', href: '/landing/events' },
      { label: 'تعازي', href: '/landing/condolences' },
      { label: 'تهاني', href: '/landing/congratulations' },
      { label: 'شهداء المهنة', href: '/landing/martyrs' },
    ],
  },
  { label: 'تواصل معنا', href: '/landing/contact-us' },
]

// الصفحات المخفية على هالبيئة (VITE_HIDDEN_PAGES) ما بتظهر بالقائمة
const navLinks = allNavLinks.map(l => l.children ? { ...l, children: l.children.filter(c => !isPageHidden(c.href)) } : l)

// تاريخ انتهاء العضوية (آخر عضوية) — بيظهر بالهيدر لما تكون منتهية
const membershipExpiry = computed(() => {
  const m = localProfile.value?.membership
  const expired = m?.is_expired || localProfile.value?.status === 'expired'
  if (!expired || !m?.expires_at) return ''
  const d = new Date(m.expires_at)

  return Number.isNaN(d.getTime()) ? '' : `${d.getFullYear()}/${String(d.getMonth() + 1).padStart(2, '0')}/${String(d.getDate()).padStart(2, '0')}`
})

const initials = (name?: string) => (name ?? '').trim().charAt(0)

const openDropdown = ref<string | null>(null)
const showUserMenu = ref(false)
function toggleDropdown(label: string) {
  openDropdown.value = openDropdown.value === label ? null : label
}

// الخط البرتقالي أسفل الهيدر: شريط واحد بينزلق بين العناصر (بدل ما يظهر ويختفي عند كل عنصر).
// مكانه: العنصر تحت الماوس، وإلا القائمة المفتوحة (الماوس على قائمتها الفرعية بيبقي الخط على أبوها)، وإلا الصفحة الحالية
const hoveredLabel = ref<string | null>(null)
const itemEls = new Map<string, HTMLElement>()
const setItemEl = (label: string, el: any) => { if (el) itemEls.set(label, el as HTMLElement); else itemEls.delete(label) }
const activeLabel = computed(() => {
  const path = route.path
  const hit = navLinks.find(l => l.children
    ? l.children.some(c => path === c.href || path.startsWith(`${c.href}/`))
    : l.href === path || (l.href !== '/landing' && path.startsWith(`${l.href}/`)))

  return hit?.label ?? null
})
const barLabel = computed(() => hoveredLabel.value ?? openDropdown.value ?? activeLabel.value)
const bar = ref({ x: 0, w: 0, show: false, anim: false })
function placeBar() {
  const el = barLabel.value ? itemEls.get(barLabel.value) : undefined
  if (!el) { bar.value = { ...bar.value, show: false }; return }
  const wasShown = bar.value.show
  bar.value = { x: el.offsetLeft, w: el.offsetWidth, show: true, anim: wasShown }
}
watch(barLabel, () => nextTick(placeBar))

// الحاوية ثابتة 1152px، فعرض القائمة بيعتمد على الخط ومقاسه بكل متصفح (Edge غير Chrome، تكبير ويندوز، حجم الخط).
// بدل ما نخمّن breakpoints: نقيس، ولو القائمة أعرض من مكانها بنخفي اسم الاتحاد ونضغط المسافات
const navInner = ref<HTMLElement | null>(null)
const navTight = ref(false)
function fitNav() {
  navTight.value = false
  nextTick(() => {
    const links = navInner.value?.querySelector<HTMLElement>('.pub-nav-links')
    if (links && links.offsetParent && links.scrollWidth > links.clientWidth + 1) navTight.value = true
    nextTick(placeBar)
  })
}
watch(localProfile, fitNav)
function closeDropdowns() { openDropdown.value = null; showUserMenu.value = false; showNotifDropdown.value = false }

// the white bar sticks to the top; a stronger shadow once the page has scrolled under it
const scrolled = ref(false)
function onScroll() { scrolled.value = window.scrollY > 40 }

onMounted(() => {
  fitNav()
  window.addEventListener('resize', fitNav)
  document.fonts?.ready.then(fitNav)
  document.addEventListener('click', closeDropdowns)
  window.addEventListener('scroll', onScroll, { passive: true })
  onScroll()
})
onUnmounted(() => {
  window.removeEventListener('resize', fitNav)
  document.removeEventListener('click', closeDropdowns)
  window.removeEventListener('scroll', onScroll)
})

function toggleUserMenu() { showUserMenu.value = !showUserMenu.value }
function goToDashboard() { showUserMenu.value = false; mobileOpen.value = false; router.push('/contractor/dashboard') }
function goToProfile() { showUserMenu.value = false; mobileOpen.value = false; router.push('/contractor/dashboard?tab=profile') }

function navigate(href: string) {
  mobileOpen.value = false
  openDropdown.value = null
  if (href !== '#') router.push(href)
}

async function fetchMe() {
  const savedToken = localStorage.getItem('contractor_token')
  if (savedToken) {
    try {
      // axios مباشرة مش `api`: interceptor الـapi بيستبدل الـAuthorization بتوكن المشرف (accessToken) إن وُجد،
      // فطلب البروفايل كان يفشل (401) وبيضل زر "دخول" ظاهر بالهيدر رغم إن المقاول مسجّل دخول
      const r = await axios.get(`${BASE}/api/v1/contractor/auth/profile`, {
        headers: { Authorization: `Bearer ${savedToken}`, Accept: 'application/json' },
      })
      localProfile.value = r.data.items ?? r.data
      fetchNotifications()
    } catch (e: any) {
      // نمسح التوكن بس لو السيرفر رفضه فعلاً (401)؛ فشل مؤقت (شبكة/500) ما لازم يطلّع المقاول من جلسته
      // (كان بيمسحه بأي خطأ، فبعد التفعيل مباشرة كانت اللوحة تلاقي التوكن راح وتعرض "يجب تسجيل الدخول")
      if (e?.response?.status === 401) {
        localStorage.removeItem('contractor_token')
        localProfile.value = null
      }
    }
  } else {
    localProfile.value = null
  }
}

// ─── Notifications Inbox ───
interface AppNotification { id: string; data: Record<string, any>; read_at: string | null; created_at: string }
const notifications = ref<AppNotification[]>([])
const unreadCount = ref(0)
const showNotifDropdown = ref(false)

async function fetchNotifications() {
  const savedToken = localStorage.getItem('contractor_token')
  if (!savedToken) return
  try {
    const r = await axios.get(`${BASE}/api/v1/contractor/auth/notifications`, {
      headers: { Authorization: `Bearer ${savedToken}` },
    })
    notifications.value = r.data.items?.notifications?.data ?? []
    unreadCount.value = r.data.items?.unread_count ?? 0
  } catch {}
}

function toggleNotifDropdown() {
  showNotifDropdown.value = !showNotifDropdown.value
}

function fmtNotifTime(d: string) {
  return new Date(d).toLocaleDateString('ar-EG-u-nu-latn', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' })
}

async function markNotificationRead(n: AppNotification) {
  if (n.read_at) return
  const savedToken = localStorage.getItem('contractor_token')
  try {
    await axios.patch(`${BASE}/api/v1/contractor/auth/notifications/${n.id}/mark-as-read`, {}, {
      headers: { Authorization: `Bearer ${savedToken}` },
    })
    n.read_at = new Date().toISOString()
    unreadCount.value = Math.max(0, unreadCount.value - 1)
  } catch {}
}

// زر "دخول المقاول": على أندرويد/آيفون بيفتح التطبيق بالمتجر المناسب، وعلى الكمبيوتر بتظهر نافذة فيها المتجرين مع QR
const showAppDialog = ref(false)
function handleRegisterClick() {
  const storeUrl = storeUrlForDevice()
  if (storeUrl) { window.location.href = storeUrl; return }
  showAppDialog.value = true
}

function handleLogout() {
  showUserMenu.value = false
  mobileOpen.value = false
  localProfile.value = null
  notifications.value = []
  unreadCount.value = 0
  localStorage.removeItem('contractor_token')
  window.dispatchEvent(new CustomEvent('contractor-logged-out'))
}

onMounted(() => {
  fetchMe()
  window.addEventListener('contractor-logged-in', fetchMe)
  window.addEventListener('contractor-logged-out', onContractorLoggedOut)
})
function onContractorLoggedOut() { localProfile.value = null }
onUnmounted(() => {
  // بدون إزالة الـlisteners كان الهيدر القديم (بعد مغادرة الصفحة) يضل يسمع ويمسح التوكن
  window.removeEventListener('contractor-logged-in', fetchMe)
  window.removeEventListener('contractor-logged-out', onContractorLoggedOut)
})
</script>

<template>
  <header class="pub-header" :class="{ 'is-scrolled': scrolled }">
    <!-- Blue contact strip above the white navbar -->
    <div class="pub-topbar">
      <div class="pub-container pub-topbar-inner">
        <a :href="`mailto:${contact.email}`" class="pub-tb-item"><Mail :size="15" /><span>{{ contact.email }}</span></a>
        <a :href="`tel:${contact.phone.replace(/\s/g, '')}`" class="pub-tb-item"><Phone :size="15" /><span dir="ltr">{{ contact.phone }}</span></a>
        <span class="pub-tb-item pub-tb-address"><MapPin :size="15" /><span>{{ contact.address }}</span></span>
        <div class="pub-tb-social">
          <a v-for="s in PUBLIC_SOCIAL_LINKS" :key="s.key" :href="s.href" target="_blank" rel="noopener noreferrer" class="pub-tb-soc" :aria-label="s.label">
            <PublicSocialIcon :name="s.key" :size="15" />
          </a>
        </div>
      </div>
    </div>
    <!-- Navbar -->
    <nav class="pub-navbar">
      <div class="pub-container"><div ref="navInner" class="pub-nb-inner" :class="{ 'has-account': !!localProfile, 'is-tight': navTight }">
        <RouterLink to="/landing" class="pub-brand">
          <img src="/logo.png" alt="اتحاد المقاولين الفلسطينيين" class="pub-brand-logo" />
          <span class="pub-brand-name">اتحاد المقاولين الفلسطينيين<small>Palestinian Contractors Union</small></span>
        </RouterLink>

        <div class="pub-nav-links">
          <span class="pub-nav-bar" :class="{ show: bar.show, anim: bar.anim }" :style="{ width: `${bar.w}px`, transform: `translateX(${bar.x}px)` }" aria-hidden="true" />
          <div
            v-for="l in navLinks" :key="l.label"
            :ref="(el: any) => setItemEl(l.label, el)"
            class="pub-nav-item"
            @mouseenter="hoveredLabel = l.label"
            @mouseleave="hoveredLabel = null"
            @click.stop="l.children ? toggleDropdown(l.label) : navigate(l.href)"
          >
            <RouterLink v-if="!l.children" :to="l.href" class="pub-nav-link">{{ l.label }}</RouterLink>
            <button v-else class="pub-nav-link pub-nav-btn" :class="{ 'is-open': openDropdown === l.label }">
              {{ l.label }} <ChevronDown :size="13" class="pub-nav-chevron" :class="{ open: openDropdown === l.label }" />
            </button>
            <Transition name="pub-dd">
              <div v-if="l.children && openDropdown === l.label" class="pub-dropdown pub-dd-stagger">
                <RouterLink
                  v-for="(c, i) in l.children" :key="c.href" :to="c.href" class="pub-dd-link"
                  :style="{ '--i': i }" @click.stop="openDropdown = null"
                >
                  {{ c.label }}
                </RouterLink>
              </div>
            </Transition>
          </div>
        </div>

        <div class="pub-nb-actions">
          <PublicLoginButton v-if="!localProfile" class="pub-btn-register" @click="handleRegisterClick" />
          <span v-if="localProfile?.status === 'active'" class="pub-member-pill"><i />عضوية سارية</span>
          <span v-else-if="localProfile && membershipExpiry" class="pub-member-pill pub-member-expired" :title="`انتهت العضوية بتاريخ ${membershipExpiry}`"><i />عضوية منتهية · {{ membershipExpiry }}</span>
          <div v-if="localProfile" class="pub-nb-notif" @click.stop="toggleNotifDropdown">
            <Bell :size="24" fill="currentColor" />
            <span v-if="unreadCount > 0" class="pub-nb-notif-badge">{{ unreadCount > 9 ? '9+' : unreadCount }}</span>
            <div v-if="showNotifDropdown" class="pub-dropdown pub-notif-dropdown" @click.stop>
              <div class="pub-dd-header">الإشعارات</div>
              <div v-if="!notifications.length" class="pub-notif-empty">لا توجد إشعارات بعد.</div>
              <button
                v-for="n in notifications" :key="n.id"
                class="pub-notif-item" :class="{ unread: !n.read_at }"
                @click="markNotificationRead(n)"
              >
                <p>{{ n.data.message }}</p>
                <span>{{ fmtNotifTime(n.created_at) }}</span>
              </button>
            </div>
          </div>
          <div v-if="localProfile" class="pub-nb-user" @click.stop="toggleUserMenu">
            <div class="pub-nb-avatar">{{ initials(localProfile.name) }}</div>
            <ChevronDown :size="16" class="pub-nav-chevron" :class="{ open: showUserMenu }" />
            <div v-if="showUserMenu" class="pub-dropdown pub-user-dropdown" @click.stop>
              <div class="pub-dd-header">{{ localProfile.name }}</div>
              <button class="pub-dd-link pub-dd-btn" @click="goToDashboard">
                <LayoutDashboard :size="14" /> لوحة تحكمي
              </button>
              <button class="pub-dd-link pub-dd-btn" @click="goToProfile">
                <User :size="14" /> ملفي التعريفي
              </button>
              <button class="pub-dd-link pub-dd-btn pub-dd-danger" @click="handleLogout">
                <LogOut :size="14" /> تسجيل خروج
              </button>
            </div>
          </div>
        </div>

        <button class="pub-hamburger" @click="mobileOpen = !mobileOpen" aria-label="قائمة">
          <X v-if="mobileOpen" :size="22" />
          <Menu v-else :size="22" />
        </button>
      </div>

      <!-- Mobile Menu -->
      <Transition name="pub-mob">
      <div v-if="mobileOpen" class="pub-mobile-menu">
        <template v-for="l in navLinks" :key="l.label">
          <RouterLink v-if="!l.children" :to="l.href" class="pub-mob-link" @click="mobileOpen = false">{{ l.label }}</RouterLink>
          <div v-else class="pub-mob-group">
            <button class="pub-mob-link pub-mob-group-btn" @click.stop="toggleDropdown(l.label)">
              {{ l.label }} <ChevronDown :size="14" :class="{ 'rotate-180': openDropdown === l.label }" style="transition:transform .2s" />
            </button>
            <Transition name="pub-mob-sub">
              <div v-if="openDropdown === l.label" class="pub-mob-sub">
                <div class="pub-mob-sub-inner">
                  <RouterLink
                    v-for="(c, i) in l.children" :key="c.href" :to="c.href" class="pub-mob-sub-link"
                    :style="{ '--i': i }" @click="mobileOpen = false"
                  >{{ c.label }}</RouterLink>
                </div>
              </div>
            </Transition>
          </div>
        </template>
        <div class="pub-mob-actions">
          <PublicLoginButton v-if="!localProfile" class="pub-btn-register pub-mob-cta" @click="handleRegisterClick(); mobileOpen = false" />
          <div v-else class="pub-mob-user-wrap">
            <div class="pub-mob-user">
              <div class="pub-nb-avatar">{{ initials(localProfile.name) }}</div>
              <span class="pub-nb-name">{{ localProfile.name }}</span>
            </div>
            <button class="pub-mob-link" @click="goToDashboard">
              <span style="display:flex;align-items:center;gap:.5rem"><LayoutDashboard :size="15" /> لوحة تحكمي</span>
            </button>
            <button class="pub-mob-link" @click="goToProfile">
              <span style="display:flex;align-items:center;gap:.5rem"><User :size="15" /> ملفي التعريفي</span>
            </button>
            <button class="pub-mob-link" style="color:#c62828" @click="handleLogout">
              <span style="display:flex;align-items:center;gap:.5rem"><LogOut :size="15" /> تسجيل خروج</span>
            </button>
          </div>
        </div>
      </div>
      </Transition>
      </div>
    </nav>
    <PublicAppDownloadDialog v-model="showAppDialog" />
  </header>
</template>

<style scoped>


div, button { font-family: 'Tajawal', 'Cairo', sans-serif; }

/* A real positioned box (not display: contents) so the whole header stays above the heroes
   pulled up under it by --pub-nav-h — older Chrome builds left it painted underneath them. */
/* Sticky: the blue strip (40px / 34px) scrolls away, then the white bar stays pinned at the top.
   Negative top = strip height, so only the navbar remains visible. */
.pub-header { position: sticky; top: -40px; z-index: 200; width: 100%; flex-shrink: 0; }
.pub-header.is-scrolled .pub-navbar { box-shadow: 0 6px 24px rgba(0, 0, 80, .1); }

.pub-container { max-width: 1200px; margin: 0 auto; padding: 0 24px; }

/* Blue contact strip above the navbar. Its height is part of --pub-nav-h in layouts/landing.vue. */
/* positioned so page heroes (pulled up by --pub-nav-h) paint under it, not over it */
.pub-topbar { position: relative; z-index: 201; background: #00006e; color: #fff; }
.pub-topbar-inner { display: flex; align-items: center; gap: 2rem; height: 40px; font-size: .88rem; }
.pub-tb-item { display: inline-flex; align-items: center; gap: .45rem; color: rgba(255, 255, 255, .92); text-decoration: none; white-space: nowrap; transition: color .2s; }
.pub-tb-item svg { color: #f5a623; flex-shrink: 0; }
a.pub-tb-item:hover { color: #fff; text-decoration: underline; }
.pub-tb-address { margin-inline-start: auto; }
.pub-tb-social { display: flex; align-items: center; gap: .35rem; }
.pub-tb-soc {
  display: inline-flex; align-items: center; justify-content: center; width: 28px; height: 28px; border-radius: 50%;
  color: #fff; background: rgba(255, 255, 255, .12); transition: background .2s, color .2s;
}
.pub-tb-soc:hover { background: #f5a623; color: #00006e; }

/* Full-width white bar at the top of every public page (scrolls with the page, not sticky).
   Its height is --pub-nav-h in layouts/landing.vue — keep them in sync (page heroes slide up under it). */
.pub-navbar {
  position: relative; z-index: 200; width: 100%;
  /* opaque, no backdrop-filter: older Chrome / GPU drivers can drop a blurred bar entirely */
  background: #fff;
  border-bottom: 1px solid #eceef3;
  box-shadow: 0 2px 12px rgba(0, 0, 80, .05);
  transition: box-shadow .3s, background .3s;
}
.pub-nb-inner { display: flex; align-items: center; gap: 1rem; height: 84px; }

.pub-brand { display: flex; align-items: center; gap: .75rem; text-decoration: none; flex-shrink: 0; }
.pub-brand-logo { height: 74px; width: auto; object-fit: contain; }
.pub-brand-name {
  display: flex; flex-direction: column; gap: .35rem; color: #0b0b0f; font-family: 'Tajawal', sans-serif;
  font-size: .95rem; font-weight: 700; line-height: 1.2; white-space: nowrap;
}
.pub-brand-name small { color: #0b0b0f; font-size: .82rem; font-weight: 500; direction: ltr; text-align: right; letter-spacing: .02em; }
@media (min-width: 1101px) and (max-width: 1399px) {
  .pub-brand-name { display: none; }
}
/* شاشات متوسطة: قائمة وسطية مضغوطة عشان أزرار الحساب (العضوية/الإشعارات/الصورة) ما تطلع برا الشاشة */
@media (min-width: 1101px) and (max-width: 1320px) {
  .pub-nav-links { gap: .9rem; margin-inline-start: .5rem; }
  .pub-nav-link { font-size: .86rem !important; }
  .pub-nb-actions { gap: .55rem; }
  .pub-member-pill { padding: .45rem .75rem; font-size: .82rem; }
}
/* عضو مسجّل دخوله: بيضاف للهيدر (حالة العضوية + الإشعارات + الحساب) والحاوية ثابتة 1152px،
   فما بيتّسع اسم الاتحاد مع القائمة على أي عرض، وإلا بتتداخل آخر عناصر القائمة مع زر العضوية */
@media (min-width: 1101px) {
  .pub-nb-inner.has-account .pub-brand-name { display: none; }
  .pub-nb-inner.has-account .pub-nav-links { gap: 1.1rem; margin-inline-start: 1rem; }
  .pub-nb-inner.has-account .pub-nb-actions { gap: .7rem; }
  .pub-nb-inner.has-account .pub-member-expired { padding: .5rem .85rem; font-size: .85rem; }
}
@media (min-width: 1101px) and (max-width: 1250px) {
  .pub-nb-inner.has-account .pub-nav-links { gap: .7rem; margin-inline-start: .5rem; }
  .pub-nb-inner.has-account .pub-nav-link { font-size: .82rem !important; }
  .pub-nb-inner.has-account .pub-nb-actions { gap: .4rem; }
  .pub-nb-inner.has-account .pub-member-pill { padding: .4rem .65rem; font-size: .78rem; }
}
/* احتياط: fitNav() لقى القائمة أعرض من مكانها رغم ذلك (خط بديل أعرض، تكبير الخط بالمتصفح...) */
@media (min-width: 1101px) {
  .pub-nb-inner.is-tight .pub-brand-name { display: none; }
}
@media (max-width: 420px) {
  .pub-brand-name small { display: none; }
}
@media (max-width: 600px) {
  .pub-tb-address { display: none; }
  .pub-tb-social { margin-inline-start: auto; gap: .25rem; }
  .pub-tb-soc { width: 24px; height: 24px; }
}

/* gap/margin مضبوطين عشان اسم الاتحاد + القائمة + زر "دخول المقاول" يتّسعوا بالحاوية (1152px) — كانت 1.35rem/1.5rem وبتزيد 21px */
.pub-nav-links { position: relative; display: flex; align-self: stretch; gap: 1rem; margin-inline-start: 1rem; margin-inline-end: auto; min-width: 0; }
.pub-nav-item { display: flex; align-items: center; }
.pub-nav-item { position: relative; }
.pub-nav-link {
  display: flex; align-items: center; gap: .35rem;
  padding: .45rem 0; color: #5b6474; font-size: 1rem;
  font-weight: 500; text-decoration: none;
  transition: color .2s; white-space: nowrap; background: none; border: none;
  cursor: pointer;
}
.pub-nav-link { font-family: 'Tajawal', sans-serif; font-size: .92rem; color: #2b2f3a; }
.pub-nav-link:hover, .router-link-exact-active.pub-nav-link { color: #00006e; }
.router-link-exact-active.pub-nav-link { font-weight: 700; }
/* orange bar on the bottom edge of the header: one bar that slides to the hovered / open / current item */
.pub-nav-bar {
  position: absolute; bottom: 0; left: 0; height: 4px; border-radius: 4px 4px 0 0; background: #d67a00;
  opacity: 0; pointer-events: none;
}
.pub-nav-bar.show { opacity: 1; }
.pub-nav-bar.anim { transition: transform .35s cubic-bezier(.2, .8, .3, 1), width .35s cubic-bezier(.2, .8, .3, 1), opacity .2s; }
.router-link-exact-active.pub-nav-link { color: #00006e; }
.pub-nav-btn.is-open { color: #00006e; }
.pub-member-pill {
  display: inline-flex; align-items: center; gap: .5rem; background: #e3f6e8; color: #11903a;
  border-radius: 14px; padding: .6rem 1.1rem; font-size: .95rem; font-weight: 600; white-space: nowrap;
}
.pub-member-expired { background: #fdecea; color: #c62828; }
.pub-member-expired i { background: #c62828; }
.pub-member-pill i { width: 9px; height: 9px; border-radius: 50%; background: #11903a; }
.pub-nav-chevron { transition: transform .25s; flex-shrink: 0; }
.pub-nav-chevron.open { transform: rotate(-180deg); }

.pub-dropdown {
  position: absolute; top: calc(100% + .75rem); right: 0;
  background: #fff; border: 1px solid #eceef3; border-radius: 14px;
  padding: .5rem; min-width: 210px;
  box-shadow: 0 16px 40px rgba(0,0,80,.12);
  z-index: 300;
  animation: pub-dd-in .18s ease-out;
  transform-origin: top right;
}
@keyframes pub-dd-in { from { opacity: 0; transform: translateY(-6px); } to { opacity: 1; transform: none; } }

/* Header sub-menus (عن الاتحاد / الخدمات / المركز الإعلامي): the panel unfolds, then its links
   slide in one after another instead of the whole list popping up at once. */
.pub-dd-stagger { animation: none; overflow: hidden; }
.pub-dd-stagger::before {
  content: ''; position: absolute; top: 0; right: 0; left: 0; height: 3px; background: linear-gradient(90deg, #f5a623, #d67a00);
  transform-origin: right; animation: pub-dd-line .45s .05s cubic-bezier(.2, .8, .3, 1) both;
}
@keyframes pub-dd-line { from { transform: scaleX(0); } to { transform: scaleX(1); } }
.pub-dd-stagger .pub-dd-link { position: relative; transition: background .2s, color .2s, padding .25s cubic-bezier(.2, .8, .3, 1); }
.pub-dd-stagger .pub-dd-link:hover { padding-inline-start: 1.35rem; }
.pub-dd-enter-active { transition: opacity .22s ease-out, transform .26s cubic-bezier(.2, .8, .3, 1); }
.pub-dd-leave-active { transition: opacity .15s ease-in, transform .15s ease-in; }
.pub-dd-enter-from { opacity: 0; transform: translateY(-10px) scale(.97); }
.pub-dd-leave-to { opacity: 0; transform: translateY(-6px) scale(.98); }
.pub-dd-stagger .pub-dd-link {
  animation: pub-dd-item-in .32s cubic-bezier(.2, .8, .3, 1) both;
  animation-delay: calc(60ms + var(--i, 0) * 55ms);
}
@keyframes pub-dd-item-in {
  from { opacity: 0; transform: translateX(22px); }
  60% { opacity: 1; transform: translateX(-3px); }
  to { opacity: 1; transform: none; }
}
.pub-dd-link {
  display: block; padding: .7rem 1rem; color: #5b6474; font-size: .95rem;
  font-weight: 500; text-decoration: none; border-radius: 10px;
  border-inline-start: 3px solid transparent;
  transition: all .15s; white-space: nowrap;
}
.pub-dd-link + .pub-dd-link { margin-top: .15rem; }
.pub-dd-link:hover { background: #f2f3fc; color: #000090; border-inline-start-color: #d67a00; }
.router-link-exact-active.pub-dd-link { background: #f2f3fc; color: #000090; font-weight: 700; border-inline-start-color: #d67a00; }

.pub-btn-register {
  display: flex; align-items: center; justify-content: center; gap: .5rem;
  background: #00006e;
  color: #fff; border: none; border-radius: 10px;
  min-height: 44px; padding: .45rem 1.3rem .45rem 1.5rem; font-size: .92rem; font-weight: 700;
  cursor: pointer; font-family: 'Tajawal', sans-serif; white-space: nowrap;
  flex-shrink: 0; text-decoration: none;
  transition: all .25s; box-shadow: 0 4px 14px rgba(13,27,75,.25);
}
.pub-btn-register:hover { background: #000090; transform: translateY(-1px); box-shadow: 0 6px 20px rgba(13,27,75,.3); }

.pub-hamburger { display: none; background: none; border: none; cursor: pointer; padding: 4px; color: #374151; flex-shrink: 0; margin-inline-start: auto; }

.pub-mobile-menu {
  padding: .75rem .5rem 1.25rem; border-top: 1px solid #e5e7eb;
  display: flex; flex-direction: column; gap: .2rem; background: transparent;
  max-height: calc(100vh - 69px); max-height: calc(100dvh - 69px); overflow-y: auto; overscroll-behavior: contain;
}
.pub-mob-link {
  padding: .6rem .875rem; color: #374151; font-size: .9rem; font-weight: 600;
  text-decoration: none; border-radius: 8px; display: flex; align-items: center;
  justify-content: space-between; background: none; border: none; cursor: pointer;
  font-family: 'Tajawal', sans-serif; width: 100%; text-align: right;
}
.pub-mob-link:hover { background: #e8eaf6; color: #1a237e; }
/* grid 0fr → 1fr lets the sub-list grow to its real height smoothly (no fixed max-height) */
.pub-mob-sub { display: grid; grid-template-rows: 1fr; margin-bottom: .25rem; }
.pub-mob-sub-inner { min-height: 0; overflow: hidden; padding-inline-start: 1rem; display: flex; flex-direction: column; gap: .15rem; }
.pub-mob-sub-enter-active { transition: grid-template-rows .3s cubic-bezier(.2, .8, .3, 1), opacity .25s ease-out, margin .3s; }
.pub-mob-sub-leave-active { transition: grid-template-rows .22s ease-in, opacity .18s ease-in, margin .22s; }
.pub-mob-sub-enter-from, .pub-mob-sub-leave-to { grid-template-rows: 0fr; opacity: 0; margin-bottom: 0; }
.pub-mob-sub-enter-active .pub-mob-sub-link {
  animation: pub-mob-item-in .3s cubic-bezier(.2, .8, .3, 1) both;
  animation-delay: calc(50ms + var(--i, 0) * 50ms);
}
@keyframes pub-mob-item-in { from { opacity: 0; transform: translateX(12px); } to { opacity: 1; transform: none; } }
.pub-mob-enter-active { transition: opacity .22s ease-out, transform .25s cubic-bezier(.2, .8, .3, 1); }
.pub-mob-leave-active { transition: opacity .15s ease-in, transform .15s ease-in; }
.pub-mob-enter-from, .pub-mob-leave-to { opacity: 0; transform: translateY(-8px); }
.pub-mob-sub-link { padding: .45rem .875rem; color: #6b7280; font-size: .84rem; text-decoration: none; border-radius: 7px; font-weight: 600; }
.pub-mob-sub-link:hover { background: #e8eaf6; color: #1a237e; }
.pub-mob-cta { width: 100%; justify-content: center; margin-top: .75rem; border-radius: 9px; padding: .65rem 1.5rem; }

.pub-nb-actions { display: flex; align-items: center; gap: .9rem; flex-shrink: 0; }
.pub-nb-notif { position: relative; display: flex; align-items: center; justify-content: center; width: 42px; height: 42px; border-radius: 50%; cursor: pointer; color: #9aa1ad; transition: background .2s; }
.pub-nb-notif:hover { background: #f3f4f6; }
.pub-nb-notif-badge {
  position: absolute; top: 2px; inset-inline-end: 2px;
  background: #dc2626; color: #fff; font-size: .62rem; font-weight: 800;
  min-width: 16px; height: 16px; border-radius: 50%; display: flex; align-items: center; justify-content: center;
  padding: 0 3px; border: 2px solid #fff;
}
.pub-notif-dropdown { min-width: 300px; max-width: 340px; max-height: 380px; overflow-y: auto; padding: .4rem; }
.pub-notif-empty { padding: 1.5rem 1rem; text-align: center; font-size: .82rem; color: #9ca3af; }
.pub-notif-item {
  display: block; width: 100%; text-align: right; background: none; border: none; cursor: pointer;
  font-family: inherit; padding: .65rem .875rem; border-radius: 8px; margin-bottom: .15rem; transition: background .15s;
}
.pub-notif-item:hover { background: #f3f4f6; }
.pub-notif-item.unread { background: #eef2ff; }
.pub-notif-item.unread:hover { background: #e0e7ff; }
.pub-notif-item p { margin: 0 0 .25rem; font-size: .82rem; font-weight: 600; color: #1f2937; line-height: 1.5; white-space: normal; }
.pub-notif-item span { font-size: .72rem; color: #9ca3af; }
.pub-nb-user { display: flex; align-items: center; gap: .6rem; position: relative; cursor: pointer; padding: .3rem .5rem; border-radius: 9px; transition: background .2s; }
.pub-nb-user:hover { background: #f3f4f6; }
.pub-nb-avatar { width: 46px; height: 46px; border-radius: 50%; background: #00006e; color: #fff; display: flex; align-items: center; justify-content: center; font-size: 1.05rem; font-weight: 700; flex-shrink: 0; }
.pub-nb-name { font-size: .8rem; font-weight: 700; color: #0d1b4b; max-width: 120px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.pub-nb-logout { background: transparent; border: 1.5px solid #e5e7eb; border-radius: 7px; padding: .3rem .75rem; font-size: .75rem; color: #6b7280; cursor: pointer; font-family: inherit; transition: all .2s; }
.pub-nb-logout:hover { border-color: #c62828; color: #c62828; }

.pub-user-dropdown { min-width: 200px; padding: .4rem; }
.pub-dd-header { padding: .5rem .875rem .6rem; font-size: .8rem; font-weight: 800; color: #0d1b4b; border-bottom: 1px solid #e5e7eb; margin-bottom: .35rem; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.pub-dd-btn { display: flex; align-items: center; gap: .55rem; width: 100%; background: none; border: none; cursor: pointer; font-family: inherit; text-align: right; }
.pub-dd-btn.pub-dd-danger { color: #c62828; }
.pub-dd-btn.pub-dd-danger:hover { background: #fce4ec; color: #c62828; }

.pub-mob-actions { margin-top: .75rem; width: 100%; }
.pub-mob-user-wrap { margin-top: .5rem; border-top: 1px dashed #e5e7eb; padding-top: .5rem; display: flex; flex-direction: column; gap: .15rem; }
.pub-mob-user { display: flex; align-items: center; gap: .75rem; padding: .5rem .875rem; }
.pub-mob-user .pub-nb-name { max-width: none; flex: 1; font-size: .88rem; }

@media (prefers-reduced-motion: reduce) {
  .pub-dd-enter-active, .pub-dd-leave-active,
  .pub-mob-sub-enter-active, .pub-mob-sub-leave-active,
  .pub-mob-enter-active, .pub-mob-leave-active { transition: none; }
  .pub-dd-stagger .pub-dd-link, .pub-mob-sub-enter-active .pub-mob-sub-link, .pub-dd-stagger::before { animation: none; }
  .pub-nav-bar.anim, .pub-dd-stagger .pub-dd-link { transition: none; }
}

@media (max-width: 1100px) {
  .pub-header { top: -34px; }
  .pub-container { padding: 0 16px; }
  .pub-topbar-inner { height: 34px; gap: 1.1rem; font-size: .78rem; }
  .pub-nb-inner { height: 68px; }
  .pub-brand-logo { height: 58px; }
  .pub-nav-links { display: none; }
  .pub-hamburger { display: flex; }
  .pub-nb-actions { display: none; }
}
/* الجوالات الصغيرة (320px): الإيميل + الهاتف + 3 أيقونات تحتاج ~350px فكانت بتعمل تمرير أفقي لكل الصفحات */
@media (max-width: 380px) {
  .pub-container { padding: 0 12px; }
  .pub-topbar-inner { gap: .6rem; font-size: .72rem; }
  .pub-tb-item { gap: .3rem; }
  .pub-tb-item svg { width: 13px; height: 13px; }
  .pub-tb-social { gap: .2rem; }
  .pub-tb-soc { width: 22px; height: 22px; }
  .pub-brand { flex-shrink: 1; min-width: 0; gap: .5rem; }
  .pub-brand-name { font-size: .85rem; white-space: normal; }
  .pub-brand-logo { height: 52px; }
}
</style>
