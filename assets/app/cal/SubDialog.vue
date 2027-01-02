<script setup lang="ts">
import SwitchRow from '../components/SwitchRow.vue'
import AppDialog from '../components/AppDialog.vue'
import { api, state, toast } from '../api'
import { t } from '../i18n'
import { remove } from '../undo'
import { hideGone, load } from './store'
import { subs } from './subs'

async function run(f: () => Promise<unknown>, text: string) {
  const s = subs.open!
  s.busy = true; s.error = ''
  try { await f(); subs.open = null; toast(text); load() } catch (e) { s.error = (e as Error).message; s.busy = false }
}
const save = () => { const s = subs.open!; return run(() => (s.id ? api('PATCH', `/api/subscriptions/${s.id}`, { name: s.name, blocking: s.blocking }) : api('POST', '/api/subscriptions', { url: s.url, name: s.name, blocking: s.blocking })), s.id ? t('general.saved') : t('calendar.subAdded')) }
function cancel() {
  const id = subs.open!.id
  subs.open = null
  if (!id) return
  remove({ url: '/api/subscriptions/' + id, text: t('calendar.subRemoved'), hides: { sub: (s) => s.id === id, feed: (x) => x.sub === id }, reload: load })
  hideGone()
}
</script>

<template>
  <AppDialog v-if="subs.open" :title="t('calendar.sub')" :action="t('general.save')" :cancel="t('general.delete')" :confirm="!!subs.open.id" closable :busy="subs.open.busy" :disabled="!subs.open.url.trim() || !subs.open.name.trim()" @close="subs.open = null" @cancel="cancel" @act="save">
    <form @submit.prevent="save">
      <div v-if="subs.open.error" class="err">{{ subs.open.error }}</div>
      <label class="field"><span>{{ t('calendar.subUrl') }}</span><input v-model="subs.open.url" class="inp" placeholder="https://… .ics" :readonly="!!subs.open.id" :class="{ ro: subs.open.id }" autocomplete="off" inputmode="url"></label>
      <label class="field"><span>{{ t('calendar.name') }}</span><input v-model="subs.open.name" class="inp" maxlength="120" autocomplete="off"></label>
      <SwitchRow v-model="subs.open.blocking" :label="t('calendar.blocks')" :hint="state.single ? t('calendar.blocksSolo') : t('calendar.blocksTeam')" />
      <button type="submit" hidden></button>
    </form>
  </AppDialog>
</template>
