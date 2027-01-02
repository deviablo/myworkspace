<script setup lang="ts">
import { onMounted, onUnmounted, ref } from 'vue'
import { pref } from '../api'
import { t } from '../i18n'
const props = defineProps<{ name: string; initial: number; min: number; rest: number }>()
const w = defineModel<number>({ required: true })
const el = ref<HTMLElement>(), drag = ref(false)
const key = () => 'ws.split.' + props.name
/** The new value at once; w only comes back with the next render */
let now = 0
function set(px: number, save = false) {
  const box = el.value?.parentElement?.clientWidth ?? innerWidth
  now = Math.round(Math.max(props.min, Math.min(px, Math.max(props.min, box - props.rest))))
  w.value = now
  if (save) pref.set(key(), String(now))
}
const wish = () => Number(pref.get(key())) || props.initial
let ro: ResizeObserver | null = null
onMounted(() => { set(wish()); ro = new ResizeObserver(() => { if (!drag.value) set(wish()) }); ro.observe(el.value!.parentElement!) })
onUnmounted(() => ro?.disconnect())
const step = (n: number) => set(now + n, true)
function down(e: PointerEvent) {
  const x0 = e.clientX, w0 = now, bar = e.currentTarget as HTMLElement
  drag.value = true
  bar.setPointerCapture(e.pointerId)
  const move = (m: PointerEvent) => set(w0 + m.clientX - x0)
  bar.addEventListener('pointermove', move)
  bar.addEventListener('lostpointercapture', () => { bar.removeEventListener('pointermove', move); drag.value = false; set(now, true) }, { once: true })
}
</script>

<template>
  <div ref="el" class="split" :class="{ on: drag }" role="separator" aria-orientation="vertical" :aria-label="t('general.width')" tabindex="0" :aria-valuenow="w"
    @pointerdown.prevent="down" @dblclick="set(initial, true)" @keydown.left.prevent="step(-16)" @keydown.right.prevent="step(16)"></div>
</template>
