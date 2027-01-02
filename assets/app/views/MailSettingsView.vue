<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import BoxDialog from '../settings/BoxDialog.vue'
import AppDialog from '../components/AppDialog.vue'
import HintDot from '../components/HintDot.vue'
import Icon from '../components/Icon.vue'
import IconButton from '../components/IconButton.vue'
import SignatureEditor from '../settings/SignatureEditor.vue'
import RuleDialog from '../settings/RuleDialog.vue'
import SwitchButton from '../components/SwitchButton.vue'
import { api, state } from '../api'
import { t } from '../i18n'
import { accFace, colorFor, loadAccounts, mail } from '../mail/store'
import { faceFor, loadPeople } from '../people'
import type { OwnBox } from '../settings/people'
import { condHead, loadFolders, targetName, type Cond, type Rule, type RuleBox } from '../settings/rules'
import { attempt } from '../settings/ui'

const fallback = ref(''), trusted = ref<{ id: number; address: string }[]>([]), boxes = ref<RuleBox[]>([]), own = ref<OwnBox[]>([]), ready = ref(false)
async function loadRules() { boxes.value = await api<RuleBox[]>('GET', '/api/mail/rules'); boxes.value.filter((b) => b.rules.length).forEach((b) => loadFolders(b.id)) }
async function loadOwn() { if (state.single) own.value = (await api<OwnBox[]>('GET', '/api/admin/accounts')).filter((a) => a.owner === state.me.id) }
onMounted(async () => {
  loadPeople()
  const [me, trust] = await Promise.all([api<{ signature: string }>('GET', '/api/account'), api<typeof trusted.value>('GET', '/api/mail/trust'), loadRules(), loadOwn(), loadAccounts()])
  fallback.value = me.signature; await loadSignatures(); trusted.value = trust; ready.value = true
  const pre = JSON.parse(sessionStorage.getItem('ws.mail.rule') || 'null') as null | { acct: number; cond: Cond }
  if (pre && boxes.value.some((b) => b.id === pre.acct)) { sessionStorage.removeItem('ws.mail.rule'); ed.value = { box: pre.acct, cond: pre.cond } }
})
const face = (id: number) => { const a = mail.accounts.find((x) => x.id === id); return a ? accFace(a) : {} }
const untrust = (id: number) => attempt(async () => { await api('DELETE', `/api/mail/trust/${id}`); trusted.value = trusted.value.filter((x) => x.id !== id) })

const cards = computed(() => boxes.value.flatMap((b) => b.rules.map((r) => ({ b, r }))))
const ed = ref<null | { box: number; rule?: Rule; cond?: Cond }>(null)
async function toggle(b: RuleBox, r: Rule, on: boolean) { r.enabled = on; if (!await attempt(() => api('PATCH', `/api/mail/${b.id}/rules/${r.id}`, { enabled: on }))) r.enabled = !on }

const box = ref<null | { box?: OwnBox; del?: boolean }>(null)
const url = `/api/admin/members/${state.me.id}`
async function saved() { box.value = null; await Promise.all([loadOwn(), loadAccounts(), loadRules()]); await loadSignatures() }
async function removeBox() { if (await attempt(() => api('DELETE', `${url}/accounts/${box.value!.box!.id}`), 'settings.removed')) saved(); else box.value = null }
const signatures = ref<{ id: number; name: string; main: boolean; html: string }[]>([])
async function loadSignatures() {
  const l = mail.accounts.filter((a) => !a.shared)
  signatures.value = l.length ? await Promise.all(l.map(async (a) => ({ id: a.id, name: a.name, main: a.main && l.length > 1, html: (await api<{ html: string }>('GET', `/api/mail/${a.id}/signature`)).html }))) : [{ id: 0, name: '', main: false, html: fallback.value }]
}
</script>

<template>
  <div class="page s-page">
    <template v-if="ready">
      <template v-if="state.single">
        <h3 class="s-h">{{ t('settings.mailboxes') }}</h3>
        <div class="s-3">
          <div v-for="b in own" :key="b.id" class="s-card tall"><button type="button" class="s-main" @click="box = { box: b }"><span class="avatar" :style="face(b.id)">{{ b.name[0] }}</span><b>{{ b.name }}</b><small>{{ b.address }}</small><small v-if="b.main && own.length > 1" class="s-tagm">{{ t('settings.mainBox') }}</small><small v-if="b.error" class="bad">{{ t('settings.loginFailed') }}</small></button><button type="button" class="ib" :title="t('settings.removeAsk', { name: b.name })" :aria-label="t('settings.removeAsk', { name: b.name })" @click="box = { box: b, del: true }"><Icon name="x" /></button></div>
          <button type="button" class="freecard s-new tall" @click="box = {}"><Icon name="plus" />{{ t('settings.newBox') }}</button>
        </div>
      </template>

      <section v-if="!state.single || own.length" class="card" :class="{ 's-gap': state.single }">
        <h3>{{ t('settings.signature') }}<HintDot :text="t(state.single ? 'settings.signatureSolo' : 'settings.signatureHint')" /></h3>
        <div class="s-sigs"><component :is="state.single ? 'button' : 'div'" v-for="x in signatures" :key="x.id" :type="state.single ? 'button' : undefined" class="s-sig" @click="state.single && (box = { box: own.find((b) => b.id === x.id) })">
          <span v-if="x.name && signatures.length > 1">{{ x.name }}<small v-if="x.main" class="s-tagm">{{ t('settings.mainBox') }}</small></span>
          <span class="s-mail"><i></i><i></i><i></i><SignatureEditor v-if="x.html" v-model="x.html" readonly /><span v-else class="muted">{{ t('settings.noSignature') }}</span></span>
        </component></div>
      </section>

      <div class="s-duo s-gap">
        <section v-if="boxes.length" class="card">
          <h3>{{ t('settings.rules') }}<HintDot :text="t('settings.rulesHint')" /></h3>
          <div v-for="{ b, r } in cards" :key="r.id" class="s-flow" :class="{ dim: !r.enabled }">
            <button type="button" @click="ed = { box: b.id, rule: r }">
              <span class="w"><span v-for="(c, n) in r.conditions.slice(0, 2)" :key="c.f + c.op + c.v"><small><template v-if="!n && boxes.length > 1"><i :style="face(b.id)"></i>{{ b.name }} · </template>{{ condHead(c) }}</small><b>{{ c.v }}</b></span><small v-if="r.conditions.length > 2">{{ t('settings.moreConditions', { n: r.conditions.length - 2 }) }}</small></span>
              <span class="s-to"><span class="s-dir"><Icon name="move" /><span>{{ targetName(b.id, r.target) }}</span></span><small v-if="r.markRead">{{ t('settings.asRead') }}</small></span>
            </button>
            <SwitchButton :model-value="r.enabled" :label="t('settings.ruleActive')" @update:model-value="toggle(b, r, $event)" />
          </div>
          <button type="button" class="s-add" @click="ed = { box: boxes[0].id }"><Icon name="plus" />{{ t('settings.newRule') }}</button>
        </section>
        <section class="card">
          <h3>{{ t('settings.images') }}<HintDot :text="t('settings.imagesHint')" /></h3>
          <div v-for="x in trusted" :key="x.id" class="s-from"><span class="avatar" :style="faceFor(x.address, colorFor(x.address))">{{ x.address[0].toUpperCase() }}</span><span class="w" :title="x.address">{{ x.address }}</span><IconButton icon="x" :title="t('settings.remove')" :aria-label="t('settings.removeAsk', { name: x.address })" @click="untrust(x.id)" /></div>
          <p v-if="!trusted.length" class="muted">{{ t('settings.noSenders') }}</p>
        </section>
      </div>
    </template>

    <RuleDialog v-if="ed" :boxes="boxes" v-bind="ed" @close="ed = null" @saved="ed = null; loadRules()" />
    <BoxDialog v-if="box && !box.del" :url="url + '/accounts'" :box="box.box" :first="!own.length" :boxes="own" :signature="fallback" @close="box = null" @saved="saved" />
    <AppDialog v-if="box?.del" :title="t('settings.removeAsk', { name: box.box!.name })" confirm danger :action="t('settings.remove')" @close="box = null" @act="removeBox"><p style="margin:0">{{ t('settings.boxGoneMe') }}</p></AppDialog>
  </div>
</template>
