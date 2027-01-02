<script setup lang="ts">
import { nextTick, onMounted, onUnmounted, ref } from 'vue'
import { placeTip } from '../tip'
const tip = ref<string[] | null>(null)
const box = ref<HTMLElement>()
async function show(e: Event) {
  const el = (e.target as Element | null)?.closest?.<HTMLElement>('[data-tip]')
  if (!el?.dataset.tip || document.body.matches('.dragging')) { tip.value = null; return }
  const q = el.getBoundingClientRect()
  // On something tall, the tip belongs to the pointer, not to the far end
  const y = q.height > 60 && e instanceof PointerEvent ? e.clientY : null
  tip.value = el.dataset.tip.split('\n').filter(Boolean)
  await nextTick()
  if (box.value) placeTip(box.value, { left: q.left, right: q.right, top: y ?? q.top, bottom: y ?? q.bottom })
}
const hide = () => { tip.value = null }
const on: [string, EventListener][] = [['pointerover', show], ['focusin', show], ['focusout', hide], ['pointerdown', show], ['scroll', hide]]
onMounted(() => on.forEach(([n, f]) => document.addEventListener(n, f, true)))
onUnmounted(() => on.forEach(([n, f]) => document.removeEventListener(n, f, true)))
</script>

<template>
  <Teleport to="body"><div v-if="tip" ref="box" class="tip" role="tooltip"><span v-for="(l, i) in tip" :key="i">{{ l }}</span></div></Teleport>
</template>
