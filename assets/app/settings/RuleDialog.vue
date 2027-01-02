<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import SwitchRow from '../components/SwitchRow.vue'
import AppDialog from '../components/AppDialog.vue'
import Icon from '../components/Icon.vue'
import IconButton from '../components/IconButton.vue'
import { api, toast } from '../api'
import { t } from '../i18n'
import { FIELDS, loadFolders, OPS, targetName, targets, type Cond, type Rule, type RuleBox } from './rules'

const props = defineProps<{ boxes: RuleBox[]; box: number; rule?: Rule; cond?: Cond; shared?: boolean }>()
const emit = defineEmits<{ close: []; saved: [] }>()

const box = ref(props.box)
const conditions = ref<Cond[]>(props.rule ? props.rule.conditions.map((c) => ({ ...c })) : [props.cond ? { ...props.cond } : { f: 'from', op: 'ends', v: '' }])
const target = ref(props.rule?.target ?? ''), markRead = ref(props.rule?.markRead ?? false), applyExisting = ref(false)
const busy = ref(false), error = ref(''), asking = ref(false)
const hits = ref<null | { count: number | null; latest: string | null }>(null)
const siblings = computed(() => props.boxes.find((b) => b.id === box.value)?.rules ?? [])
const place = computed(() => siblings.value.findIndex((r) => r.id === props.rule?.id))
watch(box, (id, old) => { loadFolders(id); if (old) target.value = '' }, { immediate: true })

let timer = 0
watch([box, conditions], () => {
  window.clearTimeout(timer)
  timer = window.setTimeout(async () => {
    if (!conditions.value.some((c) => c.v.trim())) { hits.value = null; return }
    try { hits.value = await api('POST', `/api/mail/${box.value}/rules/preview`, { conditions: conditions.value }) } catch { hits.value = null }
  }, 400)
}, { deep: true, immediate: true })

const depth = (parent: string) => (parent ? parent.split(/[/.]/).length : 0)
async function save() {
  error.value = ''
  if (!conditions.value.some((c) => c.v.trim())) { error.value = t('settings.noCondition'); return }
  if (!target.value) { error.value = t('settings.noFolder'); return }
  busy.value = true
  const url = `/api/mail/${box.value}/rules`
  try {
    const r = await api<{ moved: number | null }>(props.rule ? 'PATCH' : 'POST', props.rule ? `${url}/${props.rule.id}` : url, { conditions: conditions.value, target: target.value, markRead: markRead.value, applyExisting: applyExisting.value })
    toast(r.moved ? t('settings.moved', { n: r.moved, folder: targetName(box.value, target.value) }) : t(props.rule ? 'general.saved' : 'settings.ruleAdded'))
    emit('saved')
  } catch (x) { error.value = (x as Error).message; busy.value = false }
}
async function remove() {
  try { await api('DELETE', `/api/mail/${box.value}/rules/${props.rule!.id}`); toast(t('settings.ruleDeleted')); emit('saved') } catch (x) { error.value = (x as Error).message; asking.value = false }
}
/** The first matching rule wins, so the order matters */
async function shift(by: number) {
  const ids = siblings.value.map((r) => r.id), i = place.value
  ids.splice(i + by, 0, ...ids.splice(i, 1))
  siblings.value.sort((a, b) => ids.indexOf(a.id) - ids.indexOf(b.id))
  try { await api('POST', `/api/mail/${box.value}/rules/order`, { ids }) } catch (x) { error.value = (x as Error).message }
}
</script>

<template>
  <AppDialog v-if="!asking" :title="t(rule ? 'settings.rule' : 'settings.newRule') + (shared ? ' · ' + boxes[0].name : '')" :action="t(rule ? 'general.save' : 'settings.create')" :busy="busy" @close="emit('close')" @act="save">
    <div v-if="error" class="err" role="alert">{{ error }}</div>
    <label v-if="!rule && boxes.length > 1" class="field"><span>{{ t('settings.mailbox') }}</span><select v-model="box" class="inp"><option v-for="b in boxes" :key="b.id" :value="b.id">{{ b.name }}</option></select></label>
    <div class="field"><span>{{ t(conditions.length > 1 ? 'settings.whenAll' : 'settings.when') }}</span>
      <div v-for="(c, i) in conditions" :key="i" class="rcond">
        <div v-if="conditions.length > 1" class="rc-h"><span>{{ t('settings.condition') }} {{ i + 1 }}</span><IconButton class="sm" icon="x" :title="t('settings.remove')" @click="conditions.splice(i, 1)" /></div>
        <select v-model="c.f" class="inp" :aria-label="t('settings.field')"><option v-for="(k, f) in FIELDS" :key="f" :value="f">{{ t(k) }}</option></select>
        <select v-model="c.op" class="inp" :aria-label="t('settings.compare')"><option v-for="(k, o) in OPS" :key="o" :value="o">{{ t(k) }}</option></select>
        <input v-model="c.v" class="inp rv" maxlength="200" :aria-label="t('settings.text')" :placeholder="t(c.f === 'subject' ? 'settings.egSubject' : 'settings.egAddress')" @keydown.enter.prevent="save">
      </div>
      <button v-if="conditions.length < 10" type="button" class="s-add" @click="conditions.push({ f: 'subject', op: 'contains', v: '' })"><Icon name="plus" /> {{ t('settings.condition') }}</button>
    </div>
    <label class="field"><span>{{ t('settings.moveTo') }}</span>
      <select v-model="target" class="inp"><option value="" disabled>{{ t('settings.chooseFolder') }}</option><option v-for="f in targets(box)" :key="f.path" :value="f.path">{{ '\u2003'.repeat(depth(f.parent)) }}{{ targetName(box, f.path) }}</option></select>
    </label>
    <SwitchRow v-model="markRead" :label="t('settings.markRead')" />
    <!-- Without access of your own the server gives no number, applying still works -->
    <SwitchRow v-if="hits && hits.count !== 0" v-model="applyExisting" :label="hits.count === null ? t('settings.applyAll') : t('settings.apply', { n: hits.count })" :note="hits.latest ? t('settings.latest', { subject: hits.latest }) : undefined" />
    <div v-if="rule" class="s-foot">
      <template v-if="siblings.length > 1"><button type="button" class="btn" :disabled="place < 1" @click="shift(-1)">{{ t('settings.earlier') }}</button><button type="button" class="btn" :disabled="place > siblings.length - 2" @click="shift(1)">{{ t('settings.later') }}</button><span class="muted">{{ t('settings.placeOf', { place: place + 1, all: siblings.length }) }}</span></template>
      <span class="spacer"></span><button type="button" class="btn" @click="asking = true">{{ t('general.delete') }}</button>
    </div>
  </AppDialog>
  <AppDialog v-else :title="t('settings.deleteRule')" confirm danger :action="t('general.delete')" @close="asking = false" @act="remove"><p style="margin:0">{{ t('settings.ruleGone') }}</p></AppDialog>
</template>
