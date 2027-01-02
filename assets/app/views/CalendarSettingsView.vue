<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import HintDot from '../components/HintDot.vue'
import Icon from '../components/Icon.vue'
import SwitchButton from '../components/SwitchButton.vue'
import WeekPicture from '../settings/WeekPicture.vue'
import YearPicture from '../settings/YearPicture.vue'
import { api, state } from '../api'
import { t } from '../i18n'
import { weekdayShort } from '../i18n/format'
import { disablePush, enablePush, push, testPush } from '../push'
import { attempt, queue } from '../settings/ui'

interface S { showDetails: boolean; workdays: number[]; homeofficeDays: number[]; hours: [number, number][]; year: { home: number; away: number }; days: Record<string, 'home' | 'away'>; parts: Record<string, { kind: 'home' | 'away'; start: number; minutes: number }[]>; holidays: Record<string, string>; today: string }
const s = ref<S | null>(null)
onMounted(async () => { s.value = await api<S>('GET', '/api/settings/calendar'); known = { ...s.value } })

const line = queue()
let open = 0, known: S | null = null
async function save(patch: Record<string, unknown>) {
  open++
  const ok = await attempt(() => line(async () => { const r = await api<S>('PUT', '/api/settings/calendar', patch); known = { ...r }; if (open === 1) s.value = r }))
  open--
  if (!ok && !open) { const now = await api<S>('GET', '/api/settings/calendar').catch(() => null); s.value = now ?? known }
}
function cycle(i: number) {
  const x = s.value!, work = x.workdays.includes(i), home = x.homeofficeDays.includes(i)
  if (!work) x.workdays = [...x.workdays, i].sort()
  else if (!home) x.homeofficeDays = [...x.homeofficeDays, i].sort()
  else { x.workdays = x.workdays.filter((d) => d !== i); x.homeofficeDays = x.homeofficeDays.filter((d) => d !== i) }
  save({ workdays: x.workdays, homeofficeDays: x.homeofficeDays })
}
const last = ref<number | null>(null)
function setHours(i: number, span: [number, number]) {
  s.value!.hours = s.value!.hours.map((h, d) => (d === i ? span : h))
  last.value = i
  save({ hours: { [i]: span } })
}
const share = computed(() => {
  const x = s.value, i = last.value
  return x && i !== null && x.workdays.includes(i) && x.workdays.some((d) => x.hours[d].join() !== x.hours[i].join()) ? i : null
})
function forAll(i: number) {
  const span = s.value!.hours[i]
  s.value!.hours = s.value!.hours.map((h, d) => (s.value!.workdays.includes(d) ? span : h))
  save({ hours: Object.fromEntries(s.value!.workdays.map((d) => [d, span])) })
}
const partly = (k: 'home' | 'away') => Object.entries(s.value!.parts).filter(([d, l]) => d <= s.value!.today && l.some((p) => p.kind === k)).length
function show(v: boolean) { s.value!.showDetails = v; save({ showDetails: v }) }

// The switch applies to this device, the kinds to the person
const kinds = ref<Record<string, boolean>>({}), busy = ref(false)
const KINDS = computed(() => ([['remind', 'settings.kindRemind'], ['invite', 'settings.kindInvite'], ['booking', 'settings.kindBooking'], ['mail', 'settings.kindMail']] as const).filter(([k]) => !state.single || k !== 'invite'))
onMounted(async () => { kinds.value = (await api<{ kinds: Record<string, boolean> }>('GET', '/api/push')).kinds })
const on = computed(() => push.state === 'on')
const why = computed(() => ({ blocked: 'settings.blockedHint', app: 'settings.pushIos', none: 'settings.pushNone' } as const)[push.state as 'blocked' | 'app' | 'none'])
async function device(v: boolean) {
  busy.value = true
  await attempt(async () => { if (v) { if (!await enablePush()) throw new Error(t('settings.blocked')) } else await disablePush() }, v ? 'settings.pushOn' : undefined)
  busy.value = false
}
async function kind(k: string, v: boolean) { kinds.value[k] = v; if (!await attempt(() => api('PUT', '/api/push', { [k]: v }))) kinds.value[k] = !v }
async function test() { busy.value = true; await attempt(testPush, 'settings.testSent'); busy.value = false }
/** Whole days, and days on which only part of the time was affected */
const amount = (days: number, part: number) => [days || !part ? t('settings.daysN', { n: days }) : '', part ? t('settings.partlyN', { n: part }) : ''].filter(Boolean).join(' + ')
</script>

<template>
  <div class="page s-page">
    <template v-if="s">
      <section class="card">
        <h3>{{ t('settings.yourWeek') }}<HintDot :text="t('settings.weekHint')" /><button v-if="share !== null" type="button" class="s-link" @click="forAll(share)">{{ t('settings.forAll', { day: weekdayShort(share) }) }}</button></h3>
        <WeekPicture :workdays="s.workdays" :homeoffice-days="s.homeofficeDays" :hours="s.hours" @cycle="cycle" @hours="setHours" />
      </section>
      <div class="s-21">
        <section class="card">
          <h3>{{ t('settings.yourYear', { year: s.today.slice(0, 4) }) }}<HintDot :text="t('settings.yearHint')" /></h3>
          <YearPicture :days="s.days" :parts="s.parts" :holidays="s.holidays" :today="s.today" />
          <dl class="s-count">
            <div><dt><i class="home"></i>{{ t('settings.homeoffice') }}</dt><dd>{{ amount(s.year.home, partly('home')) }}</dd></div>
            <div><dt><i class="away"></i>{{ t('calendar.away') }}</dt><dd>{{ amount(s.year.away, partly('away')) }}</dd></div>
            <div><dt><i class="hol"></i>{{ t('settings.holidays') }}</dt><dd>{{ amount(Object.keys(s.holidays).filter((d) => d.startsWith(s!.today.slice(0, 4))).length, 0) }}</dd></div>
          </dl>
        </section>
        <div class="s-stack">
          <section v-if="!state.single" class="card">
            <h3>{{ t('settings.othersSee') }}</h3>
            <div class="s-prev"><div class="s-ev"><b>{{ t(s.showDetails ? 'settings.sampleEvent' : 'calendar.busy') }}</b><br>14:00 – 15:00</div></div>
            <div class="s-sw"><span>{{ t('settings.showTitles') }}<HintDot :text="t('settings.showHint')" /></span><SwitchButton :model-value="s.showDetails" :label="t('settings.showTitles')" @update:model-value="show" /></div>
          </section>
          <section class="card" :class="{ dim: !on }">
            <h3>{{ t('settings.notifications') }}<HintDot :text="t('settings.kindsHint')" /></h3>
            <div class="s-prev"><div class="s-note"><Icon name="cal" /><span><b>{{ t('settings.sampleEvent') }}</b><small>{{ t('general.inMinutes', { n: 15 }) }}</small></span></div></div>
            <div class="s-sw main"><span>{{ t(push.state === 'blocked' ? 'settings.blocked' : 'settings.onDevice') }}<HintDot v-if="why" :text="t(why)" /></span><SwitchButton :model-value="on" :label="t('settings.onDevice')" :disabled="busy || !!why || push.state === 'wait'" :reason="why ? t(why) : undefined" @update:model-value="device" /></div>
            <RouterLink v-if="push.state === 'app'" to="/settings/app" class="btn s-toapp">{{ t('settings.install') }}</RouterLink>
            <div v-for="[k, name] in KINDS" :key="k" class="s-sw"><span>{{ t(name) }}</span><SwitchButton :model-value="!!kinds[k]" :label="t(name)" @update:model-value="kind(k, $event)" /></div>
            <button v-if="on" type="button" class="btn s-test" :disabled="busy" @click="test">{{ t('settings.test') }}</button>
          </section>
        </div>
      </div>
    </template>
  </div>
</template>
