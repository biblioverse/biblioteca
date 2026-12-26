import { computed, reactive, ref, watch } from 'vue'
import { BookView } from 'vue-book-reader'

// Vue component without a build step: the template is compiled in the browser (hence Vue's full build in importmap.php)
export default {
  components: { BookView },
  props: {
    file: String,
    percent: String,
    progressionUrl: String,
    backUrl: { type: String, default: '' },
    title: { type: String, default: '' },
    subtitle: { type: String, default: '' },
    bookId: { type: String, default: '' },
    nextUrl: { type: String, default: '' },
    labels: { type: Object, default: () => ({}) },
  },
  setup(props) {
    // Reader themes; "auto" follows the theme of the app
    const themes = {
      light: { bg: '#ffffff', fg: '#1c1b1a', link: '#9a3412', border: 'rgba(0,0,0,.1)' },
      sepia: { bg: '#f4ecd8', fg: '#4b3a2a', link: '#8a4b14', border: 'rgba(75,58,42,.18)' },
      dark: { bg: '#141312', fg: '#e6e1da', link: '#f0a37a', border: 'rgba(255,255,255,.1)' },
    }
    const appIsDark = document.documentElement.classList.contains('dark')
    const defaults = { size: 100, lineHeight: 1.6, font: 'book', theme: 'auto', width: 'narrow' }
    const settings = reactive({ ...defaults, ...JSON.parse(localStorage.getItem('ebook-reader:settings') ?? '{}') })
    const palette = computed(() => themes[settings.theme === 'auto' ? (appIsDark ? 'dark' : 'light') : settings.theme])

    const reader = ref(null)
    const panel = ref(null)
    const toc = ref([])
    const fraction = ref(parseFloat(props.percent) || 0)
    const chapter = ref('')
    const currentHref = ref(null)
    let view = null

    // Exact position on this device (CFI), else the progress saved on the server (percent, from any device)
    const storageKey = `ebook-reader:cfi:${props.bookId}`
    const initialCfi = new URLSearchParams(window.location.search).get('cfi') ?? localStorage.getItem(storageKey)
    // Given to the reader as its first location: moving once the book is open is ignored, the reader is still displaying it
    const savedFraction = parseFloat(props.percent)
    const resuming = !initialCfi && savedFraction > 0 && savedFraction < 1
    const initOption = resuming ? { lastLocation: { fraction: savedFraction } } : {}

    const flatToc = computed(() => {
      const items = []
      const walk = (list, depth) => list.forEach((item, index) => {
        items.push({ key: `${depth}-${index}-${item.href}`, label: (item.label ?? '').trim(), href: item.href, depth })
        if (item.subitems?.length) walk(item.subitems, depth + 1)
      })
      walk(toc.value, 0)
      return items
    })

    function css() {
      const p = palette.value
      const family = { serif: 'Georgia, "Iowan Old Style", "Palatino Linotype", serif', sans: 'system-ui, -apple-system, "Segoe UI", sans-serif' }[settings.font]
      // Books set their own colors: keep them on the white theme, replace them on the others
      const recolor = settings.theme === 'light' || (settings.theme === 'auto' && !appIsDark) ? '' : `
        body * { color: inherit !important; background-color: transparent !important; border-color: ${p.border} !important; }
        a, a * { color: ${p.link} !important; }`
      return `
        html { color-scheme: ${p === themes.dark ? 'dark' : 'light'}; }
        html, body { background: ${p.bg} !important; color: ${p.fg} !important; }
        body { font-size: ${settings.size}% !important; line-height: ${settings.lineHeight} !important; ${family ? `font-family: ${family} !important;` : ''} }
        p, li, blockquote, dd { line-height: inherit !important; ${family ? 'font-family: inherit !important;' : ''} }
        img, svg, video { max-width: 100%; height: auto; }
        ${recolor}`
    }

    function applySettings() {
      if (!view) return
      view.renderer.setStyles?.(css())
      view.renderer.setAttribute('max-inline-size', settings.width === 'wide' ? '1000px' : '680px')
      view.renderer.setAttribute('margin', '48px')
      view.renderer.setAttribute('gap', '6%')
    }

    function setting(name, value) {
      if (name === 'size') value = Math.min(200, Math.max(70, value))
      settings[name] = value
    }
    watch(settings, () => {
      localStorage.setItem('ebook-reader:settings', JSON.stringify(settings))
      applySettings()
    })

    function onRendition(foliateView) {
      view = foliateView
      // After the view's own listener, which calls onRelocate()
      view.renderer.addEventListener('relocate', ({ detail }) => onMove(detail.reason))
      applySettings()
    }

    function onToc(items) {
      toc.value = items ?? []
    }

    function onRelocate(detail) {
      fraction.value = detail.fraction ?? 0
      chapter.value = (detail.tocItem?.label ?? '').trim()
      currentHref.value = detail.tocItem?.href ?? null
      if (detail.cfi) {
        localStorage.setItem(storageKey, detail.cfi)
        const address = new URL(window.location.href)
        address.searchParams.set('cfi', detail.cfi)
        history.replaceState(null, '', address)
      }
    }

    // Saves the progress when the reader moves, not when opening a saved position: the server rounds it to a page, saving it
    // again could move it back
    let saveTimeout
    let opening = resuming || Boolean(initialCfi)
    function onMove(reason) {
      // Same position in a new layout (page displayed, window resized, text size)
      if (reason === 'anchor') return
      if (opening && reason === 'navigation') {
        opening = false
        return
      }
      clearTimeout(saveTimeout)
      saveTimeout = setTimeout(() => {
        if (!props.progressionUrl) return
        fetch(props.progressionUrl, {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ percent: fraction.value, cfi: view.lastLocation?.cfi }),
        }).catch(() => {})
      }, 600)
    }

    function next() { reader.value?.nextPage() }
    function previous() { reader.value?.prevPage() }
    function seek(value) { view?.goToFraction(value) }
    function goTo(href) {
      reader.value?.setLocation(href)
      panel.value = null
    }
    function toggle(name) { panel.value = panel.value === name ? null : name }
    function closePanels() { panel.value = null }

    window.addEventListener('keydown', (event) => {
      if (event.target.closest?.('input, textarea')) return
      if (event.key === 'Escape') closePanels()
      else if (event.key === 'ArrowRight' || event.key === 'PageDown' || (event.key === ' ' && !event.shiftKey)) { event.preventDefault(); next() }
      else if (event.key === 'ArrowLeft' || event.key === 'PageUp' || (event.key === ' ' && event.shiftKey)) { event.preventDefault(); previous() }
    })

    return {
      themes, settings, palette, reader, panel, toc, fraction, chapter, currentHref, initialCfi, initOption, flatToc,
      setting, onRendition, onToc, onRelocate, next, previous, seek, goTo, toggle, closePanels,
    }
  },
  template: /* html */ `
    <div class="fixed inset-0 flex flex-col transition-colors" :style="{ background: palette.bg, color: palette.fg }" @keydown.esc="closePanels">
      <header class="z-20 flex h-14 shrink-0 items-center gap-2 border-b px-2 sm:px-3" :style="{ borderColor: palette.border, background: palette.bg }">
        <a :href="backUrl" class="flex min-w-0 items-center gap-2 rounded-md px-2 py-1.5 hover:bg-black/5 dark:hover:bg-white/10" :title="labels.back">
          <svg class="size-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m12 19-7-7 7-7"/><path d="M19 12H5"/></svg>
          <span class="flex min-w-0 flex-col leading-tight">
            <span class="truncate text-sm font-medium">{{ title }}</span>
            <span class="truncate text-xs opacity-60">{{ subtitle }}</span>
          </span>
        </a>
        <div class="ms-auto flex shrink-0 items-center gap-1">
          <button type="button" class="inline-flex size-9 items-center justify-center rounded-md hover:bg-black/5" :class="{ 'bg-black/10': panel === 'toc' }" :title="labels.contents" :aria-label="labels.contents" @click="toggle('toc')" data-reader-toc-button>
            <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><path d="M3 12h.01M3 18h.01M3 6h.01M8 12h13M8 18h13M8 6h13"/></svg>
          </button>
          <button type="button" class="inline-flex h-9 items-center justify-center rounded-md px-2.5 text-sm font-semibold hover:bg-black/5" :class="{ 'bg-black/10': panel === 'settings' }" :title="labels.settings" :aria-label="labels.settings" @click="toggle('settings')" data-reader-settings-button>
            Aa
          </button>
        </div>
      </header>

      <main class="relative min-h-0 flex-1">
        <BookView ref="reader" class="absolute inset-0" :url="file" :location="initialCfi ?? undefined" :init-option="initOption" :get-rendition="onRendition" :toc-changed="onToc" @update:location="onRelocate">
          <template #loadingView>
            <div class="flex h-full items-center justify-center gap-2 text-sm opacity-60">
              <span class="inline-block size-4 animate-spin rounded-full border-2 border-current border-e-transparent"></span>{{ labels.loading }}
            </div>
          </template>
          <template #errorView>
            <div class="flex h-full flex-col items-center justify-center gap-3 p-6 text-center text-sm">
              <p>{{ labels.error }}</p>
              <a :href="file" class="underline">{{ labels.download }}</a>
            </div>
          </template>
        </BookView>
        <button type="button" class="absolute inset-y-0 start-0 z-10 hidden w-14 items-center justify-center opacity-30 transition-opacity hover:opacity-80 md:flex" :aria-label="labels.previous" @click="previous">
          <svg class="size-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="m15 18-6-6 6-6"/></svg>
        </button>
        <button type="button" class="absolute inset-y-0 end-0 z-10 hidden w-14 items-center justify-center opacity-30 transition-opacity hover:opacity-80 md:flex" :aria-label="labels.next" @click="next">
          <svg class="size-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="m9 18 6-6-6-6"/></svg>
        </button>

        <!-- Table of contents -->
        <aside v-if="panel === 'toc'" class="absolute inset-y-0 start-0 z-30 flex w-80 max-w-[85vw] flex-col border-e shadow-xl" :style="{ background: palette.bg, borderColor: palette.border }" data-reader-toc>
          <p class="px-4 pt-4 pb-2 text-xs font-medium uppercase tracking-wide opacity-60">{{ labels.contents }}</p>
          <nav class="min-h-0 flex-1 overflow-y-auto px-2 pb-4">
            <p v-if="toc.length === 0" class="px-2 text-sm opacity-60">—</p>
            <template v-for="item in flatToc" :key="item.key">
              <button type="button" class="block w-full truncate rounded-md py-1.5 pe-2 text-start text-sm hover:bg-black/5"
                      :class="{ 'font-semibold': item.href === currentHref }" :style="{ paddingInlineStart: (0.5 + item.depth * 1) + 'rem' }" @click="goTo(item.href)">
                {{ item.label }}
              </button>
            </template>
          </nav>
        </aside>

        <!-- Display settings -->
        <div v-if="panel === 'settings'" class="absolute end-2 top-2 z-30 w-72 rounded-xl border p-4 shadow-xl" :style="{ background: palette.bg, borderColor: palette.border }" data-reader-settings>
          <div class="flex flex-col gap-4 text-sm">
            <div class="flex items-center justify-between gap-2">
              <span class="opacity-70">{{ labels.textSize }}</span>
              <div class="flex items-center gap-1">
                <button type="button" class="size-8 rounded-md border text-xs" :style="{ borderColor: palette.border }" @click="setting('size', settings.size - 10)" data-reader-smaller>A−</button>
                <span class="w-12 text-center tabular-nums">{{ settings.size }}%</span>
                <button type="button" class="size-8 rounded-md border text-base" :style="{ borderColor: palette.border }" @click="setting('size', settings.size + 10)" data-reader-bigger>A+</button>
              </div>
            </div>
            <div class="flex items-center justify-between gap-2">
              <span class="opacity-70">{{ labels.spacing }}</span>
              <div class="flex rounded-md border p-0.5" :style="{ borderColor: palette.border }">
                <button v-for="value in [1.3, 1.6, 1.9]" :key="value" type="button" class="h-7 w-9 rounded text-xs" :class="{ 'bg-black/10 font-semibold': settings.lineHeight === value }" @click="setting('lineHeight', value)">{{ value }}</button>
              </div>
            </div>
            <div class="flex items-center justify-between gap-2">
              <span class="opacity-70">{{ labels.font }}</span>
              <div class="flex rounded-md border p-0.5" :style="{ borderColor: palette.border }">
                <button v-for="font in ['book', 'serif', 'sans']" :key="font" type="button" class="h-7 rounded px-2 text-xs" :class="{ 'bg-black/10 font-semibold': settings.font === font }"
                        :style="{ fontFamily: font === 'serif' ? 'Georgia, serif' : (font === 'sans' ? 'system-ui, sans-serif' : 'inherit') }" @click="setting('font', font)">{{ labels.fonts[font] }}</button>
              </div>
            </div>
            <div class="flex items-center justify-between gap-2">
              <span class="opacity-70">{{ labels.theme }}</span>
              <div class="flex gap-1.5">
                <button v-for="name in ['auto', 'light', 'sepia', 'dark']" :key="name" type="button" :title="labels.themes[name]" :aria-label="labels.themes[name]"
                        class="size-8 rounded-full border-2 text-[10px] font-semibold" :data-reader-theme="name"
                        :style="{ background: name === 'auto' ? 'linear-gradient(135deg, #fff 50%, #1c1b1a 50%)' : themes[name].bg, color: name === 'auto' ? '#888' : themes[name].fg, borderColor: settings.theme === name ? 'var(--primary)' : palette.border }"
                        @click="setting('theme', name)">{{ name === 'auto' ? 'A' : '' }}</button>
              </div>
            </div>
            <div class="flex items-center justify-between gap-2">
              <span class="opacity-70">{{ labels.width }}</span>
              <div class="flex rounded-md border p-0.5" :style="{ borderColor: palette.border }">
                <button v-for="width in ['narrow', 'wide']" :key="width" type="button" class="h-7 rounded px-2 text-xs" :class="{ 'bg-black/10 font-semibold': settings.width === width }" @click="setting('width', width)">{{ labels.widths[width] }}</button>
              </div>
            </div>
          </div>
        </div>
        <div v-if="panel" class="absolute inset-0 z-20" @click="closePanels"></div>
      </main>

      <footer class="z-20 flex h-12 shrink-0 items-center gap-3 border-t px-3 text-xs sm:px-4" :style="{ borderColor: palette.border, background: palette.bg }">
        <span class="hidden min-w-0 max-w-[30%] truncate opacity-70 sm:block" data-reader-chapter>{{ chapter }}</span>
        <input type="range" min="0" max="1000" :value="Math.round(fraction * 1000)" class="h-1 min-w-0 flex-1 cursor-pointer" style="accent-color: var(--primary)" :aria-label="labels.progress" @change="seek($event.target.value / 1000)">
        <span class="shrink-0 tabular-nums opacity-70" data-reader-percent>{{ Math.round(fraction * 100) }} %</span>
        <a v-if="nextUrl && fraction >= 0.99" :href="nextUrl" class="inline-flex shrink-0 items-center gap-1 rounded-md px-2 py-1 font-medium" style="background: var(--primary); color: var(--primary-foreground)" data-reader-next>
          {{ labels.readNext }}
          <svg class="size-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="m9 18 6-6-6-6"/></svg>
        </a>
      </footer>
    </div>
  `,
}
