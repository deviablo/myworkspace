<script setup lang="ts">
import { computed, ref } from 'vue'
import AppDialog from '../components/AppDialog.vue'
import HintDot from '../components/HintDot.vue'
import Icon from '../components/Icon.vue'
import SwitchButton from '../components/SwitchButton.vue'
import { api, confirmed, waitForWork } from '../api'
import { i18n, t } from '../i18n'
import FileDrop from './FileDrop.vue'
import { fetchUpdate, loadSystem, upload, type SystemInfo } from './system'
import { attempt } from './ui'

const p = defineProps<{ info: SystemInfo; version: string }>()
const emit = defineEmits<{ change: [SystemInfo] }>()
const day = (s: number) => new Date(s * 1000).toLocaleDateString(i18n.lang === 'de' ? 'de-DE' : 'en-GB', { day: 'numeric', month: 'long' })
const text = ref(''), busy = ref(false)
const bar = (name: string) => (x: number) => { text.value = `${name} … ${Math.round(x * 100)} %` }

const news = ref<null | { upload: string; version: string; news: Record<string, string[]> }>(null)
async function pick(get: () => Promise<string>) {
  if (busy.value) return
  busy.value = true
  await attempt(async () => { const id = await get(); bar(t('settings.checking'))(1); news.value = { upload: id, ...await api<{ version: string; news: Record<string, string[]> }>('POST', '/api/admin/system/update/inspect', { upload: id }) } })
  busy.value = false; text.value = ''
}
const lines = computed(() => news.value?.news[i18n.lang] ?? news.value?.news.de ?? [])

/** at: index of the running step, 9 = done, -1 = failed */
const run = ref<null | { at: number; title: string; error: string; steps: string[] }>(null)
/** Backup and switch are done by the server; its steps fit into two check marks */
const SAVE = ['warm', 'settle', 'backup', 'verify']
async function follow(first: number) {
  await waitForWork((s) => { if (run.value) run.value.at = SAVE.includes(s.step) ? first : first + 1 })
  const x = await loadSystem()
  emit('change', x)
  run.value = x.result?.ok ? { ...run.value!, at: 9, title: t('settings.runs', { version: x.version }) } : { ...run.value!, at: -1, title: t('settings.notDone'), error: x.result?.error ?? '' }
}
async function go(steps: string[], first: number, begin: () => Promise<void>) {
  if (!await confirmed()) return
  run.value = { at: 1, title: t('settings.moment'), error: '', steps }
  news.value = null; asking.value = false
  try { await begin(); await follow(first) } catch (e) { run.value = { ...run.value!, at: -1, title: t('settings.notDone'), error: (e as Error).message } }
}
const install = () => { const upload = news.value!.upload; return go([t('settings.stepReal'), t('settings.stepUnpack'), t('settings.stepSave'), t('settings.stepSwitch')], 2, async () => { while (!(await api('POST', '/api/admin/system/update/install', { upload }, 5)).started); }) }
const asking = ref(false)
const back = () => go([t('settings.stepSave'), t('settings.stepSwitch')], 0, async () => { run.value!.at = 0; await api('POST', '/api/admin/system/update/back') })
const finish = () => { if (run.value!.at === 9) location.reload(); else run.value = null }

async function hint(on: boolean) { if (await attempt(() => api('PUT', '/api/admin/system/hint', { on }))) emit('change', await loadSystem()) }
const old = computed(() => p.info.update.previous)
</script>

<template>
  <div class="y-in">
    <div class="y-row"><span class="s-ico"><Icon :name="info.update.hint ? 'sparkle' : 'check'" /></span><span class="w"><b>{{ info.update.hint ? t('settings.versionThere', { version: info.update.hint.version }) : version }}</b><small>{{ info.update.hint ? t('settings.nowRunning', { version }) : info.update.possible ? t('settings.noNewer') : t('settings.byFtp') }}</small></span><button v-if="info.update.hint && info.update.possible && !busy" type="button" class="btn sug" @click="pick(() => fetchUpdate(bar(t('settings.fetching'))))">{{ t('settings.look') }}</button></div>
    <div v-if="busy" class="y-drop off" role="status"><span class="y-spin"></span><span>{{ text }}</span></div>
    <FileDrop v-else-if="info.update.possible" :text="t('settings.dropUpdate')" accept=".zip,.dat" @pick="(f) => pick(() => upload(f, bar(t('settings.uploading'))))" />
    <div v-if="info.update.project" class="y-foot"><span>{{ t('settings.hintNew') }}<HintDot :text="t('settings.hintNewInfo')" /></span><SwitchButton :model-value="info.update.hintOn" :label="t('settings.hintNew')" @update:model-value="hint" /></div>
    <div v-if="old || info.update.project" class="y-two"><a v-if="info.update.project" class="btn" :href="info.update.project" target="_blank" rel="noopener noreferrer">{{ t('settings.projectPage') }}</a><button v-if="old" type="button" class="btn" :title="t('settings.backUntil', { day: day(old.until) })" @click="asking = true">{{ t('settings.backTo', { version: old.version }) }}</button></div>

    <AppDialog v-if="news" :title="t('settings.versionN', { version: news.version })" :action="t('settings.doUpdate')" @close="news = null" @act="install">
      <ul class="y-news"><li v-for="n in lines" :key="n"><Icon name="check" />{{ n }}</li></ul><p class="y-note">{{ t('settings.onlyOfficial') }} {{ t('settings.oneMinute') }}</p></AppDialog>
    <AppDialog v-if="asking && old" :title="t('settings.backAsk', { version: old.version })" confirm danger :action="t('settings.backTo', { version: old.version })" @close="asking = false" @act="back"><p class="y-note">{{ t('settings.backText', { day: day(old.at) }) }}</p></AppDialog>
    <Teleport v-if="run" to="body"><div class="scrim"><div class="dlg y-run" role="alertdialog" aria-modal="true" :aria-label="run.title">
      <h2>{{ run.title }}</h2>
      <p v-if="run.at < 0" class="y-note">{{ run.error }} {{ t('settings.stillOld') }}</p>
      <ul v-else aria-live="polite"><li v-for="(s, i) in run.steps" :key="s" :class="{ ok: i < run.at, now: i === run.at }"><i><Icon v-if="i < run.at" name="check" /></i>{{ s }}</li></ul>
      <button v-if="run.at < 0 || run.at === 9" type="button" class="btn sug y-wide" @click="finish">{{ t('settings.finish') }}</button>
    </div></div></Teleport>
  </div>
</template>
