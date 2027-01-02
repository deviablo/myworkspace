<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import AppDialog from '../components/AppDialog.vue'
import BoxDialog from './BoxDialog.vue'
import FacePick from './FacePick.vue'
import HintDot from '../components/HintDot.vue'
import Icon from '../components/Icon.vue'
import IconButton from '../components/IconButton.vue'
import RuleDialog from './RuleDialog.vue'
import SwitchButton from '../components/SwitchButton.vue'
import { api, boxStyle, squareJpeg, state } from '../api'
import { t } from '../i18n'
import type { Person, SharedBox } from './people'
import { condHead, loadFolders, targetName, type Cond, type Rule } from './rules'
import { attempt, queue } from './ui'

const props = defineProps<{ box: SharedBox; people: (Person & { key: string })[]; /** a function because it is still needed after closing */ changed: () => void }>()
const emit = defineEmits<{ close: [] }>()
const url = computed(() => `/api/admin/shared/${props.box.id}`)
const line = queue()
let open = 0
const save = async (patch: Record<string, unknown>) => { open++; const ok = await attempt(() => line(() => api('PATCH', url.value, patch))); open--; if (!ok && !open) take(props.box); props.changed() }

const keys = ref<string[]>([]), from = ref(props.box.displayName)
const take = (b: SharedBox) => { keys.value = [...b.members.map((id) => 'm' + id), ...b.invited.map((id) => 'i' + id)] }
// When ticking quickly, what is shown here counts, not the older response
watch(() => props.box, (b) => { if (!open) take(b) }, { immediate: true })
watch(() => props.box.displayName, (n) => { from.value = n })
function setKeys(k: string[]) { keys.value = k; const ids = (x: string) => k.filter((y) => y[0] === x).map((y) => Number(y.slice(1))); save({ members: ids('m'), invited: ids('i') }) }
function saveFrom() { if (from.value.trim() && from.value !== props.box.displayName) save({ displayName: from.value.trim() }); else from.value = props.box.displayName }

const picker = ref<HTMLInputElement>()
async function pickImage(ev: Event) {
  const el = ev.target as HTMLInputElement, file = el.files?.[0]
  el.value = ''
  if (!file) return
  await attempt(async () => { const image = await squareJpeg(file, 256, true).catch(() => { throw new Error(t('settings.badImage')) }); await api('POST', url.value + '/avatar', { image }) }, 'settings.imageSaved')
  props.changed()
}
async function removeImage() { await attempt(() => api('DELETE', url.value + '/avatar'), 'settings.imageRemoved'); props.changed() }

const rules = ref<Rule[]>([]), ed = ref<null | { rule?: Rule; cond?: Cond }>(null)
async function loadRules() { rules.value = await api<Rule[]>('GET', `/api/mail/${props.box.id}/rules`); if (rules.value.length) loadFolders(props.box.id) }
onMounted(async () => {
  await loadRules()
  // Coming from a mail: "Always sort like this"
  const pre = JSON.parse(sessionStorage.getItem('ws.mail.rule') || 'null') as null | { acct: number; cond: Cond }
  if (pre?.acct === props.box.id) { sessionStorage.removeItem('ws.mail.rule'); ed.value = { cond: pre.cond } }
})
async function toggle(r: Rule, on: boolean) { r.enabled = on; if (!await attempt(() => api('PATCH', `/api/mail/${props.box.id}/rules/${r.id}`, { enabled: on }))) r.enabled = !on }

const login = ref(false), gone = ref(false)
async function remove() { gone.value = false; if (await attempt(() => api('DELETE', url.value), 'settings.removed')) { emit('close'); props.changed() } }
</script>

<template>
  <aside class="s-panel" :aria-label="box.name">
    <IconButton class="s-x" icon="x" :title="t('general.close')" @click="emit('close')" />
    <div class="s-top">
      <span class="s-cam"><button type="button" :title="t('settings.changeImage')" :aria-label="t('settings.changeImage')" @click="picker?.click()"><span class="avatar" :style="boxStyle(box)">{{ box.name[0] }}</span><i><Icon name="image" /></i></button><input ref="picker" type="file" accept="image/*" hidden @change="pickImage"></span>
      <h2>{{ box.name }}</h2><small>{{ box.address }}</small><small v-if="box.error" class="bad">{{ t('settings.loginFailed') }}</small>
      <button v-if="box.avatar" type="button" class="s-link" @click="removeImage">{{ t('settings.removeImage') }}</button>
    </div>
    <div class="field"><span>{{ t('settings.whoMay') }}</span><FacePick :model-value="keys" :people="people" @update:model-value="setKeys" /></div>
    <div class="field"><span>{{ t('settings.sender') }}<HintDot :text="t('settings.senderHint', { name: `${state.me.name} · ${from}` })" /></span><input v-model="from" class="inp" maxlength="80" :aria-label="t('settings.sender')" @change="saveFrom" @keydown.enter="($event.target as HTMLElement).blur()"></div>
    <div class="field"><span>{{ t('settings.rules') }}<HintDot :text="t('settings.rulesShared')" /><IconButton class="s-plus" icon="plus" :title="t('settings.newRule')" @click="ed = {}" /></span>
      <div class="s-rows"><div v-for="r in rules" :key="r.id" :class="{ dim: !r.enabled }"><button type="button" class="w" @click="ed = { rule: r }"><span v-for="c in r.conditions" :key="c.f + c.op + c.v">{{ condHead(c) }} {{ c.v }}</span><small><Icon name="move" /> {{ targetName(box.id, r.target) }}</small></button><SwitchButton :model-value="r.enabled" :label="t('settings.ruleActive')" @update:model-value="toggle(r, $event)" /></div><div v-if="!rules.length"><span class="w muted">{{ t('settings.noRules') }}</span></div></div></div>
    <div class="s-two"><button type="button" class="btn" @click="login = true">{{ t('settings.credentials') }}</button><button type="button" class="btn" @click="gone = true">{{ t('settings.remove') }}</button></div>

    <RuleDialog v-if="ed" :boxes="[{ id: box.id, name: box.name, address: box.address, rules }]" :box="box.id" v-bind="ed" shared @close="ed = null" @saved="ed = null; loadRules()" />
    <BoxDialog v-if="login" url="/api/admin/shared" :box="box" :people="people" @close="login = false" @saved="login = false; changed()" />
    <AppDialog v-if="gone" :title="t('settings.removeAsk', { name: box.name })" confirm danger :action="t('settings.remove')" @close="gone = false" @act="remove"><p style="margin:0">{{ t('settings.sharedGone') }}</p></AppDialog>
  </aside>
</template>
