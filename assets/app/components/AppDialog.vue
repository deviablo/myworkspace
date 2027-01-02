<script setup lang="ts">
import { nextTick, onMounted, onUnmounted, ref } from 'vue'
import { keepTab } from '../focus'
import { t } from '../i18n'
import HintDot from './HintDot.vue'
import IconButton from './IconButton.vue'
// confirm: a question, with Cancel on the left; closable: something else on the left, so the X stays; must: cannot be closed yet
defineProps<{ title: string; hint?: string; wide?: boolean; action?: string; busy?: boolean; disabled?: boolean; confirm?: boolean; closable?: boolean; danger?: boolean; cancel?: string; must?: boolean }>()
const emit = defineEmits<{ close: []; act: []; cancel: [] }>()
// autofocus does not work in dialogs that are inserted later
const body = ref<HTMLElement>(), box = ref<HTMLElement>()
const back = document.activeElement as HTMLElement | null
onUnmounted(() => { if (back?.isConnected) back.focus({ preventScroll: true }) })
onMounted(async () => {
  await nextTick()
  const el = body.value?.querySelector<HTMLElement>('[autofocus], input:not([type=hidden]):not([type=checkbox]):not([hidden]):not([readonly]):not([disabled]), textarea')
  // Without a field the dialog itself takes the focus, so that Esc works and the page behind it is left alone
  ;(el ?? box.value)?.focus({ preventScroll: !el })
})
</script>
<template>
  <Teleport to="body">
  <div class="scrim" @mousedown.self="must || emit('close')" @keydown.esc="must || emit('close')" @keydown.tab="keepTab(box!, $event)">
    <div ref="box" class="dlg" :class="{ wide }" tabindex="-1" role="dialog" aria-modal="true" :aria-label="title">
      <div class="dh">
        <b>{{ title }}<HintDot v-if="hint" :text="hint" /></b>
        <IconButton v-if="(!confirm || closable) && !must" icon="x" :title="t('general.close')" @click="emit('close')" />
      </div>
      <div ref="body" class="db"><slot /></div>
      <div v-if="confirm || action" class="df">
        <button v-if="confirm" type="button" class="btn" :disabled="closable && busy" @click="closable ? emit('cancel') : emit('close')">{{ cancel || t('general.cancel') }}</button>
        <button type="button" class="btn" :class="danger ? 'dest' : 'sug'" :disabled="busy || disabled" @click="emit('act')">{{ action }}</button>
      </div>
    </div>
  </div>
  </Teleport>
</template>
