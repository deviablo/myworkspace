<!-- The server only reveals the origin to people who may see it -->
<script setup lang="ts">
import { computed, ref } from 'vue'
import { useRouter } from 'vue-router'
import Icon from '../components/Icon.vue'
import { api, toast } from '../api'
import { t } from '../i18n'
import { openHit, type Thread } from '../mail/store'
import type { Origin } from './store'

const props = defineProps<{ origin: Origin | undefined; small?: boolean }>()
const emit = defineEmits<{ open: [] }>()
const router = useRouter(), busy = ref(false)
const note = computed(() => !!props.origin && 'note' in props.origin)
const text = computed(() => t(note.value ? 'tasks.openNote' : 'mail.openMail'))
async function open() {
  const o = props.origin
  if (!o) return
  if ('note' in o) { emit('open'); await router.push('/notes/' + o.note); return }
  busy.value = true
  try {
    const x = await api<Thread & { acct: number; folder: string }>('GET', `/api/mail/${o.account}/find?message=${encodeURIComponent(o.message)}`)
    emit('open')
    await router.push('/mail')
    await openHit(x)
  } catch (e) { toast((e as Error).message) } finally { busy.value = false }
}
</script>

<template>
  <template v-if="origin">
    <button v-if="small" type="button" class="ib tk-mail" :title="text" :aria-label="text" :disabled="busy" @pointerdown.stop @click.stop="open" @keydown.stop><Icon :name="note ? 'note' : 'mail'" /></button>
    <button v-else type="button" class="lnk" :disabled="busy" @click="open"><Icon :name="note ? 'note' : 'mail'" />{{ text }}</button>
  </template>
</template>
