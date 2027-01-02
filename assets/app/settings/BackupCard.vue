<script setup lang="ts">
import { computed, ref } from 'vue'
import AppDialog from '../components/AppDialog.vue'
import Icon from '../components/Icon.vue'
import { api, confirmed, state, toast, waitForWork } from '../api'
import { t } from '../i18n'
import { fullDate, longDate } from '../i18n/format'
import FileDrop from './FileDrop.vue'
import SecretInput from './SecretInput.vue'
import { loadSystem, untilDone, upload, type BackupRow, type SystemInfo } from './system'

const p = defineProps<{ info: SystemInfo }>()
const emit = defineEmits<{ change: [SystemInfo] }>()
const dlg = ref<null | 'more' | 'load' | 'file' | BackupRow>(null)
const row = computed(() => (dlg.value && typeof dlg.value === 'object' ? dlg.value : null))
const pass = ref(''), file = ref<File | null>(null), error = ref(''), text = ref('')
const open = (d: typeof dlg.value) => { dlg.value = d; pass.value = ''; file.value = null; error.value = ''; text.value = '' }
const close = () => { if (!text.value) dlg.value = null }
const bar = (name: string) => (x: number) => { text.value = `${name} … ${Math.round(x * 100)} %` }
const name = (b: BackupRow) => longDate(b.at) + (b.kind === 'night' ? '' : `, ${t(b.kind === 'update' ? 'settings.beforeUpdate' : 'settings.beforeRestore')}`)
const old = computed(() => p.info.days > 30)
const last = computed(() => (!p.info.downloaded ? (old.value ? t('settings.neverFor', { n: p.info.days }) : t('settings.downloadedNever')) : p.info.days === 0 ? t('settings.downloadedToday') : t('settings.downloaded', { n: p.info.days })))

async function work(run: () => Promise<void>) {
  if (text.value) return
  error.value = ''
  try { if (await confirmed()) await run() } catch (e) { error.value = (e as Error).message } finally { text.value = '' }
}
const download = () => work(async () => {
  const say = bar(t('settings.preparing')); say(0)
  const { id } = await api<{ id: string }>('POST', '/api/admin/system/export', { password: pass.value })
  const url = '/api/admin/system/export/step'
  await untilDone(await api('POST', url), url, say)
  const a = document.createElement('a'); a.href = `/api/admin/system/export/${id}`; a.download = ''; a.click()
  dlg.value = null
  toast(t('settings.backupLoaded'))
  window.setTimeout(async () => emit('change', await loadSystem()), 1500)
})
const restore = () => work(async () => {
  const say = bar(t('settings.checking')), url = '/api/admin/system/restore/step'
  const from = row.value ? { id: row.value.id } : { upload: await upload(file.value!, bar(t('settings.uploading'))), password: pass.value }
  say(0)
  const first = await api<{ done: boolean; part: number; pick: string }>('POST', '/api/admin/system/restore', from)
  await untilDone(first, url, say)
  await api('POST', '/api/admin/system/restore/start', { pick: first.pick })
  dlg.value = null
  await waitForWork()
  // On success everyone is signed out and this leads to the sign-in
  const x = await loadSystem()
  if (x.result && !x.result.ok) toast(`${t('settings.notDone')}. ${x.result.error ?? ''}`)
  emit('change', x)
  if (x.result?.ok) { state.leaving = true; location.href = '/login' }
})
</script>

<template>
  <div class="y-in">
    <p class="y-note">{{ t('settings.backupHint') }}</p>
    <div class="y-list">
      <p v-if="!info.backups.length" class="muted">{{ t('settings.firstBackup') }}</p>
      <div v-for="b in info.backups.slice(0, 3)" :key="b.id"><span>{{ name(b) }}</span><button type="button" class="link" @click="open(b)">{{ t('settings.fetchBack') }}</button></div>
      <button v-if="info.backups.length > 3" type="button" class="link" @click="open('more')">{{ t('settings.older') }}</button>
    </div>
    <div class="y-foot"><span :class="{ 'y-warn': old }"><Icon v-if="old" name="clock" />{{ last }}</span></div>
    <div class="y-two y-rows"><button type="button" class="btn" @click="open('file')">{{ t('settings.fileBack') }}</button><button type="button" class="btn" :class="{ sug: old }" @click="open('load')">{{ t('settings.download') }}</button></div>

    <AppDialog v-if="dlg === 'more'" :title="t('settings.backups')" @close="close"><div class="y-list"><div v-for="b in info.backups" :key="b.id"><span>{{ name(b) }}</span><button type="button" class="link" @click="open(b)">{{ t('settings.fetchBack') }}</button></div></div></AppDialog>
    <AppDialog v-if="dlg === 'load'" :title="t('settings.downloadBackup')" confirm :action="text || t('settings.download')" :disabled="pass.length < 12" :busy="!!text" @close="close" @act="download">
      <form @submit.prevent="pass.length >= 12 && download()"><SecretInput v-model="pass" :label="t('settings.filePassword')" fresh /></form><p class="y-note">{{ t('settings.filePasswordHint') }}</p><p v-if="error" class="err" role="alert">{{ error }}</p></AppDialog>
    <AppDialog v-if="dlg === 'file'" :title="t('settings.fileBack')" confirm danger :action="text || t('settings.fetchBack')" :disabled="!file || !pass" :busy="!!text" @close="close" @act="restore">
      <FileDrop :text="t('settings.dropFile')" :file="file" @pick="(f) => (file = f)" /><SecretInput v-model="pass" :label="t('settings.passwordOfFile')" /><p class="y-note">{{ t('settings.fileText') }}</p><p v-if="error" class="err" role="alert">{{ error }}</p></AppDialog>
    <AppDialog v-if="row" :title="t('settings.stateAsk', { day: fullDate(row.at) })" confirm danger :action="text || t('settings.fetchBack')" :busy="!!text" @close="close" @act="restore"><p class="y-note">{{ t('settings.stateText') }}</p><p v-if="error" class="err" role="alert">{{ error }}</p></AppDialog>
  </div>
</template>
