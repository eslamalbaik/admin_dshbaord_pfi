<script setup lang="ts">
import { ref, computed, watch } from 'vue'
import { useQuery, useMutation, useQueryClient } from '@tanstack/vue-query'
import api from '@/plugins/axios'
import CertificatePreviewDialog from '@/components/dialogs/CertificatePreviewDialog.vue'

definePage({ meta: { requiresAdmin: true } })

const queryClient = useQueryClient()

// ─── Tabs ───
const activeTab = ref(0)

// ═══════════════════════════════════════════════════════════════════════════
//  Tab 0: المقاولون — إنشاء شهادة عضوية
// ═══════════════════════════════════════════════════════════════════════════
const contractorPage = ref(1)
const contractorSearch = ref('')
const contractorStatus = ref<string | null>('active')

const statusOptions = [
  { value: null, title: 'الكل' },
  { value: 'active', title: 'نشط' },
  { value: 'pending', title: 'معلّق' },
  { value: 'expired', title: 'منتهي' },
  { value: 'suspended', title: 'موقوف' },
]

watch([contractorSearch, contractorStatus], () => contractorPage.value = 1)

const { data: contractorsData, isLoading: loadingContractors } = useQuery({
  queryKey: computed(() => ['membership-contractors', contractorPage.value, contractorSearch.value, contractorStatus.value]),
  queryFn: async () => {
    const params: Record<string, any> = {
      page: contractorPage.value,
      per_page: 15,
    }
    if (contractorSearch.value) params.search = contractorSearch.value
    if (contractorStatus.value) params.status = contractorStatus.value

    return (await api.get('/api/v1/contractors', { params })).data
  },
})

const contractors = computed(() => contractorsData.value?.items ?? contractorsData.value?.data ?? [])
const contractorsLastPage = computed(() => contractorsData.value?.meta?.last_page ?? contractorsData.value?.last_page ?? 1)

// ─── نافذة عرض الشهادة + حالة وصولها للمقاول (بدل فتح الرابط بتبويب جديد) ───
const previewOpen = ref(false)
const previewId = ref<number | null>(null)
function openPreview(id: number) {
  previewId.value = id
  previewOpen.value = true
}

// ─── إصدار شهادة ───
const isIssueOpen = ref(false)
const selectedContractor = ref<any>(null)
const issueNotes = ref('')
const issueError = ref('')
const issueAddress = ref('')
const issueDecisionNumber = ref('')
const issueDecisionDate = ref('')
const issueValidUntil = ref('')
const issueNameEn = ref('')
const issueAddressEn = ref('')
const issueIncludeEnglish = ref(true)
const loadingIssueDefaults = ref(false)

async function openIssueDialog(c: any) {
  // بدون reset تبقى isSuccess مرفوعة من إصدار سابق، فيفتح الحوار وزر
  // الإصدار معطّل ورسالة النجاح ظاهرة — ما بيخلّي المشرف يصدر مرة تانية
  issueMutation.reset()

  selectedContractor.value = c
  issueNotes.value = ''
  issueError.value = ''
  issueAddress.value = ''
  issueDecisionNumber.value = ''
  issueDecisionDate.value = ''
  issueValidUntil.value = ''
  issueNameEn.value = ''
  issueAddressEn.value = ''
  issueIncludeEnglish.value = true
  isIssueOpen.value = true

  loadingIssueDefaults.value = true
  try {
    const full = (await api.get(`/api/v1/contractors/${c.id}`)).data?.items
    issueAddress.value = full?.city || full?.address || 'غزة'
    issueDecisionNumber.value = full?.classification_decision_number || ''
    issueDecisionDate.value = full?.classification_decision_date?.slice(0, 10) || ''
    issueValidUntil.value = full?.active_membership?.expires_at?.slice(0, 10) || ''
    issueNameEn.value = full?.name_en || ''
    issueAddressEn.value = full?.address_en || ''
  } finally {
    loadingIssueDefaults.value = false
  }
}

const issueMutation = useMutation({
  mutationFn: async () => {
    return (await api.post('/api/v1/dashboard/certificate-requests/issue-membership', {
      contractor_id: selectedContractor.value.id,
      notes: issueNotes.value || undefined,
      address: issueAddress.value || undefined,
      decision_number: issueDecisionNumber.value || undefined,
      decision_date: issueDecisionDate.value || undefined,
      valid_until: issueValidUntil.value || undefined,
      include_english: issueNameEn.value ? issueIncludeEnglish.value : undefined,
      address_en: issueNameEn.value && issueIncludeEnglish.value ? (issueAddressEn.value || undefined) : undefined,
    })).data
  },
  onSuccess: (data: any) => {
    queryClient.invalidateQueries({ queryKey: ['issued-certificates'] })

    // الشهادة المولَّدة بانتظار التوقيع — بنفتح طلبها لتنزيلها ورفع الموقّعة (الموافقة النهائية)
    if (data?.items?.id) {
      isIssueOpen.value = false
      router.push({ path: '/certificate-requests', query: { id: data.items.id } })
    }
  },
  onError: (e: any) => {
    console.error('Issue error:', e, e.response?.data);
    const serverMessage = e?.response?.data?.message;
    const errors = e?.response?.data?.errors ? JSON.stringify(e.response.data.errors) : '';
    issueError.value = serverMessage ? `${serverMessage} ${errors}` : 'حدث خطأ أثناء إصدار الشهادة. راجع الكونسول.';
  },
})

// ═══════════════════════════════════════════════════════════════════════════
//  Tab 1: الشهادات الصادرة
// ═══════════════════════════════════════════════════════════════════════════
const certPage = ref(1)
const certSearch = ref('')
const certStatusFilter = ref<string | null>('issued')

const certStatusOptions = [
  { value: null, title: 'الكل' },
  { value: 'pending', title: 'قيد المراجعة' },
  { value: 'approved', title: 'موافق عليه' },
  { value: 'issued', title: 'تم الإصدار' },
  { value: 'rejected', title: 'مرفوض' },
]

const router = useRouter()

const certStatusColor: Record<string, string> = {
  pending: 'warning',
  approved: 'info',
  issued: 'success',
  rejected: 'error',
}

watch([certSearch, certStatusFilter], () => certPage.value = 1)

const { data: certsData, isLoading: loadingCerts } = useQuery({
  queryKey: computed(() => ['issued-certificates', certPage.value, certSearch.value, certStatusFilter.value]),
  queryFn: async () => {
    const params: Record<string, any> = {
      page: certPage.value,
      type: 'membership',
    }
    if (certStatusFilter.value) params.status = certStatusFilter.value
    if (certSearch.value) params.search = certSearch.value

    return (await api.get('/api/v1/dashboard/certificate-requests', { params })).data
  },
})

const certificates = computed(() => certsData.value?.items ?? [])
const certsLastPage = computed(() => certsData.value?.meta?.last_page ?? 1)

// ─── حذف شهادة صادرة ───
const isDeleteOpen = ref(false)
const certToDelete = ref<any>(null)

function openDeleteDialog(cert: any) {
  certToDelete.value = cert
  isDeleteOpen.value = true
}

const deleteMutation = useMutation({
  mutationFn: async () => {
    return (await api.delete(`/api/v1/dashboard/certificate-requests/${certToDelete.value.id}`)).data
  },
  onSuccess: () => {
    queryClient.invalidateQueries({ queryKey: ['issued-certificates'] })
    isDeleteOpen.value = false
    certToDelete.value = null
  },
})

// ─── تحديد متعدد + حذف جماعي ───
const selectedIds = ref<number[]>([])

// التحديد مربوط بالصفحة المعروضة، فأي تغيير في الفلترة أو الصفحة يلغيه
watch([certPage, certSearch, certStatusFilter], () => selectedIds.value = [])

const allSelected = computed(() =>
  certificates.value.length > 0 && selectedIds.value.length === certificates.value.length)

const someSelected = computed(() =>
  selectedIds.value.length > 0 && !allSelected.value)

function toggleSelectAll() {
  selectedIds.value = allSelected.value ? [] : certificates.value.map((r: any) => r.id)
}

const isBulkDeleteOpen = ref(false)
const bulkDeleteError = ref('')

const bulkDeleteMutation = useMutation({
  mutationFn: async () => {
    return (await api.post('/api/v1/dashboard/certificate-requests/bulk-delete', {
      ids: selectedIds.value,
    })).data
  },
  onSuccess: () => {
    queryClient.invalidateQueries({ queryKey: ['issued-certificates'] })
    selectedIds.value = []
    isBulkDeleteOpen.value = false
    bulkDeleteError.value = ''
  },
  onError: (e: any) => {
    bulkDeleteError.value = e?.response?.data?.message ?? 'تعذّر حذف الشهادات المحددة.'
  },
})

function copySerial(serial: string) {
  navigator.clipboard?.writeText(serial)
}

// ─── إعادة إصدار شهادة قائمة (نفس الرقم التسلسلي) ───
const regeneratingId = ref<number | null>(null)
const regenerateError = ref('')

const regenerateMutation = useMutation({
  mutationFn: async (id: number) => {
    return (await api.post(`/api/v1/dashboard/certificate-requests/${id}/regenerate`, {})).data
  },
  onMutate: (id: number) => {
    regeneratingId.value = id
    regenerateError.value = ''
  },
  onSuccess: (data: any) => {
    queryClient.invalidateQueries({ queryKey: ['issued-certificates'] })

    queryClient.invalidateQueries({ queryKey: ['certificate-request'] })
    if (data?.items?.id)
      router.push({ path: '/certificate-requests', query: { id: data.items.id } })
  },
  onError: (e: any) => {
    regenerateError.value = e?.response?.data?.message ?? 'تعذّرت إعادة إصدار الشهادة.'
  },
  onSettled: () => {
    regeneratingId.value = null
  },
})

// ─── إلغاء شهادة / التراجع عن الإلغاء (بسبب إلزامي، ويُسجَّل بسجل التدقيق) ───
const revokeTarget = ref<any | null>(null)
const revokeReason = ref('')
const revokeError = ref('')

function openRevokeDialog(cert: any) {
  revokeTarget.value = cert
  revokeReason.value = ''
  revokeError.value = ''
}

const revokeMutation = useMutation({
  mutationFn: async () => {
    const t = revokeTarget.value
    const action = t.is_revoked ? 'reinstate' : 'revoke'

    return (await api.post(`/api/v1/dashboard/certificate-requests/${t.id}/${action}`, { reason: revokeReason.value })).data
  },
  onSuccess: () => {
    queryClient.invalidateQueries({ queryKey: ['issued-certificates'] })
    revokeTarget.value = null
  },
  onError: (e: any) => {
    revokeError.value = e?.response?.data?.message ?? 'تعذّر تنفيذ العملية.'
  },
})

// ─── تصدير CSV ───
const isExporting = ref(false)

function exportCsv() {
  isExporting.value = true
  try {
    const rows = certificates.value.map((r: any) => ({
      '#': r.id,
      'المقاول': r.contractor ?? '',
      'رقم العضوية': r.membership_number ?? '',
      'الحالة': r.status_label ?? r.status,
      'تاريخ الطلب': fmtDate(r.request_date),
      'تاريخ الإصدار': fmtDate(r.issue_date),
    }))

    if (!rows.length) { isExporting.value = false; return }

    const headers = Object.keys(rows[0])
    const csvContent = '\uFEFF' + [
      headers.join(','),
      ...rows.map((row: any) =>
        headers.map(h => `"${String(row[h]).replace(/"/g, '""')}"`).join(',')
      ),
    ].join('\n')

    const blob = new Blob([csvContent], { type: 'text/csv;charset=utf-8;' })
    const link = document.createElement('a')
    link.href = URL.createObjectURL(blob)
    link.download = `شهادات_العضوية_${new Date().toISOString().slice(0, 10)}.csv`
    link.click()
    URL.revokeObjectURL(link.href)
  } finally {
    isExporting.value = false
  }
}

// ─── Helpers ───
function fmtDate(d: string | null) {
  if (!d) return '—'
  return new Date(d).toLocaleDateString('ar-EG-u-nu-latn', { year: 'numeric', month: 'short', day: 'numeric' })
}

const contractorStatusColor: Record<string, string> = {
  active: 'success',
  pending: 'warning',
  expired: 'error',
  suspended: 'error',
}

const contractorStatusLabel: Record<string, string> = {
  active: 'نشط',
  pending: 'معلّق',
  expired: 'منتهي',
  suspended: 'موقوف',
}
</script>

<template>
  <div>
    <div class="mb-6">
      <h1 class="text-h4 font-weight-bold">شهادة العضوية</h1>
      <p class="text-body-2 text-medium-emphasis mb-0">
        إصدار شهادات العضوية للمقاولين وعرض الشهادات الصادرة
      </p>
    </div>

    <VCard>
      <VCardText class="pb-0">
        <VTabs v-model="activeTab">
          <VTab>
            <VIcon icon="tabler-users" class="me-2" size="18" />
            المقاولون
          </VTab>
          <VTab>
            <VIcon icon="tabler-certificate" class="me-2" size="18" />
            الشهادات الصادرة
          </VTab>
        </VTabs>
      </VCardText>
      <VDivider />

      <!-- ═══ Tab 0: المقاولون ═══ -->
      <VCardText v-if="activeTab === 0">
        <VRow dense class="mb-4">
          <VCol cols="12" md="6">
            <VTextField
              v-model="contractorSearch"
              label="بحث باسم المقاول أو رقم العضوية"
              prepend-inner-icon="tabler-search"
              density="compact"
              clearable
            />
          </VCol>
          <VCol cols="12" md="6">
            <VSelect
              v-model="contractorStatus"
              :items="statusOptions"
              label="حالة المقاول"
              density="compact"
              clearable
            />
          </VCol>
        </VRow>

        <VProgressLinear v-if="loadingContractors" indeterminate color="primary" />

        <VAlert v-else-if="contractors.length === 0" type="info" variant="tonal" class="mb-4">
          لا يوجد مقاولون مطابقون لمعايير البحث.
        </VAlert>

        <VTable v-else class="border rounded">
          <thead>
            <tr>
              <th>#</th>
              <th>اسم المقاول</th>
              <th>رقم العضوية</th>
              <th>التصنيف</th>
              <th>الحالة</th>
              <th class="text-center">إجراء</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="c in contractors" :key="c.id">
              <td class="text-caption">{{ c.id }}</td>
              <td class="font-weight-medium">{{ c.name }}</td>
              <td>{{ c.membership_number ?? '—' }}</td>
              <td>
                <VChip v-if="c.classification" size="x-small" color="primary" variant="tonal">
                  {{ c.classification }}
                </VChip>
                <span v-else class="text-medium-emphasis">—</span>
              </td>
              <td>
                <VChip
                  size="x-small"
                  :color="contractorStatusColor[c.status] ?? 'secondary'"
                >
                  {{ contractorStatusLabel[c.status] ?? c.status }}
                </VChip>
              </td>
              <td class="text-center">
                <VBtn v-if="$can('services.membership_certificates', 'create')"
                  color="success"
                  size="small"
                  variant="tonal"
                  prepend-icon="tabler-certificate"
                  @click="openIssueDialog(c)"
                >
                  إنشاء شهادة
                </VBtn>
              </td>
            </tr>
          </tbody>
        </VTable>

        <div v-if="contractorsLastPage > 1" class="d-flex justify-center mt-4">
          <VPagination v-model="contractorPage" :length="contractorsLastPage" :total-visible="$vuetify.display.xs ? 5 : 7" />
        </div>
      </VCardText>

      <!-- ═══ Tab 1: الشهادات الصادرة ═══ -->
      <VCardText v-else>
        <VRow dense class="mb-4">
          <VCol cols="12" md="5">
            <VTextField
              v-model="certSearch"
              label="بحث باسم المقاول أو رقم العضوية"
              prepend-inner-icon="tabler-search"
              density="compact"
              clearable
            />
          </VCol>
          <VCol cols="12" md="4">
            <VSelect
              v-model="certStatusFilter"
              :items="certStatusOptions"
              label="الحالة"
              density="compact"
              clearable
            />
          </VCol>
          <VCol cols="12" md="3" class="d-flex align-center">
            <VBtn
              color="success"
              variant="tonal"
              prepend-icon="tabler-file-export"
              :loading="isExporting"
              :disabled="certificates.length === 0"
              block
              @click="exportCsv"
            >
              تصدير CSV
            </VBtn>
          </VCol>
        </VRow>

        <VAlert
          v-if="selectedIds.length"
          type="info"
          variant="tonal"
          density="compact"
          class="mb-4 d-flex align-center"
        >
          <div class="d-flex align-center justify-space-between flex-wrap gap-2 w-100">
            <span>تم تحديد {{ selectedIds.length }} شهادة</span>
            <div class="d-flex gap-2">
              <VBtn size="small" variant="text" @click="selectedIds = []">
                إلغاء التحديد
              </VBtn>
              <VBtn v-if="$can('services.membership_certificates', 'delete')"
                size="small"
                color="error"
                variant="tonal"
                prepend-icon="tabler-trash"
                @click="isBulkDeleteOpen = true"
              >
                حذف المحدد
              </VBtn>
            </div>
          </div>
        </VAlert>

        <VAlert v-if="regenerateError" type="error" variant="tonal" density="compact" class="mb-4">
          {{ regenerateError }}
        </VAlert>

        <VProgressLinear v-if="loadingCerts" indeterminate color="primary" />

        <VAlert v-else-if="certificates.length === 0" type="info" variant="tonal">
          لا توجد شهادات عضوية مطابقة.
        </VAlert>

        <VTable v-else class="border rounded">
          <thead>
            <tr>
              <th style="width:48px">
                <VCheckboxBtn
                  :model-value="allSelected"
                  :indeterminate="someSelected"
                  density="compact"
                  @click="toggleSelectAll"
                />
              </th>
              <th>#</th>
              <th>المقاول</th>
              <th>رقم العضوية</th>
              <th>الرقم التسلسلي</th>
              <th>الحالة</th>
              <th>تاريخ الطلب</th>
              <th>تاريخ الإصدار</th>
              <th class="text-center">الشهادة</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="r in certificates" :key="r.id">
              <td>
                <VCheckboxBtn v-model="selectedIds" :value="r.id" density="compact" />
              </td>
              <td class="text-caption">{{ r.id }}</td>
              <td class="font-weight-medium">{{ r.contractor ?? '—' }}</td>
              <td>{{ r.membership_number ?? '—' }}</td>
              <td class="text-caption" dir="ltr" style="font-family: monospace; white-space: nowrap;">
                {{ r.serial_number ?? '—' }}
                <VBtn
                  v-if="r.serial_number"
                  icon="tabler-copy"
                  size="x-small"
                  variant="text"
                  title="نسخ الرقم التسلسلي"
                  @click="copySerial(r.serial_number)"
                />
              </td>
              <td>
                <VChip size="x-small" :color="certStatusColor[r.status] ?? 'secondary'">
                  {{ r.status_label ?? r.status }}
                </VChip>
                <VChip v-if="r.is_revoked" size="x-small" color="error" class="ms-1">ملغاة</VChip>
                <VChip v-else-if="r.verification_state === 'expired'" size="x-small" color="warning" variant="tonal" class="ms-1">منتهية</VChip>
              </td>
              <td class="text-body-2">{{ fmtDate(r.request_date) }}</td>
              <td class="text-body-2">{{ fmtDate(r.issue_date) }}</td>
              <td class="text-center">
                <VBtn
                  v-if="r.awaiting_signature"
                  size="x-small"
                  variant="tonal"
                  color="warning"
                  prepend-icon="tabler-signature"
                  @click="router.push({ path: '/certificate-requests', query: { id: r.id } })"
                >
                  توقيع ورفع
                </VBtn>
                <VTooltip v-else-if="r.certificate_url" text="عرض الشهادة وحالة وصولها" location="top">
                  <template #activator="{ props }">
                    <VBtn
                      v-bind="props"
                      icon="tabler-eye"
                      size="x-small"
                      variant="text"
                      color="success"
                      @click="openPreview(r.id)"
                    />
                  </template>
                </VTooltip>
                <VTooltip v-if="r.certificate_url && !r.awaiting_signature" :text="r.viewed_at ? 'فتحها المقاول' : 'لم يفتحها المقاول بعد'" location="top">
                  <template #activator="{ props }">
                    <VIcon
                      v-bind="props"
                      :icon="r.viewed_at ? 'tabler-checks' : 'tabler-check'"
                      :color="r.viewed_at ? 'info' : 'secondary'"
                      size="18"
                      class="mx-1"
                    />
                  </template>
                </VTooltip>
                <VChip v-else-if="!r.awaiting_signature" size="x-small" color="warning" variant="tonal">
                  لم تُصدر بعد
                </VChip>
                <VTooltip text="إعادة توليد الشهادة بنفس الرقم — بترجع بانتظار التوقيع" location="top">
                  <template #activator="{ props }">
                    <VBtn v-if="$can('services.membership_certificates', 'update')"
                      v-bind="props"
                      icon="tabler-refresh"
                      size="x-small"
                      variant="text"
                      color="primary"
                      :loading="regeneratingId === r.id"
                      :disabled="regeneratingId !== null"
                      @click="regenerateMutation.mutate(r.id)"
                    />
                  </template>
                </VTooltip>
                <VTooltip v-if="r.serial_number" :text="r.is_revoked ? 'التراجع عن الإلغاء' : 'إلغاء الشهادة'" location="top">
                  <template #activator="{ props }">
                    <VBtn v-if="$can('services.membership_certificates', 'update')"
                      v-bind="props"
                      :icon="r.is_revoked ? 'tabler-rotate-clockwise-2' : 'tabler-ban'"
                      size="x-small"
                      variant="text"
                      :color="r.is_revoked ? 'success' : 'warning'"
                      @click="openRevokeDialog(r)"
                    />
                  </template>
                </VTooltip>
                <VTooltip text="حذف الشهادة" location="top">
                  <template #activator="{ props }">
                    <VBtn v-if="$can('services.membership_certificates', 'delete')"
                      v-bind="props"
                      icon="tabler-trash"
                      size="x-small"
                      variant="text"
                      color="error"
                      @click="openDeleteDialog(r)"
                    />
                  </template>
                </VTooltip>
              </td>
            </tr>
          </tbody>
        </VTable>

        <div v-if="certsLastPage > 1" class="d-flex justify-center mt-4">
          <VPagination v-model="certPage" :length="certsLastPage" :total-visible="$vuetify.display.xs ? 5 : 7" />
        </div>
      </VCardText>
    </VCard>

    <!-- ═══ حوار إلغاء شهادة / التراجع عن الإلغاء ═══ -->
    <VDialog :model-value="!!revokeTarget" max-width="480" @update:model-value="revokeTarget = null">
      <VCard v-if="revokeTarget">
        <VCardTitle class="pt-4">
          {{ revokeTarget.is_revoked ? 'التراجع عن إلغاء الشهادة' : 'إلغاء الشهادة' }}
        </VCardTitle>
        <VCardText>
          <p class="mb-3 text-body-2">
            الشهادة <b dir="ltr">{{ revokeTarget.serial_number }}</b> — {{ revokeTarget.contractor }}.
            {{ revokeTarget.is_revoked ? 'ستعود صفحة التحقق العامة لعرضها حسب تاريخ انتهائها.' : 'ستظهر "ملغاة" فوراً في صفحة التحقق العامة.' }}
          </p>
          <VTextarea v-model="revokeReason" label="السبب (إلزامي)" rows="2" auto-grow />
          <VAlert v-if="revokeError" type="error" variant="tonal" density="compact" class="mt-2">{{ revokeError }}</VAlert>
        </VCardText>
        <VCardActions>
          <VSpacer />
          <VBtn variant="text" @click="revokeTarget = null">إغلاق</VBtn>
          <VBtn
            :color="revokeTarget.is_revoked ? 'success' : 'warning'"
            :loading="revokeMutation.isPending.value"
            :disabled="!revokeReason.trim()"
            @click="revokeMutation.mutate()"
          >
            تأكيد
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>

    <!-- ═══ حوار إصدار شهادة عضوية ═══ -->
    <VDialog v-model="isIssueOpen" max-width="520">
      <VCard v-if="selectedContractor">
        <VCardItem>
          <VCardTitle class="d-flex align-center gap-2">
            <VIcon icon="tabler-certificate" color="success" />
            إصدار شهادة عضوية
          </VCardTitle>
          <VCardSubtitle>
            بتتولّد شهادة عضوية PDF وبتضل بانتظار التوقيع — ما بتوصل المقاول لحتى ترفعها موقّعة وتعمل موافقة نهائية.
          </VCardSubtitle>
        </VCardItem>

        <VCardText>
          <VAlert type="info" variant="tonal" class="mb-4">
            <div class="d-flex flex-column gap-1">
              <div><strong>المقاول:</strong> {{ selectedContractor.name }}</div>
              <div><strong>رقم العضوية:</strong> {{ selectedContractor.membership_number ?? '—' }}</div>
              <div v-if="selectedContractor.classification">
                <strong>التصنيف:</strong> {{ selectedContractor.classification }}
              </div>
            </div>
          </VAlert>

          <VTextField
            v-model="issueAddress"
            label="عنوان الشركة"
            dir="rtl"
            class="mb-4"
            :loading="loadingIssueDefaults"
            placeholder="غزة"
          />

          <VRow dense class="mb-4">
            <VCol cols="6">
              <VTextField
                v-model="issueDecisionNumber"
                label="رقم قرار التصنيف"
                dir="rtl"
                :loading="loadingIssueDefaults"
                placeholder="مثال: 04/2022"
              />
            </VCol>
            <VCol cols="6">
              <VTextField
                v-model="issueDecisionDate"
                label="تاريخ قرار التصنيف"
                type="date"
                :loading="loadingIssueDefaults"
              />
            </VCol>
          </VRow>

          <VTextField
            v-model="issueValidUntil"
            label="سارية المفعول حتى"
            type="date"
            class="mt-4"
            :loading="loadingIssueDefaults"
            hint="افتراضياً آخر عضوية للمقاول (31/12 من سنة العضوية) — عدّله إذا لزم"
            persistent-hint
          />

          <CertificateEnglishFields
            class="mt-6"
            v-model:include="issueIncludeEnglish"
            v-model:address-en="issueAddressEn"
            :contractor-id="selectedContractor.id"
            :name-en="issueNameEn"
            :loading="loadingIssueDefaults"
          />

          <VTextarea
            v-model="issueNotes"
            label="ملاحظات (اختياري)"
            rows="2"
            dir="rtl"
            placeholder="مثال: صادرة بطلب خاص من الإدارة"
          />

          <VAlert v-if="issueError" type="error" variant="tonal" class="mt-3">
            {{ issueError }}
          </VAlert>

          <VAlert v-if="issueMutation.isSuccess?.value" type="success" variant="tonal" class="mt-3">
            تم إصدار الشهادة بنجاح! يمكنك تحميلها من تبويب "الشهادات الصادرة".
          </VAlert>
        </VCardText>

        <VCardActions>
          <VSpacer />
          <VBtn variant="text" @click="isIssueOpen = false">إلغاء</VBtn>
          <VBtn
            color="success"
            :loading="issueMutation.isPending?.value"
            :disabled="issueMutation.isSuccess?.value"
            prepend-icon="tabler-certificate"
            @click="issueMutation.mutate()"
          >
            إصدار الشهادة
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>

    <!-- ═══ حوار تأكيد حذف شهادة ═══ -->
    <VDialog v-model="isDeleteOpen" max-width="420">
      <VCard v-if="certToDelete">
        <VCardItem>
          <VCardTitle class="d-flex align-center gap-2">
            <VIcon icon="tabler-alert-triangle" color="error" />
            حذف الشهادة
          </VCardTitle>
        </VCardItem>

        <VCardText>
          هل أنت متأكد من حذف شهادة عضوية <strong>{{ certToDelete.contractor }}</strong>؟
          سيتم حذف ملف الشهادة نهائياً ولا يمكن التراجع عن هذا الإجراء.

          <VAlert v-if="deleteMutation.isError?.value" type="error" variant="tonal" class="mt-3">
            حدث خطأ أثناء حذف الشهادة.
          </VAlert>
        </VCardText>

        <VCardActions>
          <VSpacer />
          <VBtn variant="text" @click="isDeleteOpen = false">إلغاء</VBtn>
          <VBtn
            color="error"
            :loading="deleteMutation.isPending?.value"
            prepend-icon="tabler-trash"
            @click="deleteMutation.mutate()"
          >
            حذف نهائياً
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>

    <!-- ═══ حوار تأكيد الحذف الجماعي ═══ -->
    <VDialog v-model="isBulkDeleteOpen" max-width="440">
      <VCard>
        <VCardItem>
          <VCardTitle class="d-flex align-center gap-2">
            <VIcon icon="tabler-alert-triangle" color="error" />
            حذف {{ selectedIds.length }} شهادة
          </VCardTitle>
        </VCardItem>

        <VCardText>
          سيتم حذف <strong>{{ selectedIds.length }}</strong> شهادة وملفاتها نهائياً،
          ولا يمكن التراجع عن هذا الإجراء.

          <VAlert v-if="bulkDeleteError" type="error" variant="tonal" class="mt-3">
            {{ bulkDeleteError }}
          </VAlert>
        </VCardText>

        <VCardActions>
          <VSpacer />
          <VBtn variant="text" @click="isBulkDeleteOpen = false">إلغاء</VBtn>
          <VBtn
            color="error"
            :loading="bulkDeleteMutation.isPending?.value"
            prepend-icon="tabler-trash"
            @click="bulkDeleteMutation.mutate()"
          >
            حذف نهائياً
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>

    <CertificatePreviewDialog
      v-model="previewOpen"
      :request-id="previewId"
    />
  </div>
</template>
