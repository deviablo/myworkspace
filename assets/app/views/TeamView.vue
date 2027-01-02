<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref, watch, watchEffect } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import AppDialog from '../components/AppDialog.vue'
import ChoiceBar from '../components/ChoiceBar.vue'
import Icon from '../components/Icon.vue'
import LinkDialog from '../settings/LinkDialog.vue'
import PersonFace from '../components/PersonFace.vue'
import PersonPanel from '../settings/PersonPanel.vue'
import { api, state } from '../api'
import { t } from '../i18n'
import { everyone, type OwnBox, type Workspace } from '../settings/people'
import { leavePage, ui } from '../settings/ui'

const route = useRoute(), router = useRouter()
const w = ref<Workspace | null>(null), boxes = ref<OwnBox[]>([])
let turn = 0
async function load() {
  const mine = ++turn
  const [x, b] = await Promise.all([api<Workspace>('GET', '/api/admin/workspace'), api<OwnBox[]>('GET', '/api/admin/accounts')])
  if (mine !== turn) return
  w.value = x; boxes.value = b; state.single = x.single
  const me = x.members.find((m) => m.id === state.me.id)
  if (me) state.me.color = me.color
}
onMounted(load)
const people = computed(() => (w.value ? everyone(w.value) : []))
const free = computed(() => Math.max(0, (w.value?.maxPeople ?? 0) - people.value.length))
const sel = computed(() => people.value.find((p) => p.key === route.query.open))
const show = (key?: string) => (key && !route.query.open ? router.push : router.replace)({ query: key ? { open: key } : {} })
const ownBoxes = (key: string) => boxes.value.filter((b) => (key[0] === 'm' ? b.owner : b.invitation) === Number(key.slice(1)))

const inv = ref<null | { name: string; login: string; touched: boolean; role: 'user' | 'admin'; error: string; busy: boolean }>(null)
const link = ref<null | { name: string; login: string; link: string }>(null)
const invite = () => { inv.value = { name: '', login: '', touched: false, role: 'user', error: '', busy: false } }
let timer = 0
watch(() => inv.value?.name, (name) => {
  window.clearTimeout(timer)
  const i = inv.value
  if (!i || i.touched) return
  timer = window.setTimeout(async () => {
    const r = name?.trim() ? await api<{ login: string }>('GET', `/api/admin/login?name=${encodeURIComponent(name)}`).catch(() => null) : { login: '' }
    if (r && !i.touched && i.name === name) i.login = r.login
  }, 250)
})
async function send() {
  const i = inv.value!
  if (!i.name.trim()) { i.error = t('settings.noName'); return }
  i.busy = true; i.error = ''
  try {
    const r = await api<{ login: string; link: string }>('POST', '/api/admin/invitations', { name: i.name, login: i.touched ? i.login : '', role: i.role })
    link.value = { name: i.name.trim().split(' ')[0], login: r.login, link: r.link }; inv.value = null; load()
  } catch (e) { i.error = (e as Error).message; i.busy = false }
}
watchEffect(() => { ui.panel = !!sel.value; if (w.value && route.query.open && !sel.value) show() })
onUnmounted(leavePage)
</script>

<template>
  <div class="page s-page">
    <div v-if="w" class="s-5 s-team">
      <button v-for="p in people" :key="p.key" type="button" class="s-card" :class="{ on: p.key === sel?.key, wait: p.key[0] === 'i' }" @click="show(p.key)">
        <PersonFace :person="p" /><b>{{ p.name }}</b><small>{{ t(p.key[0] === 'i' ? (p.expired ? 'settings.linkExpired' : 'settings.invited') : p.role === 'admin' ? 'general.admin' : 'general.member') }}</small>
      </button>
      <button v-if="free" type="button" class="freecard s-new" @click="invite"><Icon name="plus" /><span>{{ t('settings.invite') }}<small>{{ t('settings.freePlaces', { n: free }) }}</small></span></button>
    </div>
  </div>
  <PersonPanel v-if="w && sel" :key="sel.key" :w="w" :p="sel" :boxes="ownBoxes(sel.key)" :changed="load" @close="show()" />

  <AppDialog v-if="inv" :title="t('settings.invite')" :action="t('settings.createLink')" :busy="inv.busy" @close="inv = null" @act="send">
    <form @submit.prevent="send" @input="inv.error = ''">
      <div v-if="inv.error" class="err" role="alert">{{ inv.error }}</div>
      <label class="field"><span>{{ t('settings.name') }}</span><input v-model="inv.name" class="inp" maxlength="80" autocomplete="off"></label>
      <label class="field"><span>{{ t('settings.login') }}</span><input v-model="inv.login" class="inp" maxlength="40" autocapitalize="none" autocomplete="off" spellcheck="false" @input="inv.touched = !!inv.login"></label>
      <div class="field" style="margin-bottom:0"><span>{{ t('settings.role') }}</span><ChoiceBar v-model="inv.role" class="full" :label="t('settings.role')" :options="[['user', t('general.member')], ['admin', t('general.admin')]] as const" /></div>
      <button hidden></button>
    </form>
  </AppDialog>
  <LinkDialog v-if="link" v-bind="link" @close="link = null" />
</template>
