<script setup lang="ts">
import { watch, onUnmounted } from 'vue'
import { X } from 'lucide-vue-next'
import { APP_STORE_URL, PLAY_STORE_URL } from '@/utils/mobileApp'

// "دخول المقاول" على الكمبيوتر: الدخول من التطبيق، فنعرض المتجرين مع QR ليمسحه المقاول من موبايله
const props = defineProps<{ modelValue: boolean }>()
const emit = defineEmits<{ (e: 'update:modelValue', v: boolean): void }>()

const close = () => emit('update:modelValue', false)
const onKey = (e: KeyboardEvent) => { if (e.key === 'Escape') close() }

watch(() => props.modelValue, open => {
  if (open) window.addEventListener('keydown', onKey)
  else window.removeEventListener('keydown', onKey)
})
onUnmounted(() => window.removeEventListener('keydown', onKey))
</script>

<template>
  <Teleport to="body">
    <Transition name="pad">
      <div v-if="modelValue" class="pad-overlay" dir="rtl" @click.self="close">
        <div class="pad-card" role="dialog" aria-modal="true" aria-labelledby="pad-title">
          <button type="button" class="pad-close" aria-label="إغلاق" @click="close"><X :size="20" /></button>
          <h2 id="pad-title" class="pad-title">دخول المقاول من تطبيق الاتحاد</h2>
          <p class="pad-sub">حمّل التطبيق على موبايلك وسجّل دخولك منه. امسح الرمز بكاميرا الموبايل أو اضغط على زر المتجر.</p>

          <div class="pad-options">
            <div class="pad-option">
              <span class="pad-os">أندرويد</span>
              <img src="/images/landing/app/qr-play.svg" alt="رمز QR لتحميل التطبيق من Google Play" class="pad-qr" width="160" height="160">
              <a :href="PLAY_STORE_URL" class="pad-store" target="_blank" rel="noopener noreferrer" aria-label="Google Play">
                <svg width="26" height="28" viewBox="0 0 36 40" aria-hidden="true"><path d="M2 2l19 18L2 38c-.8-.4-1.2-1.2-1.2-2.2V4.2C.8 3.2 1.2 2.4 2 2z" fill="#2196f3" /><path d="M27.5 13.7L21 20 2 2c.3-.2.7-.2 1.1-.2.5 0 1 .1 1.4.4z" fill="#4caf50" /><path d="M27.5 26.3L4.5 37.8c-.4.3-.9.4-1.4.4-.4 0-.8 0-1.1-.2l19-18z" fill="#f44336" /><path d="M34 20c0 1-.5 1.9-1.4 2.4l-5.1 3.9L21 20l6.5-6.3 5.1 3.9c.9.5 1.4 1.4 1.4 2.4z" fill="#ffc107" /></svg>
                <span><small>حمل من</small>Google Play</span>
              </a>
            </div>

            <div class="pad-option">
              <span class="pad-os">آيفون</span>
              <img src="/images/landing/app/qr-appstore.svg" alt="رمز QR لتحميل التطبيق من App Store" class="pad-qr" width="160" height="160">
              <a :href="APP_STORE_URL" class="pad-store" target="_blank" rel="noopener noreferrer" aria-label="App Store">
                <svg width="24" height="28" viewBox="0 0 384 512" aria-hidden="true"><path fill="#fff" d="M318.7 268.7c-.2-36.7 16.4-64.4 50-84.8-18.8-26.9-47.2-41.7-84.7-44.6-35.5-2.8-74.3 20.7-88.5 20.7-15 0-49.4-19.7-76.4-19.7C63.3 141.2 4 184.8 4 273.5q0 39.3 14.4 81.2c12.8 36.7 59 126.7 107.2 125.2 25.2-.6 43-17.9 75.8-17.9 31.8 0 48.3 17.9 76.4 17.9 48.6-.7 90.4-82.5 102.6-119.3-65.2-30.7-61.7-90-61.7-91.9zm-56.6-164.2c27.3-32.4 24.8-61.9 24-72.5-24.1 1.4-52 16.4-67.9 34.9-17.5 19.8-27.8 44.3-25.6 71.9 26.1 2 49.9-11.4 69.5-34.3z" /></svg>
                <span><small>حمل من</small>App Store</span>
              </a>
            </div>
          </div>
        </div>
      </div>
    </Transition>
  </Teleport>
</template>

<style scoped>
.pad-overlay {
  position: fixed; inset: 0; z-index: 1000; display: flex; align-items: center; justify-content: center;
  padding: 16px; background: rgba(0, 0, 40, .55); font-family: 'Tajawal', 'Cairo', sans-serif;
}
.pad-card {
  position: relative; width: 100%; max-width: 520px; max-height: 100%; overflow-y: auto;
  background: #fff; border-radius: 18px; padding: 32px 28px 28px; text-align: center;
  box-shadow: 0 24px 60px rgba(0, 0, 60, .35);
}
.pad-close {
  position: absolute; top: 12px; inset-inline-start: 12px; width: 36px; height: 36px; border: 0; border-radius: 50%;
  display: flex; align-items: center; justify-content: center; background: #f1f2f6; color: #3a3f55; cursor: pointer;
  transition: background .2s;
}
.pad-close:hover { background: #e3e5ee; }
.pad-title { margin: 0 0 8px; font-size: 1.3rem; font-weight: 800; color: #00006e; }
.pad-sub { margin: 0 0 22px; font-size: .95rem; line-height: 1.8; color: #4a4f63; }
.pad-options { display: grid; grid-template-columns: 1fr 1fr; gap: 18px; }
.pad-option {
  display: flex; flex-direction: column; align-items: center; gap: 12px; padding: 18px 12px;
  border: 1px solid #e3e5ee; border-radius: 14px;
}
.pad-os { font-size: 1.05rem; font-weight: 800; color: #0b0b0f; }
.pad-qr { width: 160px; height: 160px; border-radius: 8px; }
.pad-store {
  display: inline-flex; align-items: center; gap: 10px; background: #000; color: #fff; border-radius: 10px;
  padding: 8px 16px; direction: ltr; text-decoration: none;
}
.pad-store span { display: flex; flex-direction: column; font-size: 15px; font-weight: 600; line-height: 1.2; text-align: right; }
.pad-store small { font-size: 11px; direction: rtl; }

.pad-enter-active, .pad-leave-active { transition: opacity .2s ease; }
.pad-enter-active .pad-card, .pad-leave-active .pad-card { transition: transform .25s cubic-bezier(.2, .8, .3, 1); }
.pad-enter-from, .pad-leave-to { opacity: 0; }
.pad-enter-from .pad-card, .pad-leave-to .pad-card { transform: translateY(14px) scale(.97); }
@media (prefers-reduced-motion: reduce) {
  .pad-enter-active, .pad-leave-active, .pad-enter-active .pad-card, .pad-leave-active .pad-card { transition: none; }
}
@media (max-width: 520px) {
  .pad-options { grid-template-columns: 1fr; }
}
</style>
