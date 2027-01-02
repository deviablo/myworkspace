<script setup lang="ts">
import { computed, onUnmounted, ref } from 'vue'
import { t } from '../i18n'
import { fitter } from './fit'

// Mail content in a sandboxed frame: no scripts, separate rules for images, height adjusts itself
const props = defineProps<{ acct: number; folder: string; uid: number; images: boolean }>()
const frame = ref<HTMLIFrameElement>()
const h = ref(60)
// The frame has its own document, so it has to be told when the system switches between light and dark
const isDark = () => document.documentElement.getAttribute('data-theme') === 'dark'
const dark = ref(isDark())
const theme = new MutationObserver(() => { dark.value = isDark() })
theme.observe(document.documentElement, { attributes: true, attributeFilter: ['data-theme'] })
const src = computed(() => `/api/mail/${props.acct}/body?folder=${encodeURIComponent(props.folder)}&uid=${props.uid}${props.images ? '&images=1' : ''}${dark.value ? '&dark=1' : ''}`)
let ro: ResizeObserver | null = null
function fit() {
  const doc = frame.value?.contentDocument
  if (!doc?.body) return
  const adapt = fitter(doc)
  const measure = () => { adapt(); h.value = Math.max(40, doc.documentElement.scrollHeight) }
  measure()
  ro?.disconnect()
  ro = new ResizeObserver(measure)
  ro.observe(doc.body)
  doc.querySelectorAll('img').forEach((i) => i.addEventListener('load', measure))
}
onUnmounted(() => { ro?.disconnect(); theme.disconnect() })
</script>

<template>
  <iframe ref="frame" class="mframe" :src="src" :style="{ height: h + 'px' }" sandbox="allow-same-origin allow-popups allow-popups-to-escape-sandbox" referrerpolicy="no-referrer" :title="t('mail.content')" @load="fit"></iframe>
</template>
