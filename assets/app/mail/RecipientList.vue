<script setup lang="ts">
import { computed, ref } from 'vue'
import Icon from '../components/Icon.vue'
import { t } from '../i18n'

interface Who { name: string; addr: string }
const props = defineProps<{ to: Who[]; cc?: Who[] }>()
const open = ref(false)
const all = computed(() => [...props.to, ...(props.cc ?? [])])
const short = computed(() => {
  const names = all.value.map((x) => x.name || x.addr), rest = names.length - 2
  return t('mail.toWhom', { names: names.slice(0, 2).join(', ') }) + (rest > 0 ? ' ' + t('mail.andMore', { n: rest }) : '')
})
</script>

<template>
  <button type="button" class="mto" :aria-expanded="open" @click.stop="open = !open"><span>{{ short }}</span><Icon name="chev" :class="{ up: open }" /></button>
  <dl v-if="open" class="mtoall">
    <template v-for="[name, list] in ([['mail.to', to], ['mail.cc', cc ?? []]] as const)" :key="name"><template v-if="list.length"><dt>{{ t(name) }}</dt><dd v-for="x in list" :key="x.addr"><b v-if="x.name">{{ x.name }}</b>{{ x.addr }}</dd></template></template>
  </dl>
</template>
