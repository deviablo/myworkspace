<script setup lang="ts">
import { computed, ref } from 'vue'
import Icon from '../components/Icon.vue'
import PersonFace from '../components/PersonFace.vue'
import { state, toast } from '../api'
import { t } from '../i18n'
import { inlineDate, longDate } from '../i18n/format'
import { type Case, caseOn, type Thread, type ThreadState } from './store'

/** news: the conversation was taken over from me since I last looked */
const props = defineProps<{ thread: Thread; st: ThreadState; news: boolean; team: { id: number; name: string; color: string; avatar?: string | null }[] }>()
const busy = ref(false)
const who = (id: number | null) => props.team.find((m) => m.id === id)
const first = (id: number | null) => who(id)?.name.split(' ')[0] ?? t('mail.someone')
const mine = computed(() => props.st.by === state.me.id)
const writer = computed(() => (props.st.live && props.st.live !== state.me.id ? props.st.live : null))
type B = { do: Case; text: string; look?: 'sug' | 'okb' }
const TAKE: B = { do: 'take', text: t('mail.take') }, DONE: B = { do: 'done', text: t('mail.done') }
const bar = computed((): { look: string; face: number | null; title: string; sub: string; buttons: B[] } => {
  const s = props.st, at = s.since ? longDate(s.since) : ''
  if (writer.value) return { look: 'warn', face: writer.value, title: t('mail.isReplying', { name: first(writer.value) }), sub: t('mail.waitFor', { name: first(writer.value) }), buttons: [] }
  if (s.status === 'done') return { look: 'ok', face: null, title: t('mail.done'), sub: `${s.doneBy === state.me.id ? t('mail.byYou') : t('mail.byWhom', { name: first(s.doneBy) })} · ${at}`, buttons: [{ do: 'reopen', text: t('mail.reopen') }] }
  if (s.status === 'open') return { look: 'open', face: null, title: t('mail.nobody'), sub: '', buttons: [DONE, { ...TAKE, look: 'sug' }] }
  const answered = s.answered ? t('mail.answered') : ''
  if (mine.value) return { look: 'me', face: s.by, title: t('mail.yours'), sub: [s.from && s.from !== state.me.id ? t('mail.takenFrom', { name: first(s.from) }) : '', answered].filter(Boolean).join(' · '), buttons: [{ do: 'free', text: t('mail.free') }, { ...DONE, look: 'okb' }] }
  if (props.news) return { look: 'warn', face: s.by, title: t('mail.tookOver', { name: first(s.by) }), sub: at, buttons: [DONE, TAKE] }
  return { look: s.away ? 'warn' : '', face: s.by, title: t(s.away ? 'mail.isAway' : 'mail.hasIt', { name: first(s.by) }), sub: [t('mail.since', { time: inlineDate(s.since) }), answered].filter(Boolean).join(' · '), buttons: [DONE, { ...TAKE, look: s.away ? 'sug' : undefined }] }
})
async function run(b: B) {
  busy.value = true
  try { await caseOn(b.do, [props.thread]) } catch (e) { toast((e as Error).message) } finally { busy.value = false }
}
</script>

<template>
  <div class="tbar" :class="bar.look" role="status">
    <PersonFace v-if="bar.face && who(bar.face)" :person="who(bar.face)!" /><span v-else class="tic"><Icon :name="st.status === 'done' ? 'check' : 'inbox'" /></span>
    <div class="w"><b>{{ bar.title }}</b><small v-if="bar.sub">{{ bar.sub }}</small></div>
    <span v-if="writer" class="pulse"></span>
    <div v-else class="tbtns"><button v-for="b in bar.buttons" :key="b.do" type="button" class="btn" :class="b.look" :disabled="busy" @click="run(b)">{{ b.text }}</button></div>
  </div>
</template>
