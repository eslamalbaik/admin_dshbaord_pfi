import { fileURLToPath } from 'node:url'
import VueI18nPlugin from '@intlify/unplugin-vue-i18n/vite'
import tailwindcss from '@tailwindcss/vite'
import vue from '@vitejs/plugin-vue'
import vueJsx from '@vitejs/plugin-vue-jsx'
import AutoImport from 'unplugin-auto-import/vite'
import Components from 'unplugin-vue-components/vite'
import { VueRouterAutoImports, getPascalCaseRouteName } from 'unplugin-vue-router'
import VueRouter from 'unplugin-vue-router/vite'
import { defineConfig } from 'vite'
import MetaLayouts from 'vite-plugin-vue-meta-layouts'
import vuetify from 'vite-plugin-vuetify'
import svgLoader from 'vite-svg-loader'
import { visualizer } from 'rollup-plugin-visualizer'
import type { Plugin } from 'vite'
import { seoMetaPages } from './seo.vite'

// معرّف فريد لكل بناء: يُخبَز في الكود (__APP_BUILD_ID__) ويُكتب في dist/version.json.
// الواجهة المفتوحة تقارن الاثنين لتعرف أن إصداراً جديداً نُشر (useAppUpdateCheck).
const BUILD_ID = `${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 8)}`

function buildVersionFile(): Plugin {
  return {
    name: 'pcu-build-version',
    apply: 'build',
    generateBundle() {
      this.emitFile({
        type: 'asset',
        fileName: 'version.json',
        source: JSON.stringify({ build: BUILD_ID, builtAt: new Date().toISOString() }),
      })
    },
  }
}

// https://vitejs.dev/config/
export default defineConfig({
  plugins: [
    // ✅ Tailwind v4 MUST be first
    tailwindcss(),
    // ℹ️ This plugin should be placed before vue plugin
    VueRouter({
      getRouteName: routeNode => {
        // Convert pascal case to kebab case
        return getPascalCaseRouteName(routeNode)
          .replace(/([a-z\d])([A-Z])/g, '$1-$2')
          .toLowerCase()
      },
      routesFolder: 'resources/ts/pages',
    }),
    vue({
      template: {
        transformAssetUrls: {
          base: null,
          includeAbsolute: false,
        },
      },
    }),
    vueJsx(),
    vuetify({
      autoImport: true,
      styles: {
        configFile: 'resources/styles/variables/_vuetify.scss',
      },
    }),
    MetaLayouts({
      target: './resources/ts/layouts',
      defaultLayout: 'default',
    }),
    Components({
      dirs: ['resources/ts/@core/components', 'resources/ts/components'],
      dts: true,
      resolvers: [
        componentName => {
          // Auto import `VueApexCharts`
          if (componentName === 'VueApexCharts')
            return { name: 'default', from: 'vue3-apexcharts', as: 'VueApexCharts' }
        },
      ],
    }),
    AutoImport({
      imports: ['vue', VueRouterAutoImports, '@vueuse/core', '@vueuse/math', 'vue-i18n', 'pinia'],
      dirs: [
        './resources/ts/@core/utils',
        './resources/ts/@core/composable/',
        './resources/ts/composables/',
        './resources/ts/utils/',
        './resources/ts/plugins/*/composables/*',
      ],
      vueTemplate: true,

      // ℹ️ Disabled to avoid confusion & accidental usage
      ignore: ['useCookies', 'useStorage'],
    }),
    VueI18nPlugin({
      runtimeOnly: true,
      compositionOnly: true,
      include: [
        fileURLToPath(new URL('./resources/ts/plugins/i18n/locales/**', import.meta.url)),
      ],
    }),
    svgLoader(),
    buildVersionFile(),
    seoMetaPages(),
    visualizer({
      filename: 'stats.html',
      open: false,
      gzipSize: true,
      brotliSize: true,
    }),
  ],
  define: {
    'process.env': {},
    '__APP_BUILD_ID__': JSON.stringify(BUILD_ID),
  },
  resolve: {
    alias: {
      '@core-scss': fileURLToPath(new URL('./resources/styles/@core', import.meta.url)),
      '@': fileURLToPath(new URL('./resources/ts', import.meta.url)),
      '@themeConfig': fileURLToPath(new URL('./themeConfig.ts', import.meta.url)),
      '@core': fileURLToPath(new URL('./resources/ts/@core', import.meta.url)),
      '@layouts': fileURLToPath(new URL('./resources/ts/@layouts', import.meta.url)),
      '@images': fileURLToPath(new URL('./resources/images/', import.meta.url)),
      '@styles': fileURLToPath(new URL('./resources/styles/', import.meta.url)),
      '@configured-variables': fileURLToPath(new URL('./resources/styles/variables/_template.scss', import.meta.url)),
    },
  },
  build: {
    chunkSizeWarningLimit: 5000,
    minify: 'esbuild',
    rollupOptions: {
      treeshake: true,
      output: {
        manualChunks(id) {
          if (id.includes('node_modules')) {
            if (id.includes('vuetify'))
              return 'vendor_vuetify'
            if (id.includes('vue-router') || id.includes('@vue/'))
              return 'vendor_vue'
            if (id.includes('pinia'))
              return 'vendor_state'
            if (id.includes('apexcharts') || id.includes('vue3-apexcharts'))
              return 'vendor_charts'
            if (id.includes('@intlify') || id.includes('vue-i18n'))
              return 'vendor_i18n'
            return 'vendor_core'
          }
        }
      }
    }
  },
  css: {
    devSourcemap: false,
  },
  // ─── Pre-transform the most-visited admin pages at server startup ──────────
  // Vite compiles these (and their imports) before the first navigation so the
  // section-to-section switch is instant instead of compiling on demand.
  server: {
    // بدونها Vite بيربط على IPv6 loopback بس (::1) على بعض أجهزة Windows —
    // فيصير 127.0.0.1 (المتصفح، curl، أدوات المعاينة) ما توصلّه أبداً.
    host: true,
    warmup: {
      clientFiles: [
        './resources/ts/App.vue',
        './resources/ts/pages/dashboards/lms.vue',
        './resources/ts/pages/courses/index.vue',
        './resources/ts/pages/courses/create.vue',
        './resources/ts/pages/courses/[id]/builder.vue',
        './resources/ts/pages/certificates/index.vue',
        './resources/ts/pages/notifications.vue',
        './resources/ts/layouts/components/NavBarNotifications.vue',
      ],
    },
  },
  optimizeDeps: {
    esbuildOptions: {
      sourcemap: false,
    },
    // Explicitly pre-bundle every heavy dependency. Without this, Vite serves
    // each module as a separate on-demand request (the 237-request / 34s cold
    // start). Pre-bundling collapses them into a handful of cached bundles.
    include: [
      'vue',
      'vue-router',
      'pinia',
      'vuetify',
      'axios',
      'vue-i18n',
      '@tanstack/vue-query',
      '@vueuse/core',
      '@vueuse/math',
      'apexcharts',
      'vue3-apexcharts',
      'chart.js',
      'swiper',
      '@casl/ability',
      '@casl/vue',
      '@tiptap/vue-3',
      '@tiptap/starter-kit',
      'nprogress',
      'jwt-decode',
      'webfontloader',
      '@antfu/utils',
      'vuetify/labs/VVideo',
      'vuetify/locale/adapters/vue-i18n',
    ],
    // Only crawl .vue files for dep discovery — the include list above already
    // names every heavy dependency, so a wider crawl only slows cold start.
    entries: [
      './resources/ts/**/*.vue',
    ],
  },
})
