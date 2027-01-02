<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue'
import AppDialog from '../components/AppDialog.vue'
import BoxDialog from './BoxDialog.vue'
import ChoiceBar from '../components/ChoiceBar.vue'
import HintDot from '../components/HintDot.vue'
import Icon from '../components/Icon.vue'
import IconButton from '../components/IconButton.vue'
import LinkDialog from './LinkDialog.vue'
import PersonFace from '../components/PersonFace.vue'
import ShrinkAsk from './ShrinkAsk.vue'
import SignatureEditor from './SignatureEditor.vue'
import { api, state, when } from '../api'
import { t } from '../i18n'
import { shortDate } from '../i18n/format'
import { adminUrl, everyone, type OwnBox, type Person, type Workspace } from './people'
import { attempt, later, queue } from './ui'

const props = defineProps<{ w: Workspace; p: Person & { key: string }; boxes: OwnBox[]; /** a function because it is still needed after closing */ changed: () => void }>()
const emit = defineEmits<{ close: [] }>()

const invited = computed(() => props.p.key[0] === 'i'), me = computed(() => props.p.key === 'm' + state.me.id)
const lone = computed(() => !invited.value && props.p.role === 'admin' && props.w.members.filter((m) => m.role === 'admin').length < 2)
const url = computed(() => adminUrl(props.p.key))
const name = ref(props.p.name), login = ref(props.p.login), signature = ref(props.p.signature)

const line = queue()
async function save(patch: Partial<Person>) {
  const at = url.value
  const mine = me.value
  const ok = await attempt(() => line(async () => {
    const r = await api<Person>('PATCH', at, patch)
    if (mine) Object.assign(state.me, { name: r.name, first: r.first, login: r.login, color: r.color, role: r.role })
  }))
  props.changed()
  return ok
}
async function saveName() { if (name.value.trim() && name.value !== props.p.name) await save({ name: name.value.trim() }); name.value = name.value.trim() || props.p.name }
async function saveLogin() {
  if (login.value === props.p.login) return
  if (!login.value.trim() || !await save({ login: login.value })) { login.value = props.p.login; return }
}
const typed = later(() => save({ signature: signature.value }))
// The server turns usernames into lower case without umlauts
watch(() => props.p.name, (n) => { name.value = n })
watch(() => props.p.login, (l) => { login.value = l })

const owner = (color: string) => everyone(props.w).find((x) => x.color === color && x.key !== props.p.key)
const ask = ref<null | 'role' | 'reset' | 'remove' | 'uninvite'>(null)
function setRole(role: 'admin' | 'user') { if (role === props.p.role) return; if (me.value && role === 'user') ask.value = 'role'; else save({ role }) }
async function stepDown() { ask.value = null; if (await save({ role: 'user' })) location.href = '/login' }

const link = ref('')
async function newLink() {
  await attempt(async () => {
    const r = await api<{ link: string }>('POST', invited.value ? `${url.value}/link` : `${url.value}/reset`)
    // Your own access is gone now: set it up again right away, the link is not shown a second time
    if (me.value) { state.leaving = true; location.href = r.link } else link.value = r.link
  })
  ask.value = null
  if (!state.leaving) props.changed()
}

const heirCount = ref(0), offCount = ref(0), heir = ref(state.me.id), choice = ref<'keep' | 'delete'>('keep'), busy = ref(false)
async function askRemove() { await attempt(async () => { const r = await api<{ count: number; cancelled: number }>('GET', `${url.value}/shared-events`); heirCount.value = r.count; offCount.value = r.cancelled; heir.value = state.me.id; choice.value = 'keep'; ask.value = 'remove' }) }
async function remove() {
  busy.value = true
  const ok = await attempt(() => api('DELETE', `${url.value}?shared=${choice.value}${invited.value ? '' : `&takeover=${heir.value}`}`), invited.value ? 'settings.uninvited' : 'settings.personRemoved', { name: props.p.first })
  busy.value = false; ask.value = null
  if (ok) { emit('close'); await nextTick(); props.changed() }
}

const box = ref<null | { box?: OwnBox }>(null), gone = ref<OwnBox | null>(null)
async function removeBox() { await attempt(() => api('DELETE', `${url.value}/accounts/${gone.value!.id}`), 'settings.removed'); gone.value = null; props.changed() }
</script>

<template>
  <aside class="s-panel" :aria-label="p.name">
    <IconButton class="s-x" icon="x" :title="t('general.close')" @click="emit('close')" />
    <div class="s-top"><PersonFace :person="p" size="lg" /><h2>{{ p.name }}</h2><small v-if="invited">{{ p.expired ? t('settings.linkExpired') : t('settings.linkUntil', { day: shortDate(p.expiresAt!) }) }}</small><small v-else>{{ t('settings.lastActive', { when: when(p.lastActive) }) }}</small></div>
    <label class="field"><span>{{ t('settings.name') }}</span><input v-model="name" class="inp" maxlength="80" @change="saveName" @keydown.enter="($event.target as HTMLElement).blur()"></label>
    <div class="field"><span>{{ t('settings.login') }}<HintDot v-if="!me" :text="t('settings.loginHint')" /></span><input v-model="login" class="inp" maxlength="40" autocapitalize="none" autocomplete="off" spellcheck="false" :aria-label="t('settings.login')" @change="saveLogin" @keydown.enter="($event.target as HTMLElement).blur()"></div>
    <div class="field"><span>{{ t('settings.color') }}</span><div class="s-colors" role="radiogroup" :aria-label="t('settings.color')"><button v-for="c in w.colors" :key="c" type="button" role="radio" :style="{ '--c': c }" :aria-checked="p.color === c" :aria-label="owner(c) ? t('settings.swapWith', { name: owner(c)!.first }) : t('settings.freeColor')" :title="owner(c) ? t('settings.swapWith', { name: owner(c)!.first }) : undefined" :class="{ on: p.color === c }" @click="p.color !== c && save({ color: c })"><Icon v-if="p.color === c" name="check" /><template v-else-if="owner(c)">{{ owner(c)!.name[0] }}</template></button></div></div>
    <div v-if="!w.single || invited" class="field"><span>{{ t('settings.role') }}<HintDot v-if="lone || !me" :text="t(lone ? 'settings.lastAdmin' : 'settings.roleHint')" /></span><ChoiceBar class="full" :model-value="p.role" :label="t('settings.role')" :locked="lone" :options="[['user', t('general.member')], ['admin', t('general.admin')]] as const" @update:model-value="setRole" /></div>
    <template v-if="!w.single || invited">
      <div class="field"><span>{{ t('settings.mailboxes') }}<IconButton class="s-plus" icon="plus" :title="t('settings.addBox')" @click="box = {}" /></span>
        <div class="s-rows"><div v-for="b in boxes" :key="b.id"><button type="button" class="w" @click="box = { box: b }">{{ b.name }}<small>{{ b.address }}</small><small v-if="b.main && boxes.length > 1" class="s-tagm">{{ t('settings.mainBox') }}</small><small v-if="b.error" class="bad">{{ t('settings.loginFailed') }}</small></button><IconButton icon="x" :title="t('settings.removeAsk', { name: b.name })" @click="gone = b" /></div><div v-if="!boxes.length"><span class="w muted">{{ t('settings.noBox') }}</span></div></div></div>
      <div v-if="!boxes.length" class="field"><span>{{ t('settings.signature') }}<HintDot :text="t('settings.signatureFor')" /></span><SignatureEditor v-model="signature" @update:model-value="typed.soon()" @blur="typed.flush()" /></div>
    </template>
    <div v-if="invited" class="s-two"><button type="button" class="btn" @click="newLink">{{ t('settings.newLink') }}</button><button type="button" class="btn" @click="choice = 'keep'; ask = 'uninvite'">{{ t('settings.uninvite') }}</button></div>
    <div v-else-if="!w.single" class="s-two"><button type="button" class="btn" @click="ask = 'reset'">{{ t('settings.reset') }}</button><button type="button" class="btn" :disabled="me || lone" :title="me ? t('settings.notYourself') : lone ? t('settings.lastAdmin') : undefined" @click="askRemove">{{ t('settings.remove') }}</button></div>

    <BoxDialog v-if="box" :url="url + '/accounts'" :box="box.box" :who="p.first" :owner="p.name" :first="!boxes.length" :boxes="boxes" :signature="signature" @close="box = null" @saved="box = null; changed()" />
    <LinkDialog v-if="link" :name="p.first" :login="p.login" :link="link" @close="link = ''" />
    <AppDialog v-if="gone" :title="t('settings.removeAsk', { name: gone.name })" confirm danger :action="t('settings.remove')" @close="gone = null" @act="removeBox"><p style="margin:0">{{ t('settings.boxGone', { name: p.first }) }}</p></AppDialog>
    <AppDialog v-if="ask === 'role'" :title="t('settings.stepDownAsk')" confirm :action="t('settings.stepDown')" @close="ask = null" @act="stepDown"><p style="margin:0">{{ t('settings.stepDownText') }}</p></AppDialog>
    <AppDialog v-if="ask === 'reset'" :title="t('settings.resetAsk', { name: p.first })" confirm :action="t('settings.resetDo')" @close="ask = null" @act="newLink"><p style="margin:0">{{ t(me ? 'settings.resetMe' : 'settings.resetText', { name: p.first }) }}</p></AppDialog>
    <AppDialog v-if="ask === 'uninvite'" :title="t('settings.uninviteAsk', { name: p.first })" confirm danger :action="t('settings.uninvite')" :busy="busy" @close="ask = null" @act="remove">
      <ShrinkAsk v-if="w.lastOther" v-model="choice" :ask="w.shrinkInvitation" />
      <p style="margin:0">{{ t(w.lastOther ? 'settings.aloneThen' : 'settings.linkGone') }}</p>
    </AppDialog>
    <AppDialog v-if="ask === 'remove'" :title="t('settings.removeAsk', { name: p.name })" confirm danger :action="t('settings.remove')" :busy="busy" @close="ask = null" @act="remove">
      <label v-if="heirCount" class="field"><span>{{ t('settings.heir', { n: heirCount }) }}</span><select v-model="heir" class="inp"><option v-for="m in w.members.filter((x) => x.id !== p.id)" :key="m.id" :value="m.id">{{ m.name }}</option></select></label>
      <ShrinkAsk v-if="w.lastOther" v-model="choice" :ask="w.shrinkMembers[p.id] ?? null" />
      <ul class="s-list"><li>{{ t('tasks.leaving') }}</li><li>{{ t('settings.mailsOpen') }}</li><li v-if="offCount">{{ t('settings.privateOff', { n: offCount }) }}</li><li>{{ t('settings.ownDeleted') }}</li><li v-if="w.lastOther">{{ t('settings.aloneThen') }}</li></ul>
    </AppDialog>
  </aside>
</template>
