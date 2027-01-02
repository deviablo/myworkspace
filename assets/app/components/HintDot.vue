<script setup lang="ts">
import { computed, nextTick, onUnmounted, ref, useId, watch } from 'vue'
import { t } from '../i18n'
import { placeTip } from '../tip'
defineProps<{ text: string }>()
const id = useId(), pinned = ref(false), over = ref(false)
const open = computed(() => pinned.value || over.value)
const el = ref<HTMLElement>(), box = ref<HTMLElement>()
function hide() { over.value = false; pinned.value = false }
function outside(e: Event) { if (!el.value?.contains(e.target as Node)) hide() }
function listen(on: boolean) {
  const f = on ? 'addEventListener' : 'removeEventListener'
  document[f]('scroll', hide, true); document[f]('pointerdown', outside, true); window[f]('resize', hide)
}
watch(open, async (o) => {
  listen(o)
  if (!o) return
  await nextTick()
  if (box.value && el.value) placeTip(box.value, el.value.getBoundingClientRect())
})
onUnmounted(() => listen(false))
</script>

<template>
  <span ref="el" class="hint" @mouseenter="over = true" @mouseleave="hide">
    <button type="button" class="hinti" :aria-label="t('general.explain')" :aria-describedby="open ? id : undefined" @click.stop.prevent="pinned ? hide() : (pinned = true)" @focus="over = true" @blur="hide" @keydown.esc.stop="hide">i</button>
    <!-- In the body, because cards and dialogs clip what reaches beyond them -->
    <Teleport to="body"><span v-if="open" :id="id" ref="box" role="tooltip" class="hintb">{{ text }}</span></Teleport>
  </span>
</template>
