<script setup lang="ts">
import { toast } from '../api'
import Icon from '../components/Icon.vue'
import { t } from '../i18n'
const p = defineProps<{ text: string; file?: File | null; accept?: string }>()
const emit = defineEmits<{ pick: [File] }>()
const take = (l?: FileList | null) => { if (l?.length) emit('pick', l[0]) }
/** Browsers sometimes hand over something else, e.g. the last image dragged from a website. Then say what arrived. */
function drop(l?: FileList | null) {
  const f = l?.[0], ends = p.accept?.split(',')
  if (f && (!ends || ends.some((x) => f.name.toLowerCase().endsWith(x)))) take(l)
  else toast(f ? t('settings.wrongFile', { name: f.name }) : t('settings.notReadable'))
}
</script>
<template>
  <label class="y-drop" :class="{ on: file }" @dragover.prevent @drop.prevent="drop($event.dataTransfer?.files)">
    <input type="file" :accept="accept" :aria-label="text" @change="take(($event.target as HTMLInputElement).files); ($event.target as HTMLInputElement).value = ''"><Icon :name="file ? 'check' : 'archive'" /><span>{{ file?.name ?? text }}</span>
  </label>
</template>
