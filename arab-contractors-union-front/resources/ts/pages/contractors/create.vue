<script setup lang="ts">
import api from '@/plugins/axios'
import { UPLOAD_TIMEOUT_MS, describeRequestError } from '@/utils/requestError'
import { contractorDocumentLabels } from '@/utils/contractorDocuments'
import { contractorRules, invalidFormatFields, vNumeric, yesterday } from '@/utils/contractorValidation'
import { displayPhone } from '@/utils/dialCodes'
import PhoneInput from '@/components/PhoneInput.vue'
import type { ContractorDocumentKey } from '@/utils/contractorDocuments'
import { useRouter } from 'vue-router'
import { useDisplay } from 'vuetify'

definePage({ meta: { requiresAdmin: true, adminOnly: true } })

const router = useRouter()
const { smAndDown } = useDisplay()
const step = ref(1)
const loading = ref(false)
const uploadProgress = ref(0)
const errorMsg = ref('')
// مقاول محفوظ مسبقاً بنفس البيانات — غالباً من محاولة سابقة انحفظت على الخادم مع إن
// المتصفح ما استلم الرد (انتهت المهلة أو انقطع النت أثناء الرفع)، فالمحاولة الثانية
// بتطلع "القيمة مستخدمة مسبقاً" على الجوال والبريد والرخصة.
const existingContractor = ref<{ id: number, name: string, membership_number: string } | null>(null)

const isNewMembership = ref(true)
const nextMembershipNumber = ref('')

const fetchNextMembership = async () => {
  try {
    const { data } = await api.get('/api/v1/contractors/next-membership-number')
    // الاستجابة الموحدة الجديدة تضع البيانات تحت items — مع دعم الشكل القديم احتياطاً
    nextMembershipNumber.value = data.items?.next_membership_number ?? data.next_membership_number
    if (isNewMembership.value) {
      form.value.membership_number = nextMembershipNumber.value
    }
  } catch (err) {
    console.error('Failed to fetch next membership number', err)
  }
}

onMounted(() => {
  fetchNextMembership()
  fetchCatalog()
  fetchGovernorates()
})

watch(isNewMembership, (newVal) => {
  if (newVal) {
    form.value.membership_number = nextMembershipNumber.value
  } else {
    form.value.membership_number = ''
  }
})

const validationErrors = ref<Record<string, string[]>>({})

const form = ref({
  // Step 1: معلومات العضوية والتأسيس
  membership_number: '',
  commercial_register: '',
  name: '',
  name_en: '',
  address_en: '',
  capital: '',
  registration_date: '',
  // عضو قديم بننقله للنظام: آخر سنة دفع فيها بتحدد حالته (أقدم من السنة الحالية = منتهية)
  is_existing_member: false,
  last_membership_year: '' as string | number,
  legal_form: '',
  company_purposes: '',

  // Step 2: بيانات الإدارة والشركاء
  owner_name: '',
  partners: [] as string[],
  authorized_person: '',
  authorized_person_id_number: '',
  authorized_person_phone: '',
  authorized_person_whatsapp: '',

  // Step 3: العنوان وبيانات الاتصال (خانة جوال المقاول انشالت — جوال المفوض بيكفي)
  fax: '',
  email: '',
  governorate_id: null as number | null,
  city_id: null as number | null,
  district: '',
  address: '',
  building: '',
  floor: '',
  specialties: [
    { field_lk_type: null as number | null, specialization_lk_type: null as number | null, classification: '' }
  ] as Array<{ field_lk_type: number | null, specialization_lk_type: number | null, classification: string }>,
  established_date: '',
  license_number: '',
  classification: '',

  // Step 4: الوثائق والمستندات المطلوبة
  lease_or_ownership_contract: null as File | null,
  company_approval_letter: null as File | null,
  municipal_license: null as File | null,
  company_register: null as File | null,
  cr_file: null as File | null, // السجل التجاري
  articles_of_association: null as File | null,
  internal_bylaws: null as File | null,
  bank_dealing_letter: null as File | null,
  secretary_contract: null as File | null,
  full_time_engineer_certificate: null as File | null,
  accountant_certificate_or_contract: null as File | null,
  partners_ids: null as File | null,
  authorization_letter: null as File | null,
  notes: '',
})

watch(() => form.value.governorate_id, () => {
  form.value.city_id = null
})

const newPartnerName = ref('')

const addPartner = () => {
  const name = newPartnerName.value.trim()
  if (name && contractorRules.personName(name) === true) {
    if (!form.value.partners) {
      form.value.partners = []
    }
    if (!form.value.partners.includes(name)) {
      form.value.partners.push(name)
    }
    newPartnerName.value = ''
  }
}

const removePartner = (index: number) => {
  form.value.partners.splice(index, 1)
}

const addSpecialty = () => {
  form.value.specialties.push({ field_lk_type: null, specialization_lk_type: null, classification: '' })
}

const removeSpecialtyDialog = ref(false)
const removingSpecialtyIndex = ref<number | null>(null)

const confirmRemoveSpecialty = (index: number) => {
  removingSpecialtyIndex.value = index
  removeSpecialtyDialog.value = true
}

const removeSpecialty = () => {
  if (removingSpecialtyIndex.value !== null && form.value.specialties.length > 1)
    form.value.specialties.splice(removingSpecialtyIndex.value, 1)
  removeSpecialtyDialog.value = false
  removingSpecialtyIndex.value = null
}

// المجالات/الاختصاصات/الدرجات وربط المحافظات-المدن تُجلب من الخادم (مصدر واحد REQ-01 #6،
// بدل تكرار القوائم هنا ثابتة يدوياً كما كان سابقاً).
const fieldOptions = ref<Array<{ title: string, value: number }>>([])
const specializationOptions = ref<Array<{ title: string, value: number }>>([])
const fieldSpecializations = ref<Record<number, number[]>>({})
const gradeOptions = ref<Array<{ title: string, value: string }>>([])
const topTierFields = ref<number[]>([])
// التصنيف العام (contractors.classification) = أعلى درجة بين التخصصات، يشتقّه الخادم عند الحفظ
// (Contractor::deriveOverallClassification). الحقل يُعرض محسوباً، ويبقى يدوياً فقط لو تعذّر
// الاشتقاق (لا تخصصات، أو درجة ناقصة) — نفس شرط الخادم.
const overallGradeOptions = ref<Array<{ title: string, value: string }>>([])
const gradeLevels = ref<Record<string, number>>({})
const overallByGrade = ref<Record<string, string>>({})

const derivedClassification = computed(() => {
  const specs = form.value.specialties
  if (!specs.length || specs.some(s => gradeLevels.value[s.classification] === undefined))
    return null
  const best = specs.reduce((a, b) => gradeLevels.value[b.classification] < gradeLevels.value[a.classification] ? b : a)

  return overallByGrade.value[best.classification] ?? null
})

watch(derivedClassification, v => {
  if (v)
    form.value.classification = v
}, { immediate: true })

const specializationOptionsFor = (fieldLkType: number | null) => {
  if (!fieldLkType || !fieldSpecializations.value[fieldLkType])
    return specializationOptions.value
  const allowed = fieldSpecializations.value[fieldLkType]
  return specializationOptions.value.filter(s => allowed.includes(s.value))
}

const gradeOptionsFor = (fieldLkType: number | null) =>
  topTierFields.value.includes(fieldLkType as number) ? gradeOptions.value : gradeOptions.value.filter(g => g.value !== 'اولى أ')

const governorates = ref<Array<{ id: number, name: string, cities: Array<{ id: number, name: string }> }>>([])
const citiesForGovernorate = (governorateId: number | null) =>
  governorates.value.find(g => g.id === governorateId)?.cities ?? []


// قيود رفع المستندات (TASK-16 #2) — تُجلب من الخادم لأن السقف الحقيقي هو
// upload_max_filesize في ini لا رقم ثابت هنا؛ رقم ثابت يفارق الخادم بصمت.
const uploadLimits = ref({ max_file_kb: 0, max_file_mb: 0, max_post_mb: 0, allowed_extensions: [] as string[] })

const fileHint = computed(() => uploadLimits.value.max_file_mb
  ? `الحد الأقصى ${uploadLimits.value.max_file_mb} ميجابايت للملف — الصيغ المسموحة: ${uploadLimits.value.allowed_extensions.join('، ')}`
  : '')

// الرفض هنا قبل بدء الرفع هو ما يمنع انتظار رفع ملف سيُرفض أصلاً (TASK-16 #3):
// المتصفح يرسل الجسم كاملاً ثم يُسقطه PHP، فالتحقق بعد الوصول لا يوفّر الانتظار.
const fileSizeRule = (v: any) => {
  const max = uploadLimits.value.max_file_kb
  if (!max) return true
  const files = Array.isArray(v) ? v : (v ? [v] : [])
  const tooBig = files.find((f: any) => f instanceof File && f.size / 1024 > max)
  return tooBig
    ? `حجم الملف ${(tooBig.size / 1024 / 1024).toFixed(1)} ميجابايت — يتجاوز الحد الأقصى ${uploadLimits.value.max_file_mb} ميجابايت.`
    : true
}

const totalAttachmentsMb = computed(() => {
  const vals = Object.values(form.value).filter((v: any) => v instanceof File) as File[]
  return vals.reduce((sum, f) => sum + f.size, 0) / 1024 / 1024
})

const attachmentsTooLarge = computed(() =>
  !!uploadLimits.value.max_post_mb && totalAttachmentsMb.value > uploadLimits.value.max_post_mb)

const fetchCatalog = async () => {
  try {
    const { data } = await api.get('/api/v1/app/specialties-catalog')
    const items = data.items ?? data
    fieldOptions.value = (items.fields ?? []).map((f: any) => ({ title: f.name, value: f.id }))
    specializationOptions.value = (items.specializations ?? []).map((s: any) => ({ title: s.name, value: s.id }))
    fieldSpecializations.value = items.field_specializations ?? {}
    gradeOptions.value = (items.grades ?? []).map((g: any) => ({ title: g.label, value: g.value }))
    topTierFields.value = (items.grades ?? []).find((g: any) => g.eligible_fields)?.eligible_fields ?? []
    overallGradeOptions.value = (items.overall_grades ?? []).map((g: any) => ({ title: g.label, value: g.value }))
    gradeLevels.value = Object.fromEntries((items.grades ?? []).filter((g: any) => g.level != null).map((g: any) => [g.value, g.level]))
    overallByGrade.value = items.overall_by_grade ?? {}
    if (items.upload_limits) uploadLimits.value = items.upload_limits
  } catch (err) {
    console.error('Failed to fetch specialties catalog', err)
  }
}

const fetchGovernorates = async () => {
  try {
    const { data } = await api.get('/api/v1/app/governorates')
    governorates.value = (data.items ?? data).governorates ?? []
  } catch (err) {
    console.error('Failed to fetch governorates', err)
  }
}

// ── الخطوات ─────────────────────────────────────────────────────────────
const steps = [
  { title: 'العضوية والتأسيس', subtitle: 'رقم العضوية وبيانات المنشأة', icon: 'tabler-id-badge-2' },
  { title: 'الإدارة والشركاء', subtitle: 'صاحب المنشأة والمفوض بالتوقيع', icon: 'tabler-users' },
  { title: 'العنوان والاتصال', subtitle: 'التواصل والعنوان والمجالات', icon: 'tabler-map-pin' },
  { title: 'الوثائق والمراجعة', subtitle: 'رفع المستندات ومراجعة الطلب', icon: 'tabler-file-upload' },
]

// ترتيب عرض المستندات كما كان بالفورم السابق — العناوين من المصدر الموحّد contractorDocumentLabels.
const documentKeys: ContractorDocumentKey[] = [
  'cr_file', 'company_register', 'municipal_license', 'bank_dealing_letter',
  'articles_of_association', 'internal_bylaws', 'lease_or_ownership_contract', 'partners_ids',
  'authorization_letter', 'company_approval_letter', 'full_time_engineer_certificate',
  'accountant_certificate_or_contract', 'secretary_contract',
]

const formDocs = form.value as unknown as Record<string, File | File[] | null | undefined>
const hasFile = (key: string) => {
  const v = formDocs[key]
  return Array.isArray(v) ? v.length > 0 : v instanceof File
}
const docFileName = (key: string) => {
  const v = formDocs[key]
  const f = Array.isArray(v) ? v[0] : v
  return f instanceof File ? f.name : ''
}
const uploadedDocsCount = computed(() => documentKeys.filter(k => hasFile(k)).length)

// أي خطوة يتبع لها كل حقل — لإرجاع المستخدم للخطوة الصحيحة عند خطأ من الخادم
// ولتعليم الخطوة بعلامة خطأ في الشريط.
const STEP_FIELDS: Record<number, string[]> = {
  1: ['membership_number', 'commercial_register', 'name', 'name_en', 'address_en', 'capital', 'registration_date', 'is_existing_member', 'last_membership_year', 'legal_form', 'company_purposes'],
  2: ['owner_name', 'partners', 'authorized_person', 'authorized_person_id_number', 'authorized_person_phone', 'authorized_person_whatsapp'],
  3: ['fax', 'email', 'governorate_id', 'city_id', 'district', 'address', 'building', 'floor', 'license_number', 'established_date', 'classification', 'specialties'],
}
const stepOfField = (key: string) =>
  Number(Object.keys(STEP_FIELDS).find(s => STEP_FIELDS[Number(s)].includes(key)) ?? 4)

const stepHasServerError = (s: number) =>
  Object.keys(validationErrors.value).some(k => stepOfField(k) === s)

const filled = (v: any) => v !== null && v !== undefined && String(v).trim() !== ''
const membershipValid = (v: string) => /^[0-9]+(_g)?$/.test(v ?? '') && Number.parseInt(v) >= 1
const currentYear = new Date().getFullYear()
const lastMembershipYearValid = (v: string | number) =>
  /^[0-9]{4}$/.test(String(v ?? '').trim()) && Number(v) >= 1990 && Number(v) <= currentYear

// الحقول التي يرفض الخادم الحفظ بدونها — لا ننتقل للخطوة التالية قبل تعبئتها لأن الحفظ
// سيفشل حتماً. باقي الحقول المعلّمة بـ* تُظهر رسالتها تحت الحقل دون أن تمنع الانتقال،
// كما كان السلوك سابقاً.
const blockingMissing = (s: number): string[] => {
  const f = form.value
  const missing: string[] = []
  if (s === 1) {
    if (!filled(f.name)) missing.push('اسم طالب الانتساب')
    if (!membershipValid(f.membership_number)) missing.push('رقم العضوية')
    if (f.is_existing_member && !lastMembershipYearValid(f.last_membership_year)) missing.push('آخر سنة عضوية')
  }
  if (s === 2 && !filled(f.authorized_person_phone)) missing.push('رقم جوال المفوض')
  // خانات اختيارية لكن معبّأة بصيغة خاطئة (حروف بخانة أرقام، هوية ليست 9 أرقام...) — الخادم سيرفضها
  missing.push(...invalidFormatFields(f, s))

  return missing
}

// نسبة اكتمال الحقول المعلّمة بـ* في كل خطوة — تغذي حالة الشريط ومؤشر التقدّم.
const starredChecks = computed<Record<number, boolean[]>>(() => {
  const f = form.value
  return {
    1: [filled(f.name), membershipValid(f.membership_number)],
    2: [filled(f.authorized_person_phone)],
    3: [
      f.specialties.every(sp => !!sp.field_lk_type && !!sp.specialization_lk_type && !!sp.classification),
    ],
    4: documentKeys.map(k => hasFile(k)),
  }
})

const overallProgress = computed(() => {
  const all = Object.values(starredChecks.value).flat()
  return all.length ? Math.round(all.filter(Boolean).length / all.length * 100) : 0
})

const maxReached = ref(1)

const stepState = (s: number): 'current' | 'error' | 'done' | 'partial' | 'upcoming' => {
  if (stepHasServerError(s)) return s === step.value ? 'current' : 'error'
  if (s === step.value) return 'current'
  if (s > maxReached.value) return 'upcoming'
  return starredChecks.value[s].every(Boolean) ? 'done' : 'partial'
}

const formRef = ref()
const stepNotice = ref('')

const scrollToTop = () => window.scrollTo({ top: 0, behavior: 'smooth' })

const scrollToFirstError = () => nextTick(() => {
  document.querySelector('.contractor-wizard .v-input--error')
    ?.scrollIntoView({ behavior: 'smooth', block: 'center' })
})

// ينقل للخطوة المطلوبة؛ عند التقدّم للأمام يتوقف عند أول خطوة ناقصة الحقول الإلزامية.
const goToStep = async (target: number) => {
  if (target === step.value) return
  if (target > step.value) {
    await formRef.value?.validate()
    for (let s = step.value; s < target; s++) {
      const missing = blockingMissing(s)
      if (missing.length) {
        stepNotice.value = `أكمل أو صحّح هذه الحقول قبل المتابعة: ${missing.join('، ')}`
        if (s !== step.value) step.value = s
        await nextTick()
        await formRef.value?.validate()
        scrollToFirstError()
        return
      }
    }
  }
  stepNotice.value = ''
  step.value = target
  maxReached.value = Math.max(maxReached.value, target)
  scrollToTop()
}

const nextStep = () => { if (step.value < 4) goToStep(step.value + 1) }
const prevStep = () => { if (step.value > 1) goToStep(step.value - 1) }

const handleSave = async () => {
  // goToStep يفحص من الخطوة الحالية للأمام فقط، فخطأ بخطوة سابقة كان يمنع الحفظ بصمت —
  // نقفز مباشرة لأول خطوة فيها خانة ناقصة أو خاطئة ونعرض السبب.
  const badStep = [1, 2, 3].find(s => blockingMissing(s).length)
  if (badStep) {
    stepNotice.value = `أكمل أو صحّح هذه الحقول قبل الحفظ: ${blockingMissing(badStep).join('، ')}`
    step.value = badStep
    await nextTick()
    await formRef.value?.validate()
    scrollToFirstError()
    return
  }
  stepNotice.value = ''
  await submit()
}

// ملخص المراجعة قبل الحفظ
const governorateName = computed(() => governorates.value.find(g => g.id === form.value.governorate_id)?.name ?? '')

// ─── اقتراح الاسم والعنوان بالإنجليزي (لشهادة العضوية الإنجليزية) ───────────
// الاقتراح نقل حرفي/ترجمة من السيرفر — بيتعبّى بالخانة والأدمن بيراجعه قبل الحفظ
const englishSuggested = ref({ name: false, address: false })
const suggestingEnglish = ref(false)

const arabicAddressForEnglish = () => {
  const city = citiesForGovernorate(form.value.governorate_id).find(c => c.id === form.value.city_id)?.name
  const parts = [city || governorateName.value, form.value.district, form.value.address].filter(Boolean)

  return [...new Set(parts)].join(' - ')
}

async function suggestEnglish(onlyEmpty = false) {
  const wantName = !!form.value.name && (!onlyEmpty || !form.value.name_en)
  const address = arabicAddressForEnglish()
  const wantAddress = !!address && (!onlyEmpty || !form.value.address_en)
  if (!wantName && !wantAddress)
    return

  suggestingEnglish.value = true
  try {
    const { data } = await api.post('/api/v1/dashboard/contractors/english-suggest', {
      name: wantName ? form.value.name : undefined,
      address: wantAddress ? address : undefined,
    })
    const s = data.items ?? {}
    if (wantName && s.name_en) {
      form.value.name_en = s.name_en
      englishSuggested.value.name = true
    }
    if (wantAddress && s.address_en) {
      form.value.address_en = s.address_en
      englishSuggested.value.address = true
    }
  }
  catch {}
  finally {
    suggestingEnglish.value = false
  }
}
const cityName = computed(() => citiesForGovernorate(form.value.governorate_id).find(c => c.id === form.value.city_id)?.name ?? '')
const reviewItems = computed(() => [
  { step: 1, label: 'اسم المنشأة', value: form.value.name },
  { step: 1, label: 'رقم العضوية', value: form.value.membership_number },
  { step: 1, label: 'السجل التجاري', value: form.value.commercial_register },
  {
    step: 1,
    label: 'العضوية',
    value: form.value.is_existing_member
      ? `عضو قديم — آخر عضوية ${form.value.last_membership_year} (${Number(form.value.last_membership_year) >= currentYear ? 'فعّالة' : 'منتهية'})`
      : 'عضو جديد',
  },
  { step: 2, label: 'المفوض بالتوقيع', value: form.value.authorized_person },
  { step: 2, label: 'عدد الشركاء', value: form.value.partners.length ? String(form.value.partners.length) : '' },
  { step: 2, label: 'جوال المفوض', value: displayPhone(form.value.authorized_person_phone), ltr: true },
  { step: 3, label: 'العنوان', value: [governorateName.value, cityName.value, form.value.district].filter(Boolean).join(' - ') },
  { step: 3, label: 'عدد المجالات', value: String(form.value.specialties.filter(sp => sp.field_lk_type).length) },
])

// بيدوّر على مقاول محفوظ بنفس السجل التجاري أو رقم الرخصة أو البريد اللي بالفورم
const findSavedContractor = async () => {
  const f = form.value
  const keys = [f.commercial_register, f.license_number, f.email].map(v => String(v ?? '').trim()).filter(Boolean)
  for (const search of keys) {
    try {
      const { data } = await api.get('/api/v1/contractors', { params: { search, per_page: 20 } })
      const rows: any[] = Array.isArray(data?.items) ? data.items : (data?.data ?? [])
      const match = rows.find(c =>
        (f.commercial_register && String(c.commercial_register) === String(f.commercial_register))
        || (f.license_number && String(c.license_number) === String(f.license_number))
        || (f.email && String(c.email ?? '').toLowerCase() === String(f.email).toLowerCase()))
      if (match)
        return { id: match.id, name: match.name, membership_number: match.membership_number }
    }
    catch {
      return null
    }
  }

  return null
}

const submit = async () => {
  // فحص المجموع قبل أي رفع (TASK-16 #3): المتصفح يرفع الجسم كاملاً ثم يُسقطه PHP
  // لتجاوزه post_max_size — فبدون هذا الفحص ينتظر المستخدم رفع كل الملفات ثم يفشل.
  if (attachmentsTooLarge.value) {
    errorMsg.value = `مجموع أحجام المرفقات ${totalAttachmentsMb.value.toFixed(1)} ميجابايت `
      + `ويتجاوز الحد الأقصى ${uploadLimits.value.max_post_mb} ميجابايت للطلب الواحد. `
      + 'يرجى تقليل حجم بعض الملفات قبل الحفظ.'
    step.value = 4
    scrollToTop()

    return
  }

  loading.value = true
  uploadProgress.value = 0
  errorMsg.value = ''
  existingContractor.value = null
  validationErrors.value = {}
  try {
    const fd = new FormData()
    Object.entries(form.value).forEach(([k, v]) => {
      if (k === 'is_existing_member') {
        fd.append(k, v ? '1' : '0')
        return
      }
      if (k === 'last_membership_year' && !form.value.is_existing_member)
        return
      // VFileInput يُعيد [] (وليس null) عند تفريغ حقل الملف — بدون هذا الفحص كان
      // يُرسَل مصفوفة فارغة كقيمة للحقل فيرفضها الخادم بخطأ "يجب أن يكون ملفاً" (REQ-01 #4)
      if (Array.isArray(v) && v.length === 0 && k !== 'partners' && k !== 'specialties')
        return
      // حقل ملف رُفع ثم أُزيل (زر X) يصير undefined لا null — كان يمرّ من الفحص فيُرسَل
      // كنص "undefined" حرفياً فيرفضه الخادم ("يجب أن يكون ملفاً") ويتعذّر حفظ المقاول.
      if (v != null && v !== '') {
        if (k === 'partners' && Array.isArray(v)) {
          if (v.length > 0) fd.append(k, v.join(','))
        } else if (k === 'specialties' && Array.isArray(v)) {
          fd.append(k, JSON.stringify(v))
        } else {
          fd.append(k, v as any)
        }
      }
    })
    await api.post('/api/v1/contractors', fd, {
      headers: { 'Content-Type': 'multipart/form-data' },
      timeout: UPLOAD_TIMEOUT_MS,
      onUploadProgress: e => {
        uploadProgress.value = e.total ? Math.round((e.loaded / e.total) * 100) : 0
      },
    })
    router.push({ name: 'contractors' })
  }
  catch (err: any) {
    // 413 = أسقط PHP جسم الطلب لتجاوزه post_max_size؛ رسالة الخادم تشرح الحد
    // بدقة، والرسالة العامة هنا كانت تُخفي أن السبب هو الحجم لا المدخلات (TASK-16 #3).
    if (err?.response?.status === 413) {
      errorMsg.value = err?.response?.data?.message
        || 'حجم المرفقات يتجاوز الحد الأقصى المسموح به. يرجى تقليل حجم الملفات أو رفعها على دفعات.'
      step.value = 4
      scrollToTop()

      return
    }

    // ما وصل رد واضح (مهلة/انقطاع/5xx) أو الخادم رفض قيم مكررة: نتأكد إذا المقاول
    // انحفظ فعلاً من هالمحاولة أو من محاولة قبلها قبل ما نعرض فشل.
    const status = err?.response?.status
    if (!err?.response || status >= 500 || status === 422) {
      const saved = await findSavedContractor()
      if (saved && status !== 422) {
        router.push({ name: 'contractors-edit-id', params: { id: saved.id } })

        return
      }
      if (saved) {
        existingContractor.value = saved
        errorMsg.value = `هذا المقاول مسجّل مسبقاً باسم «${saved.name}» (رقم العضوية ${saved.membership_number}) — `
          + 'غالباً انحفظ من المحاولة السابقة مع إن الصفحة ما استلمت الرد. افتح ملفه وكمّل منه بدل التسجيل مرة ثانية.'
        scrollToTop()

        return
      }
    }

    errorMsg.value = describeRequestError(err, 'فشل تسجيل المقاول. يرجى التحقق من المدخلات.')

    const errors = err?.response?.data?.errors
    if (errors) {
      validationErrors.value = errors
      // الانتقال لأول خطوة فيها خطأ
      step.value = Math.min(...Object.keys(errors).map(stepOfField))
    }
    scrollToTop()
  }
  finally {
    loading.value = false
  }
}
</script>

<template>
  <div class="contractor-wizard">
    <!-- العنوان -->
    <div class="d-flex align-start justify-space-between flex-wrap gap-4 mb-6">
      <div>
        <h1 class="text-h4 font-weight-bold mb-1">
          تسجيل مقاول جديد
        </h1>
        <p class="text-body-1 text-medium-emphasis mb-0">
          عبّئ بيانات طلب الانتساب على أربع خطوات، ثم أرفق الوثائق وراجع الطلب قبل الحفظ.
        </p>
      </div>
      <VBtn
        variant="tonal"
        prepend-icon="tabler-list"
        :to="{ name: 'contractors' }"
      >
        قائمة المقاولين
      </VBtn>
    </div>

    <ContractorWizardStepper
      :steps="steps"
      :step="step"
      :max-reached="maxReached"
      :step-state="stepState"
      @go="goToStep"
    />

    <VAlert
      v-if="errorMsg"
      type="error"
      variant="tonal"
      class="mb-4"
      closable
      @click:close="errorMsg = ''"
    >
      {{ errorMsg }}
      <div
        v-if="existingContractor"
        class="mt-2"
      >
        <VBtn
          size="small"
          color="error"
          variant="elevated"
          prepend-icon="tabler-edit"
          :to="{ name: 'contractors-edit-id', params: { id: existingContractor.id } }"
        >
          فتح ملف المقاول
        </VBtn>
      </div>
    </VAlert>
    <VAlert
      v-if="stepNotice"
      type="warning"
      variant="tonal"
      class="mb-4"
      closable
      @click:close="stepNotice = ''"
    >
      {{ stepNotice }}
    </VAlert>

    <VForm
      ref="formRef"
      validate-on="blur lazy"
      @submit.prevent
    >
      <!-- Step 1: معلومات العضوية والتأسيس -->
      <VCard v-if="step === 1">
        <VCardText class="pa-6">
          <div class="section-head">
            <VAvatar
              color="primary"
              variant="tonal"
              size="36"
              rounded
            >
              <VIcon
                icon="tabler-id-badge-2"
                size="20"
              />
            </VAvatar>
            <div>
              <h2>معلومات العضوية</h2>
              <p>رقم العضوية بالاتحاد وتاريخ التسجيل.</p>
            </div>
          </div>

          <div class="membership-box mb-8">
            <VRow>
              <VCol
                cols="12"
                md="5"
                class="d-flex align-center"
              >
                <VSwitch
                  v-model="isNewMembership"
                  color="primary"
                  hide-details
                  inset
                >
                  <template #label>
                    <div>
                      <div class="font-weight-medium text-high-emphasis">
                        عضوية جديدة
                      </div>
                      <div class="text-caption text-medium-emphasis">
                        يُولَّد الرقم تلقائياً — أطفئه لإدخال رقم عضوية قديم
                      </div>
                    </div>
                  </template>
                </VSwitch>
              </VCol>
              <VCol
                cols="12"
                sm="6"
                md="4"
              >
                <VTextField
                  v-model="form.membership_number"
                  label="رقم العضوية بالاتحاد *"
                  :readonly="isNewMembership"
                  :placeholder="isNewMembership ? 'جاري التوليد...' : 'مثال: 184_g'"
                  :prepend-inner-icon="isNewMembership ? 'tabler-lock' : 'tabler-pencil'"
                  :hint="isNewMembership ? 'مولّد تلقائياً' : 'الصيغة: رقم ثم _g (مثال 184_g)'"
                  persistent-hint
                  :error-messages="validationErrors.membership_number"
                  :rules="[
                    v => !!v || 'رقم العضوية مطلوب',
                    v => {
                      // كل الأرقام بصيغة _g — الرقم بدون لاحقة يُكمَل تلقائياً في الخادم
                      if (/^[0-9]+(_g)?$/.test(v)) return parseInt(v) >= 1 || 'رقم العضوية يجب أن يكون 1 أو أكثر'
                      return 'صيغة غير صحيحة (مثال: 184_g)'
                    }
                  ]"
                />
              </VCol>
              <VCol
                cols="12"
                sm="6"
                md="3"
              >
                <VTextField
                  v-model="form.registration_date"
                  :rules="[contractorRules.beforeToday]"
                  label="تاريخ التسجيل"
                  type="date"
                  :max="yesterday()"
                  :error-messages="validationErrors.registration_date"
                />
              </VCol>
              <VCol
                cols="12"
                md="5"
                class="d-flex align-center"
              >
                <VCheckbox
                  v-model="form.is_existing_member"
                  color="primary"
                  hide-details
                >
                  <template #label>
                    <div>
                      <div class="font-weight-medium text-high-emphasis">
                        عضو قديم إله عضوية سابقة
                      </div>
                      <div class="text-caption text-medium-emphasis">
                        اتركه فاضي للعضو الجديد جداً
                      </div>
                    </div>
                  </template>
                </VCheckbox>
              </VCol>
              <VCol
                v-if="form.is_existing_member"
                cols="12"
                sm="6"
                md="4"
              >
                <VTextField
                  v-model="form.last_membership_year"
                  label="آخر سنة عضوية مدفوعة *"
                  type="number"
                  :min="1990"
                  :max="currentYear"
                  :placeholder="String(currentYear - 1)"
                  :hint="lastMembershipYearValid(form.last_membership_year)
                    ? (Number(form.last_membership_year) >= currentYear ? 'رح تنحفظ عضويته فعّالة لـ 31/12' : 'رح تنحفظ عضويته منتهية')
                    : 'السنة اللي آخر مرة دفع فيها رسوم العضوية'"
                  persistent-hint
                  :error-messages="validationErrors.last_membership_year"
                  :rules="[
                    v => lastMembershipYearValid(v) || `أدخل سنة بين 1990 و ${currentYear}`,
                  ]"
                />
              </VCol>
            </VRow>
          </div>

          <div class="section-head">
            <VAvatar
              color="primary"
              variant="tonal"
              size="36"
              rounded
            >
              <VIcon
                icon="tabler-building"
                size="20"
              />
            </VAvatar>
            <div>
              <h2>بيانات المنشأة</h2>
              <p>الاسم الرسمي والسجل التجاري والشكل القانوني.</p>
            </div>
          </div>
          <VRow>
            <VCol
              cols="12"
              md="8"
            >
              <VTextField
                v-model="form.name"
                label="اسم طالب الانتساب (الشركة / المؤسسة) *"
                :rules="[v => !!v || 'اسم طالب الانتساب مطلوب']"
                :error-messages="validationErrors.name"
              />
            </VCol>
            <VCol
              cols="12"
              class="d-flex align-center gap-3 flex-wrap"
            >
              <span class="text-body-2 text-medium-emphasis">الاسم والعنوان بالإنجليزي (للشهادة الإنجليزية):</span>
              <VBtn
                size="small"
                variant="tonal"
                color="primary"
                prepend-icon="tabler-language"
                :loading="suggestingEnglish"
                :disabled="!form.name"
                @click="suggestEnglish(false)"
              >
                اقتراح تلقائي بالإنجليزي
              </VBtn>
            </VCol>
            <VCol
              cols="12"
              md="6"
            >
              <VTextField
                v-model="form.name_en"
                label="اسم الشركة بالإنجليزي"
                placeholder="Company name in English"
                dir="ltr"
                :hint="englishSuggested.name ? 'اقتراح تلقائي — راجعه وعدّله قبل الحفظ' : 'بينطبع على النسخة الإنجليزية من شهادة العضوية'"
                persistent-hint
                @update:model-value="englishSuggested.name = false"
                :rules="[v => !v || /^[A-Za-z0-9 .,&'()\/\-]+$/.test(v) || 'حروف إنجليزية وأرقام فقط']"
                :error-messages="validationErrors.name_en"
              />
            </VCol>
            <VCol
              cols="12"
              md="6"
            >
              <VTextField
                v-model="form.address_en"
                label="العنوان بالإنجليزي"
                placeholder="e.g. Gaza - Al-Rimal"
                dir="ltr"
                :hint="englishSuggested.address ? 'اقتراح تلقائي من المدينة والحي والشارع — راجعه' : 'العنوان على الشهادة الإنجليزية'"
                persistent-hint
                @update:model-value="englishSuggested.address = false"
                :rules="[v => !v || /^[A-Za-z0-9 .,&'()\/\-#]+$/.test(v) || 'حروف إنجليزية وأرقام فقط']"
                :error-messages="validationErrors.address_en"
              />
            </VCol>
            <VCol
              cols="12"
              md="4"
            >
              <VTextField
                v-model="form.commercial_register"
                v-numeric
                label="رقم السجل التجاري"
                inputmode="numeric"
                maxlength="9"
                :error-messages="validationErrors.commercial_register"
                :rules="[
                  v => !v || /^[0-9]{9}$/.test(v) || 'يجب أن يتكون من 9 أرقام بالضبط'
                ]"
              />
            </VCol>
            <VCol
              cols="12"
              md="6"
            >
              <VTextField
                v-model="form.legal_form"
                label="الشكل القانوني للشركة"
                placeholder="مثال: مساهمة، تضامن، إلخ"
                :error-messages="validationErrors.legal_form"
              />
            </VCol>
            <VCol
              cols="12"
              md="6"
            >
              <VTextField
                v-model="form.capital"
                v-numeric="'decimal'"
                inputmode="decimal"
                :rules="[contractorRules.capital]"
                label="رأس مال الشركة"
                :error-messages="validationErrors.capital"
              />
            </VCol>
            <VCol cols="12">
              <VTextarea
                v-model="form.company_purposes"
                label="غايات الشركة"
                rows="3"
                auto-grow
                :error-messages="validationErrors.company_purposes"
              />
            </VCol>
          </VRow>
        </VCardText>
      </VCard>

      <!-- Step 2: بيانات الإدارة والشركاء -->
      <VCard v-if="step === 2">
        <VCardText class="pa-6">
          <div class="section-head">
            <VAvatar
              color="primary"
              variant="tonal"
              size="36"
              rounded
            >
              <VIcon
                icon="tabler-user-check"
                size="20"
              />
            </VAvatar>
            <div>
              <h2>صاحب المنشأة والشركاء</h2>
              <p>أضف اسم كل شريك ثم اضغط «إضافة» أو Enter.</p>
            </div>
          </div>
          <VRow class="mb-6">
            <VCol
              cols="12"
              md="6"
            >
              <VTextField
                v-model="form.owner_name"
                maxlength="255"
                :rules="[contractorRules.personName]"
                label="اسم صاحب المنشأة"
                :error-messages="validationErrors.owner_name"
              />
            </VCol>
            <VCol
              cols="12"
              md="6"
            >
              <div class="d-flex align-start gap-2">
                <VTextField
                  v-model="newPartnerName"
                  :rules="[contractorRules.personName]"
                  label="اسم شريك"
                  placeholder="اكتب الاسم واضغط Enter"
                  :error-messages="validationErrors.partners"
                  @keydown.enter.prevent="addPartner"
                />
                <VBtn
                  color="primary"
                  variant="tonal"
                  height="48"
                  prepend-icon="tabler-plus"
                  :disabled="!newPartnerName.trim()"
                  @click="addPartner"
                >
                  إضافة
                </VBtn>
              </div>
            </VCol>
            <VCol cols="12">
              <div
                v-if="form.partners && form.partners.length > 0"
                class="d-flex flex-wrap gap-2"
              >
                <VChip
                  v-for="(partner, index) in form.partners"
                  :key="index"
                  closable
                  color="primary"
                  variant="tonal"
                  prepend-icon="tabler-user"
                  @click:close="removePartner(index)"
                >
                  {{ partner }}
                </VChip>
              </div>
              <div
                v-else
                class="empty-hint"
              >
                <VIcon
                  icon="tabler-user-plus"
                  size="18"
                />
                لم تُضف أي شريك بعد
              </div>
            </VCol>
          </VRow>

          <div class="section-head">
            <VAvatar
              color="primary"
              variant="tonal"
              size="36"
              rounded
            >
              <VIcon
                icon="tabler-signature"
                size="20"
              />
            </VAvatar>
            <div>
              <h2>المفوض بالتوقيع</h2>
              <p>الشخص المعتمد للتوقيع عن المنشأة وبيانات التواصل معه.</p>
            </div>
          </div>
          <VRow>
            <VCol
              cols="12"
              md="6"
            >
              <VTextField
                v-model="form.authorized_person"
                maxlength="255"
                :rules="[contractorRules.personName]"
                label="اسم المفوض بالتوقيع"
                :error-messages="validationErrors.authorized_person"
              />
            </VCol>
            <VCol
              cols="12"
              md="6"
            >
              <VTextField
                v-model="form.authorized_person_id_number"
                v-numeric
                maxlength="9"
                placeholder="9 أرقام"
                :rules="[contractorRules.idNumber]"
                label="رقم هوية المفوض"
                inputmode="numeric"
                :error-messages="validationErrors.authorized_person_id_number"
              />
            </VCol>
            <VCol
              cols="12"
              md="6"
            >
              <PhoneInput
                v-model="form.authorized_person_phone"
                label="رقم جوال المفوض *"
                required
                icon="tabler-phone"
                :error-messages="validationErrors.authorized_person_phone"
              />
            </VCol>
            <VCol
              cols="12"
              md="6"
            >
              <PhoneInput
                v-model="form.authorized_person_whatsapp"
                label="رقم الواتساب للمفوض"
                icon="tabler-brand-whatsapp"
                :error-messages="validationErrors.authorized_person_whatsapp"
              />
            </VCol>
          </VRow>
        </VCardText>
      </VCard>

      <!-- Step 3: العنوان وبيانات الاتصال -->
      <VCard v-if="step === 3">
        <VCardText class="pa-6">
          <div class="section-head">
            <VAvatar
              color="primary"
              variant="tonal"
              size="36"
              rounded
            >
              <VIcon
                icon="tabler-phone"
                size="20"
              />
            </VAvatar>
            <div>
              <h2>بيانات الاتصال</h2>
              <p>هاتف المنشأة وبريدها الإلكتروني — جوال المفوض بالتوقيع في الخطوة السابقة.</p>
            </div>
          </div>
          <VRow class="mb-6">
            <VCol
              cols="12"
              md="6"
            >
              <VTextField
                v-model="form.fax"
                v-numeric="'phone'"
                inputmode="tel"
                maxlength="16"
                :rules="[contractorRules.fax]"
                label="الهاتف / الفاكس"
                :error-messages="validationErrors.fax"
              />
            </VCol>
            <VCol
              cols="12"
              md="6"
            >
              <VTextField
                v-model="form.email"
                maxlength="255"
                :rules="[contractorRules.email]"
                label="البريد الإلكتروني"
                type="email"
                :error-messages="validationErrors.email"
              />
            </VCol>
          </VRow>

          <div class="section-head">
            <VAvatar
              color="primary"
              variant="tonal"
              size="36"
              rounded
            >
              <VIcon
                icon="tabler-map-pin"
                size="20"
              />
            </VAvatar>
            <div>
              <h2>العنوان</h2>
              <p>اختر المحافظة أولاً لتظهر مدنها.</p>
            </div>
          </div>
          <VRow class="mb-6">
            <VCol
              cols="12"
              sm="6"
              md="4"
            >
              <VSelect
                v-model="form.governorate_id"
                :items="governorates"
                item-title="name"
                item-value="id"
                label="المحافظة"
                :error-messages="validationErrors.governorate_id"
              />
            </VCol>
            <VCol
              cols="12"
              sm="6"
              md="4"
            >
              <VSelect
                v-model="form.city_id"
                :items="citiesForGovernorate(form.governorate_id)"
                item-title="name"
                item-value="id"
                label="المدينة"
                :disabled="!form.governorate_id"
                :error-messages="validationErrors.city_id"
              />
            </VCol>
            <VCol
              cols="12"
              md="4"
            >
              <VTextField
                v-model="form.district"
                label="الحي"
                :error-messages="validationErrors.district"
              />
            </VCol>
            <VCol
              cols="12"
              md="6"
            >
              <VTextField
                v-model="form.address"
                label="العنوان التفصيلي (الشارع)"
                :error-messages="validationErrors.address"
              />
            </VCol>
            <VCol
              cols="6"
              md="3"
            >
              <VTextField
                v-model="form.building"
                label="العمارة"
                :error-messages="validationErrors.building"
              />
            </VCol>
            <VCol
              cols="6"
              md="3"
            >
              <VTextField
                v-model="form.floor"
                label="الطابق"
                :error-messages="validationErrors.floor"
              />
            </VCol>
          </VRow>

          <div class="section-head">
            <VAvatar
              color="primary"
              variant="tonal"
              size="36"
              rounded
            >
              <VIcon
                icon="tabler-certificate"
                size="20"
              />
            </VAvatar>
            <div>
              <h2>الترخيص والتأسيس</h2>
              <p>رخصة البلدية وتاريخ التأسيس والتصنيف العام.</p>
            </div>
          </div>
          <VRow class="mb-6">
            <VCol
              cols="12"
              md="4"
            >
              <VTextField
                v-model="form.license_number"
                v-numeric
                label="رقم رخصة البلدية"
                inputmode="numeric"
                maxlength="5"
                :error-messages="validationErrors.license_number"
                :rules="[
                  v => !v || /^[0-9]{5}$/.test(v) || 'يجب أن يتكون من 5 أرقام بالضبط'
                ]"
              />
            </VCol>
            <VCol
              cols="12"
              md="4"
            >
              <VTextField
                v-model="form.established_date"
                label="تاريخ التأسيس"
                type="date"
                :error-messages="validationErrors.established_date"
                :rules="[contractorRules.notFuture]"
              />
            </VCol>
            <VCol
              cols="12"
              md="4"
            >
              <VSelect
                v-model="form.classification"
                :items="overallGradeOptions"
                item-title="title"
                item-value="value"
                label="التصنيف العام"
                :clearable="!derivedClassification"
                :readonly="!!derivedClassification"
                :hint="derivedClassification ? 'يُحسب تلقائياً من أعلى درجة بالتخصصات' : 'يُحسب تلقائياً بعد تحديد درجات التخصصات'"
                persistent-hint
                :error-messages="validationErrors.classification"
              />
            </VCol>
          </VRow>

          <!-- التخصصات والتصنيفات المتعددة -->
          <div class="section-head">
            <VAvatar
              color="primary"
              variant="tonal"
              size="36"
              rounded
            >
              <VIcon
                icon="tabler-category"
                size="20"
              />
            </VAvatar>
            <div>
              <h2>مجالات وتصنيفات المقاول</h2>
              <p>لكل مجال تخصص وتصنيف — أضف أكثر من مجال إذا لزم.</p>
            </div>
          </div>
          <div
            v-for="(spec, index) in form.specialties"
            :key="index"
            class="specialty-row"
          >
            <div class="d-flex align-center justify-space-between mb-3">
              <VChip
                size="small"
                color="primary"
                variant="tonal"
                label
              >
                المجال {{ index + 1 }}
              </VChip>
              <VBtn
                icon
                size="small"
                variant="text"
                color="error"
                :disabled="form.specialties.length <= 1"
                title="حذف هذا المجال"
                @click="confirmRemoveSpecialty(index)"
              >
                <VIcon icon="tabler-trash" />
              </VBtn>
            </div>
            <VRow>
              <VCol
                cols="12"
                md="4"
              >
                <VSelect
                  v-model="spec.field_lk_type"
                  :items="fieldOptions"
                  item-title="title"
                  item-value="value"
                  label="المجال *"
                  :rules="[v => !!v || 'المجال مطلوب']"
                  @update:model-value="spec.specialization_lk_type = null"
                />
              </VCol>
              <VCol
                cols="12"
                md="4"
              >
                <VSelect
                  v-model="spec.specialization_lk_type"
                  :items="specializationOptionsFor(spec.field_lk_type)"
                  item-title="title"
                  item-value="value"
                  label="التخصص *"
                  :rules="[v => !!v || 'التخصص مطلوب']"
                />
              </VCol>
              <VCol
                cols="12"
                md="4"
              >
                <VSelect
                  v-model="spec.classification"
                  :items="gradeOptionsFor(spec.field_lk_type)"
                  item-title="title"
                  item-value="value"
                  label="تصنيف المقاول لهذا المجال *"
                  :rules="[v => !!v || 'التصنيف مطلوب']"
                />
              </VCol>
            </VRow>
          </div>
          <VBtn
            prepend-icon="tabler-plus"
            variant="tonal"
            color="primary"
            @click="addSpecialty"
          >
            إضافة مجال/تصنيف آخر
          </VBtn>
          <VAlert
            v-if="validationErrors.specialties"
            type="error"
            variant="tonal"
            class="mt-4"
            density="compact"
          >
            {{ validationErrors.specialties[0] }}
          </VAlert>
        </VCardText>
      </VCard>

      <!-- Step 4: الوثائق والمستندات المطلوبة + المراجعة -->
      <template v-if="step === 4">
        <VCard class="mb-6">
          <VCardText class="pa-6">
            <div class="d-flex align-start justify-space-between flex-wrap gap-3 mb-2">
              <div class="section-head mb-0">
                <VAvatar
                  color="primary"
                  variant="tonal"
                  size="36"
                  rounded
                >
                  <VIcon
                    icon="tabler-files"
                    size="20"
                  />
                </VAvatar>
                <div>
                  <h2>الوثائق والمستندات المطلوبة</h2>
                  <p>PDF أو Word أو صور واضحة. {{ fileHint }}</p>
                </div>
              </div>
              <VChip
                :color="uploadedDocsCount === documentKeys.length ? 'success' : 'primary'"
                variant="tonal"
                label
                prepend-icon="tabler-paperclip"
              >
                تم إرفاق {{ uploadedDocsCount }} من {{ documentKeys.length }}
              </VChip>
            </div>
            <VProgressLinear
              :model-value="uploadedDocsCount / documentKeys.length * 100"
              :color="uploadedDocsCount === documentKeys.length ? 'success' : 'primary'"
              rounded
              height="6"
              class="mb-6"
            />

            <VRow>
              <VCol
                v-for="key in documentKeys"
                :key="key"
                cols="12"
                md="6"
              >
                <div
                  class="doc-tile"
                  :class="{ 'doc-tile--done': hasFile(key), 'doc-tile--error': validationErrors[key] }"
                >
                  <div class="doc-tile__head">
                    <VAvatar
                      :color="hasFile(key) ? 'success' : undefined"
                      variant="tonal"
                      size="36"
                      rounded
                    >
                      <VIcon
                        :icon="hasFile(key) ? 'tabler-circle-check' : 'tabler-file-text'"
                        size="20"
                      />
                    </VAvatar>
                    <div class="doc-tile__label">
                      {{ contractorDocumentLabels[key] }} <span class="text-error">*</span>
                      <div
                        v-if="hasFile(key)"
                        class="text-caption text-success text-truncate"
                      >
                        {{ docFileName(key) }}
                      </div>
                    </div>
                  </div>
                  <VFileInput
                    v-model="formDocs[key]"
                    :aria-label="contractorDocumentLabels[key]"
                    accept=".pdf,.doc,.docx,image/*"
                    density="compact"
                    prepend-icon=""
                    prepend-inner-icon="tabler-cloud-upload"
                    placeholder="اختر الملف أو اسحبه هنا"
                    persistent-placeholder
                    :color="hasFile(key) ? 'success' : 'primary'"
                    :error-messages="validationErrors[key]"
                    :rules="[v => !!v || 'هذا المستند مطلوب', fileSizeRule]"
                  />
                </div>
              </VCol>
            </VRow>

            <div
              v-if="uploadLimits.max_post_mb"
              class="text-body-2 mt-4"
              :class="attachmentsTooLarge ? 'text-error' : 'text-medium-emphasis'"
            >
              <VIcon
                :icon="attachmentsTooLarge ? 'tabler-alert-triangle' : 'tabler-database'"
                size="16"
              />
              مجموع المرفقات {{ totalAttachmentsMb.toFixed(1) }} من {{ uploadLimits.max_post_mb }} ميجابايت مسموحة للطلب الواحد
            </div>

            <VTextarea
              v-model="form.notes"
              label="ملاحظات إضافية للمراجعة"
              rows="3"
              auto-grow
              class="mt-6"
            />
          </VCardText>
        </VCard>

        <!-- ملخص المراجعة -->
        <VCard>
          <VCardText class="pa-6">
            <div class="section-head">
              <VAvatar
                color="primary"
                variant="tonal"
                size="36"
                rounded
              >
                <VIcon
                  icon="tabler-clipboard-check"
                  size="20"
                />
              </VAvatar>
              <div>
                <h2>مراجعة قبل الحفظ</h2>
                <p>تأكد من البيانات الأساسية — اضغط على أي خطوة لتعديلها.</p>
              </div>
            </div>
            <div class="review-grid">
              <div
                v-for="item in reviewItems"
                :key="item.label"
                class="review-item"
              >
                <div class="text-caption text-medium-emphasis">
                  {{ item.label }}
                </div>
                <div
                  class="text-body-1 font-weight-medium"
                  :class="{ 'text-disabled': !item.value }"
                  :dir="item.ltr && item.value ? 'ltr' : undefined"
                  :style="item.ltr ? 'text-align: end' : undefined"
                >
                  {{ item.value || 'غير مُدخل' }}
                </div>
                <VBtn
                  variant="text"
                  size="x-small"
                  color="primary"
                  class="review-edit"
                  @click="goToStep(item.step)"
                >
                  تعديل
                </VBtn>
              </div>
            </div>
          </VCardText>
        </VCard>
      </template>
    </VForm>

    <!-- شريط الأزرار السفلي الثابت -->
    <div class="wizard-actions">
      <VCard elevation="6">
        <VCardText class="d-flex align-center gap-3 py-3 px-4">
          <VBtn
            v-if="step > 1"
            variant="tonal"
            prepend-icon="tabler-arrow-right"
            @click="prevStep"
          >
            السابق
          </VBtn>
          <div class="flex-grow-1 wizard-progress">
            <template v-if="loading">
              <div class="d-flex justify-space-between text-caption mb-1">
                <span class="font-weight-medium">جاري رفع المرفقات وحفظ المقاول…</span>
                <span class="text-medium-emphasis">{{ uploadProgress }}%</span>
              </div>
              <VProgressLinear
                :model-value="uploadProgress"
                color="success"
                rounded
                height="6"
              />
            </template>
            <template v-else>
              <div class="d-flex justify-space-between text-caption mb-1">
                <span class="font-weight-medium">الخطوة {{ step }} من {{ steps.length }}</span>
                <span class="text-medium-emphasis">اكتمال الطلب {{ overallProgress }}%</span>
              </div>
              <VProgressLinear
                :model-value="overallProgress"
                color="primary"
                rounded
                height="6"
              />
            </template>
          </div>
          <VBtn
            v-if="step < steps.length"
            color="primary"
            append-icon="tabler-arrow-left"
            @click="nextStep"
          >
            التالي
          </VBtn>
          <VBtn
            v-else
            color="success"
            :loading="loading"
            prepend-icon="tabler-device-floppy"
            @click="handleSave"
          >
            {{ smAndDown ? 'حفظ' : 'حفظ وتسجيل المقاول' }}
          </VBtn>
        </VCardText>
      </VCard>
    </div>

    <!-- Confirm remove specialty dialog -->
    <VDialog
      v-model="removeSpecialtyDialog"
      max-width="400"
    >
      <VCard>
        <VCardTitle class="d-flex align-center gap-2">
          <VIcon
            icon="tabler-alert-triangle"
            color="error"
          />
          تأكيد الحذف
        </VCardTitle>
        <VCardText>
          هل أنت متأكد من حذف هذا المجال والتصنيف؟ لا يمكن التراجع عن هذا الإجراء.
        </VCardText>
        <VCardActions>
          <VSpacer />
          <VBtn
            variant="tonal"
            @click="removeSpecialtyDialog = false"
          >
            إلغاء
          </VBtn>
          <VBtn
            color="error"
            @click="removeSpecialty"
          >
            حذف
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>
  </div>
</template>

<style scoped src="@/views/contractors/contractor-wizard.css"></style>
