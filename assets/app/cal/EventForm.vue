<!-- Event window. Empty fields hide behind "More", filled ones are always visible. -->
<script setup lang="ts">
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue'
import ChoiceBar from '../components/ChoiceBar.vue'
import Icon from '../components/Icon.vue'
import IconButton from '../components/IconButton.vue'
import PersonFace from '../components/PersonFace.vue'
import SwitchRow from '../components/SwitchRow.vue'
import WeekdayPick from '../components/WeekdayPick.vue'
import { api, state, toast } from '../api'
import { keepTab } from '../focus'
import { type Key, t } from '../i18n'
import { duration, shortDay } from '../i18n/format'
import { suggest } from '../mail/suggest'
import OriginLink from '../tasks/OriginLink.vue'
import { remove as drop } from '../undo'
import DayLook from './DayLook.vue'
import RangePick from './RangePick.vue'
import { add, askScope, cal, type CalMember, colleagues, hideGone, load, member, monday, newsText, paint, type Place, placeOf, PLACES, scope, span, tm, wd } from './store'

const f = cal.form!
const isNew = !f.id && !f.absence && !f.marked, view = !!f.id && !f.host
const kind = computed<Place>(() => f.place ?? 'away')
/** An existing event is shown first; the fields only appear on request */
const editing = ref(false), look = computed(() => view || (!!f.id && !editing.value))
async function edit() { editing.value = true; await nextTick(); root.value?.querySelector<HTMLElement>('.tit')?.focus({ preventScroll: true }) }
const whole = computed(() => !!f.off && !!f.whole)
f.to ??= f.day
watch(() => f.day, (d, was) => { if (d && (f.to === was || f.to! < d)) f.to = d })
function choose(k: 'event' | Place) { if (k !== 'event' && !f.off) f.whole = !f.timed; f.off = k !== 'event'; if (k !== 'event') f.place = k; error.value = '' }
/** Own workdays without holidays, decided by the server; loaded month by month */
const can = ref<Record<string, string[]>>({})
async function loadMonth(m: string) {
  const a = monday(m + '-01')
  try { const r = await api<{ presence: Record<string, { can: string[] }> }>('GET', `/api/calendar?from=${a}&to=${add(a, 42)}`); can.value = { ...can.value, ...Object.fromEntries(Object.entries(r.presence).map(([d, p]) => [d, p.can])) } } catch { /* the month stays locked */ }
}
const cols = computed(() => [0, 1, 2, 3, 4, ...[5, 6].filter((i) => Object.entries(can.value).some(([d, l]) => l.length > 0 && wd(d) === i))])
const free = (d: string) => !!can.value[d]?.includes(f.place ?? 'away')
watch([can, () => f.place, () => f.off], () => { if (!isNew || !f.off || f.timed || !can.value[f.day] || free(f.day)) return; for (let i = 1; i < 32; i++) if (free(add(f.day, i))) { f.day = add(f.day, i); return } })
const between = computed(() => { const out: string[] = []; for (let d = f.day; d && d <= f.to! && out.length < 400; d = add(d, 1)) out.push(d); return out })
const noDay = computed(() => !!f.off && !!can.value[f.day] && between.value.every((d) => !free(d)))
watch(() => [whole.value, f.day, f.to, f.place], () => { paint.on = whole.value && f.day && f.to ? { kind: kind.value, from: f.day, to: f.to } : null; nextTick(() => place()) })
onMounted(() => { if (whole.value) paint.on = { kind: kind.value, from: f.day, to: f.to! } })
onUnmounted(() => { paint.on = null })
const offDay = computed(() => !!f.off && !f.whole && f.to === f.day && (placeOf(f.day) === 'away' || placeOf(f.day) === kind.value))

const wdays = ref<number[]>(f.days?.length ? [...f.days] : [wd(f.day)])
const weekly = computed(() => f.repeat === 'weekly' || f.repeat === 'biweekly')
/** A new date takes its weekday along, just as the server does */
watch(() => f.day, (d, was) => {
  if (!d || !was || !wdays.value.includes(wd(was))) return
  const same = dayKey(wdays.value) === old.days
  wdays.value = [...new Set(wdays.value.map((x) => (x === wd(was) ? wd(d) : x)))].sort()
  if (same) old.days = dayKey(wdays.value)
})
const dayKey = (l: number[]) => [...l].sort().join()
const old = { days: dayKey(wdays.value), repeat: f.repeat ?? '', until: f.until ?? null, title: f.title ?? '', day: f.day }
Object.assign(f, { title: f.title ?? '', location: f.location ?? '', note: f.note ?? '', repeat: f.repeat ?? '', until: f.until ?? null, reminder: f.reminder === undefined ? 15 : f.reminder, blocker: f.blocker ?? 0, private: !!f.private, with: f.with ?? [], guests: f.guests ?? [] })
const news = f.news
const head = computed(() => (look.value ? f.title : f.off ? (isNew ? t('calendar.new') : t(PLACES[kind.value].name)) : t(isNew ? 'calendar.new' : 'calendar.event')))
const more = ref(false), busy = ref(false), error = ref('')
const show = (on: unknown) => more.value || !!on
const everything = computed(() => more.value || !!(f.location && f.note && f.repeat && f.blocker && f.reminder !== 15))

const REP: Record<string, Key> = { '': 'calendar.never', daily: 'calendar.daily', weekly: 'calendar.weekly', biweekly: 'calendar.biweekly', monthly: 'calendar.monthly', yearly: 'calendar.yearly' }
const before = (k: Key) => t('calendar.before', { time: t(k) })
const REM = computed<[number | null, string][]>(() => [[null, t('calendar.noReminder')], [0, t('calendar.atStart')], [15, before('calendar.min15')], [60, before('calendar.hour1')], [1440, before('calendar.day1')]])
const BLK = [0, 15, 30, 45, 60, 90, 120]
const times = (from: number, to: number, own: number) => [...new Set([...Array.from({ length: Math.floor((to - from) / 15) + 1 }, (_, i) => from + i * 15), own])].sort((a, b) => a - b)
function setStart(v: number) { f.minutes = Math.min(f.minutes, 1440 - v); f.start = v }
const link = computed(() => { const l = (f.location ?? '').trim(); return /^https?:\/\/\S+$/i.test(l) ? l : null })

const inp = ref<HTMLInputElement>()
const q = ref(''), at = ref(0), contacts = ref<{ name: string; addr: string }[]>([]), focused = ref(false), up = ref(false)
function open() { focused.value = true; const b = inp.value!.getBoundingClientRect(); up.value = innerHeight - b.bottom < 260 && b.top > 260 }
const taken = ref<Record<number, 'busy' | 'away'>>({})
const why = (id: number) => (taken.value[id] === 'away' ? t(PLACES.away.name) : taken.value[id] ? t('calendar.busy') : '')
let wait = 0
/** The server says who is busy at this time without revealing with what */
watch(() => [f.day, f.start, f.minutes, f.off], () => {
  if (view || f.off || !colleagues().length) return
  window.clearTimeout(wait)
  wait = window.setTimeout(async () => {
    try { const r = await api<{ id: number; why: 'busy' | 'away' }[]>('GET', `/api/availability?day=${f.day}&start=${f.start}&minutes=${f.minutes}&skip=${f.id ?? 0}`); taken.value = Object.fromEntries(r.map((x) => [x.id, x.why])) } catch { taken.value = {} }
  }, 120)
}, { immediate: true })

const ids = computed(() => f.with!.map((w) => w.id))
const lot = computed(() => f.with!.length > 5)
const named = computed(() => (lot.value ? f.with!.filter((w) => w.out || why(w.id)) : f.with!))
const fine = computed(() => f.with!.filter((w) => !named.value.includes(w)))
type Pick = { key: string; all?: true; m?: CalMember; c?: { name: string; addr: string } }
const hit = (name: string) => name.toLowerCase().split(' ').some((x) => x.startsWith(q.value.trim().toLowerCase()))
const picks = computed<Pick[]>(() => {
  const rest = colleagues().filter((m) => !ids.value.includes(m.id)), text = q.value.trim()
  return [
    ...(!text && rest.length > 2 ? [{ key: 'all', all: true as const }] : []),
    ...rest.filter((m) => hit(m.name)).map((m) => ({ key: 'm' + m.id, m })),
    ...(text ? contacts.value.filter((c) => !f.guests!.some((g) => g.email === c.addr)).map((c) => ({ key: c.addr, c })) : []),
  ]
})
let ask = 0
watch(q, (v) => {
  at.value = 0; error.value = ''
  window.clearTimeout(ask)
  if (!v.trim()) { contacts.value = []; return }
  ask = window.setTimeout(async () => { const r = await suggest(v.trim(), 0); if (q.value === v) contacts.value = r }, 150)
})
function pick(p: Pick) {
  if (p.all) f.with!.push(...colleagues().filter((m) => !ids.value.includes(m.id)).map((m) => ({ id: m.id, out: false })))
  else if (p.m) f.with!.push({ id: p.m.id, out: false })
  else if (p.c) f.guests!.push({ email: p.c.addr, name: p.c.name })
  q.value = ''; inp.value?.focus()
}
/** false if the field holds something other than an address */
function typed(): boolean {
  const raw = q.value.trim().replace(/[,;]$/, '')
  if (!raw) return true
  const m = raw.match(/^"?([^"<]*?)"?\s*<([^>]+)>$/), email = (m ? m[2] : raw).trim().toLowerCase()
  if (!/^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(email)) return false
  if (!f.guests!.some((g) => g.email === email)) f.guests!.push({ email, name: m?.[1].trim() ?? '' })
  q.value = ''
  return true
}
function keys(e: KeyboardEvent) {
  const l = picks.value
  if (l.length && (e.key === 'ArrowDown' || e.key === 'ArrowUp')) { e.preventDefault(); at.value = (at.value + (e.key === 'ArrowDown' ? 1 : l.length - 1)) % l.length }
  else if (e.key === 'Enter' || ((e.key === ',' || e.key === ';') && q.value.trim())) {
    e.preventDefault()
    if (q.value.includes('@') && typed()) return
    if (l[at.value] && (q.value.trim() || e.key === 'Enter')) pick(l[at.value])
  } else if (e.key === 'Backspace' && !q.value) { if (f.guests!.length) f.guests!.pop(); else f.with!.pop() }
  else if (e.key === 'Escape' && focused.value && picks.value.length) { e.stopPropagation(); focused.value = false }
}
const GST: Record<string, Key> = { yes: 'calendar.yes', maybe: 'calendar.maybe', no: 'calendar.no', open: 'calendar.noAnswer' }
const GIC: Record<string, string> = { yes: 'check', no: 'x', maybe: 'help' }
const boxes = ref<{ id: number; name: string; address: string }[] | null>(null)
watch(() => f.guests!.length, async (n) => {
  if (!n || boxes.value || view) return
  try { boxes.value = (await api<any[]>('GET', '/api/mail/accounts')).filter((a) => !a.shared) } catch { boxes.value = [] }
}, { immediate: true })

async function run(do_: () => Promise<string | null>) {
  busy.value = true; error.value = ''
  try { const text = await do_(); if (text !== null) { close(); if (text) toast(text); await load() } } catch (e) { error.value = (e as Error).message } finally { busy.value = false }
}
/** A new rhythm always applies to all following events */
async function which(what: Parameters<typeof askScope>[1], rhythm = false): Promise<Record<string, string> | null> {
  if (isNew || !old.repeat) return {}
  const s = rhythm ? 'following' : await askScope(old.title, what)
  return s ? { scope: s, occ: old.day } : null
}
async function saveAway() {
  if (noDay.value) return
  if (f.whole) return run(async () => {
    if (f.absence) await api('DELETE', '/api/absences/' + f.absence)
    if (f.marked) await api('POST', '/api/presence', { kind: kind.value, from: f.marked.from, to: f.marked.to, set: false })
    const r = await api<{ tasks: number }>('POST', '/api/presence', { kind: kind.value, from: f.day, to: f.to })
    return r.tasks ? t('calendar.tasksLeft', { n: r.tasks }) : f.to! > f.day ? t('calendar.markUntil', { place: t(PLACES[kind.value].name), day: shortDay(f.to!) }) : t('general.saved')
  })
  await run(async () => {
    if (f.marked) await api('POST', '/api/presence', { kind: kind.value, from: f.marked.from, to: f.marked.to, set: false })
    await api(f.absence ? 'PATCH' : 'POST', '/api/absences' + (f.absence ? '/' + f.absence : ''), { day: f.day, ...(f.absence ? {} : { to: f.to }), start: f.start, minutes: f.minutes, kind: kind.value })
    return t('general.saved')
  })
}
async function save() {
  if (f.off) return saveAway()
  if (!f.title!.trim()) { root.value?.querySelector<HTMLElement>('.tit')?.focus(); return }
  if (q.value.trim() && !typed()) { error.value = t('calendar.notAnAddress', { text: q.value.trim() }); return }
  const rhythm = isNew || f.repeat !== old.repeat || (f.until || null) !== old.until || (weekly.value && dayKey(wdays.value) !== old.days)
  const sc = await which('calendar.askChange', rhythm)
  if (!sc) return
  const mails = f.guests!.filter((g) => !g.status).length
  await run(async () => {
    const r = await api<{ warning?: string | null }>(isNew ? 'POST' : 'PATCH', '/api/events' + (isNew ? '' : '/' + f.id), {
      title: f.title, day: f.day, start: f.start, minutes: f.minutes, location: f.location, note: f.note, ...(rhythm ? { repeat: f.repeat, days: weekly.value ? wdays.value : [], until: f.repeat ? f.until || null : null } : {}),
      reminder: f.reminder, blocker: f.blocker, private: f.private, with: ids.value, guests: f.guests!.map((g) => ({ email: g.email, name: g.name })), ...(isNew && f.origin ? { fromMail: f.origin } : {}), ...sc,
    })
    return r.warning || t(mails ? 'calendar.savedInvite' : 'general.saved')
  })
}
async function remove() {
  const gone = t(kind.value === 'home' ? 'calendar.homeDeleted' : 'calendar.awayDeleted')
  if (f.marked) {
    const m = f.marked, s = m.n > 1 ? await askScope(t(PLACES[kind.value].name), 'calendar.askDelete', m.n) : 'one'
    if (!s) return
    const days = { kind: kind.value, from: s === 'one' ? m.day : m.from, to: s === 'one' ? m.day : m.to }
    await run(async () => { await api('POST', '/api/presence', { ...days, set: false }); return '' })
    if (!error.value) toast(gone, async () => { try { await api('POST', '/api/presence', { ...days, set: true }) } catch (e) { toast((e as Error).message) } load() })
    return
  }
  if (f.off) {
    const id = f.absence
    close()
    drop({ url: '/api/absences/' + id, text: gone, hides: { absence: (a) => a.id === id }, reload: load })
    return hideGone()
  }
  const sc = await which('calendar.askDelete')
  if (!sc) return
  const id = f.id, day = old.day
  close()
  drop({ url: `/api/events/${id}?` + new URLSearchParams(sc), text: t(f.guests!.length && boxes.value?.length ? 'calendar.deletedGuests' : 'general.deleted'), hides: { event: (e) => e.id === id && (!sc.scope || (sc.scope === 'one' ? e.day === day : e.day >= day)) }, reload: load })
  hideGone()
}
async function decline() {
  const sc = await which('calendar.askDecline')
  if (!sc) return
  await run(async () => { await api('POST', `/api/events/${f.id}/decline`, sc); return '' })
  if (!error.value) toast(host.value ? t('calendar.declinedToast', { name: host.value.first }) : t('calendar.no'), async () => { await api('POST', `/api/events/${f.id}/decline`, { ...sc, back: true }); load() })
}
const dismiss = () => run(async () => { await api('POST', `/api/events/${f.id}/dismiss`); return '' })
const host = computed(() => member(f.owner ?? 0))

const root = ref<HTMLElement>()
const back = document.activeElement as HTMLElement | null
function close() { cal.form = null; back?.isConnected && back.focus?.() }
const pos = ref<Record<string, string>>({ visibility: 'hidden' })
function place() {
  const p = root.value
  if (!p || cal.narrow) { pos.value = {}; return }
  // While a period is being chosen the window stays, otherwise the second click would hit something else
  if (f.off && isNew && pos.value.top) { pos.value = { left: pos.value.left, top: Math.max(10, Math.min(parseFloat(pos.value.top), innerHeight - p.offsetHeight - 10)) + 'px' }; return }
  const a = f.away ? null : document.querySelector(whole.value ? `.k-dh[data-d="${f.marked?.day ?? f.day}"], .k-md[data-d="${f.marked?.day ?? f.day}"]` : isNew ? '.k-ghost.draft' : f.absence ? `[data-ev="a${f.absence}"]` : `[data-ev="${f.id}@${old.day}"]`) ?? document.querySelector('.hact')
  const r = a?.getBoundingClientRect(), w = p.offsetWidth, h = p.offsetHeight
  const x = !r ? innerWidth / 2 - w / 2 : r.right + w + 18 < innerWidth ? r.right + 8 : r.left - w - 8
  const y = Math.min(r ? (r.height > 30 && r.top < 100 && a?.matches('.hact, .k-dh') ? r.bottom + 8 : r.top - 10) : 120, innerHeight - h - 10)
  pos.value = { left: Math.max(10, x) + 'px', top: Math.max(10, y) + 'px' }
}
const ro = new ResizeObserver(place)
onMounted(async () => {
  await nextTick(); place(); ro.observe(root.value!)
  // Must be visible before it can take focus
  await nextTick()
  const el = isNew ? root.value?.querySelector<HTMLElement>('.tit') : root.value
  el?.focus({ preventScroll: true })
})
watch(() => f.day, () => nextTick(place))
onUnmounted(() => { ro.disconnect(); window.clearTimeout(wait); window.clearTimeout(ask) })
</script>

<template>
  <Teleport to="body">
    <div class="k-pback" :class="{ sheet: cal.narrow }" @pointerdown.self="close"></div>
    <div ref="root" class="k-pop" :class="{ asked: scope.ask, look }" role="dialog" :aria-label="f.off ? t(PLACES[kind].name) : f.title || t('calendar.new')" tabindex="-1" :style="pos" @keydown.esc="!scope.ask && close()" @keydown.tab="keepTab(root!, $event)">
      <div class="dh"><b :class="{ off: f.cancelled }">{{ head }}</b><IconButton icon="x" :title="t('general.close')" @click="close" /></div>
      <template v-if="look">
        <div class="db lk-b">
          <div v-if="error" class="err">{{ error }}</div>
          <span v-if="news" class="k-tag">{{ view && news.kind === 'changed' ? t('calendar.byHost', { name: host?.first ?? '', news: newsText(news) }) : newsText(news) }}</span>
          <p><Icon name="cal" />{{ shortDay(f.day) }}, {{ span(f) }}</p>
          <a v-if="link" class="btn lk-join" :href="link" target="_blank" rel="noopener noreferrer"><Icon name="video" /> {{ t('calendar.openVideo') }}</a>
          <p v-else-if="f.location"><Icon :name="/:\s*\+?[\d\s\/()-]{6,}$/.test(f.location) ? 'call' : 'pin'" /><span>{{ f.location }}</span></p>
          <p v-if="f.repeat"><Icon name="repeat" />{{ t(REP[f.repeat]) }}</p>
          <p v-if="f.blocker"><Icon name="clock" />{{ t('calendar.buffer') }}: {{ t('calendar.each', { time: duration(f.blocker) }) }}</p>
          <p v-if="f.private"><Icon name="lock" />{{ t('general.private') }}</p>
          <p v-if="f.note" class="pre"><Icon name="text" /><span>{{ f.note }}</span></p>
          <p v-if="f.origin"><OriginLink :origin="f.origin" @open="close" /></p>
          <div v-if="f.with!.length || f.guests!.length || view" class="lk-p">
            <div v-if="host"><PersonFace :person="host" /><span class="n">{{ host.id === state.me.id ? t('calendar.you') : host.name }}</span><small v-if="view">{{ t(f.cancelled ? 'calendar.hasCancelled' : 'calendar.invited', { name: host.first }) }}</small></div>
            <div v-for="w in f.with" :key="w.id"><PersonFace v-if="member(w.id)" :person="member(w.id)!" /><span class="n" :class="{ no: w.out }">{{ w.id === state.me.id ? t('calendar.you') : member(w.id)?.name }}</span><small v-if="w.out">{{ t('calendar.no') }}</small></div>
            <div v-for="g in f.guests" :key="g.email"><i class="g"><Icon :name="GIC[g.status ?? ''] ?? 'mail'" /></i><span class="n" :class="{ no: g.status === 'no' }">{{ g.name || g.email }}</span><small v-if="g.status">{{ t(GST[g.status]) }}</small></div>
          </div>
        </div>
        <div v-if="view" class="df foot"><button type="button" class="btn" :disabled="busy" @click="f.cancelled ? dismiss() : decline()">{{ f.cancelled ? t('calendar.dismiss') : t('calendar.decline') }}</button></div>
        <div v-else class="df foot"><button type="button" class="btn" :disabled="busy" @click="remove">{{ t('general.delete') }}</button><span></span><button type="button" class="btn" @click="edit"><Icon name="pen" /> {{ t('general.edit') }}</button></div>
      </template>
      <form v-else @submit.prevent="save">
        <div class="db">
        <div v-if="error" class="err">{{ error }}</div>
        <ChoiceBar v-if="isNew && !f.origin && !f.away" class="two" :model-value="f.off ? kind : 'event'" :options="[['event', t('calendar.event')], ['away', t('calendar.away')], ['home', t('calendar.home')]]" :label="t('calendar.kind')" @update:model-value="choose($event)" />
        <input v-if="!f.off" v-model="f.title" class="inp tit" :placeholder="t('calendar.title')" :aria-label="t('calendar.title')" maxlength="200" autocomplete="off">
        <OriginLink v-if="!isNew && !f.off" :origin="f.origin" class="up" @open="close" />
        <template v-if="f.off">
          <SwitchRow v-model="f.whole!" :label="t('calendar.wholeDay')" />
          <RangePick v-model:from="f.day" v-model:to="f.to!" :cols="cols" :open="free" :one="!!f.absence && !f.whole" @month="loadMonth" />
        </template>
        <div v-if="!whole" :class="f.off ? 'g2' : 'g3'">
          <input v-if="!f.off" v-model="f.day" class="inp" type="date" :aria-label="t('calendar.day')" required>
          <select class="inp" :aria-label="t('calendar.start')" :value="f.start" @change="setStart(Number(($event.target as HTMLSelectElement).value))"><option v-for="m in times(0, 1425, f.start)" :key="m" :value="m">{{ tm(m) }}</option></select>
          <select class="inp" :aria-label="t('calendar.end')" :value="f.start + f.minutes" @change="f.minutes = Number(($event.target as HTMLSelectElement).value) - f.start"><option v-for="m in times(f.start + 15, 1440, f.start + f.minutes)" :key="m" :value="m">{{ tm(m) }}</option></select>
        </div>
        <DayLook v-if="f.away && isNew" :day="f.day" :start="f.start" :minutes="f.minutes" />
        <p v-if="noDay" class="k-offday">{{ t('calendar.noWorkday') }}</p>
        <p v-if="offDay" class="k-offday">{{ t(placeOf(f.day) === 'away' ? 'calendar.alreadyAway' : 'calendar.alreadyHome') }}</p>
        <template v-if="!f.off">
        <div class="k-who" @click.self="inp?.focus()">
          <span v-if="lot && fine.length" class="k-chip" :title="fine.map((w) => member(w.id)?.first).join(', ')"><i><Icon name="people" /></i>{{ t('calendar.haveTime', { n: fine.length }) }}<button type="button" :aria-label="t('calendar.removeAll')" @click="f.with = named.slice()"><Icon name="x" /></button></span>
          <span v-for="w in named" :key="w.id" class="k-chip" :class="{ bad: why(w.id) || w.out }"><PersonFace v-if="member(w.id)" :person="member(w.id)!" />{{ member(w.id)?.first }}{{ w.out ? ' · ' + t('calendar.no') : why(w.id) ? ' · ' + why(w.id) : '' }}<button type="button" :aria-label="t('calendar.remove', { name: member(w.id)?.first ?? '' })" @click="f.with!.splice(f.with!.indexOf(w), 1)"><Icon name="x" /></button></span>
          <span v-for="(g, i) in f.guests" :key="g.email" class="k-chip" :class="g.status" :title="g.email + (g.status ? ' · ' + t(GST[g.status]) : '')"><i><Icon :name="GIC[g.status ?? ''] ?? 'mail'" /></i>{{ g.name || g.email }}<button type="button" :aria-label="t('calendar.remove', { name: g.name || g.email })" @click="f.guests!.splice(i, 1)"><Icon name="x" /></button></span>
          <button v-if="f.guest && !f.guests!.some((g) => g.email === f.guest!.email)" type="button" class="k-invite" :title="f.guest.email" @click.stop="f.guests!.push({ ...f.guest })"><Icon name="plus" />{{ t('calendar.suggestInvite', { name: f.guest.name || f.guest.email }) }}</button>
          <input ref="inp" v-model="q" :placeholder="f.with!.length || f.guests!.length ? '' : state.single ? t('calendar.inviteMail') : t('calendar.invitePeople')" :aria-label="t('calendar.invite')" autocomplete="off" data-bwignore data-1p-ignore data-lpignore="true" spellcheck="false" autocapitalize="none" role="combobox" :aria-expanded="focused && picks.length > 0" @focus="open" @input="open" @blur="focused = false" @keydown="keys">
          <div v-if="focused && picks.length" class="k-sug" :class="{ up }" role="listbox">
            <button v-for="(p, i) in picks" :key="p.key" type="button" role="option" :aria-selected="i === at" :class="{ on: i === at }" tabindex="-1" @mousedown.prevent="pick(p)" @mouseenter="at = i">
              <template v-if="p.all"><i><Icon name="people" /></i>{{ t('calendar.everyone') }}</template>
              <template v-else-if="p.m"><PersonFace :person="p.m" />{{ p.m.name }}<small v-if="why(p.m.id)">{{ why(p.m.id) }}</small></template>
              <template v-else><i><Icon name="mail" /></i><span>{{ p.c!.name || p.c!.addr }}</span><small v-if="p.c!.name" class="m">{{ p.c!.addr }}</small></template>
            </button>
          </div>
        </div>
        <template v-if="f.guests!.length && boxes">
          <small v-if="!boxes.length" class="help errtxt">{{ t('calendar.noMailbox') }}</small>
        </template>
        <div v-if="show(f.location)" class="one k-loc"><input v-model="f.location" class="inp" :placeholder="t('calendar.place')" :aria-label="t('calendar.place')" maxlength="300"><a v-if="link" class="ib" :href="link" target="_blank" rel="noopener noreferrer" :title="t('calendar.openVideo')" :aria-label="t('calendar.openVideo')"><Icon name="video" /></a></div>
        <textarea v-if="show(f.note)" v-model="f.note" :rows="Math.max(2, Math.min(6, f.note!.split('\n').length))" class="inp one" :placeholder="t('calendar.note')" :aria-label="t('calendar.note')" maxlength="5000"></textarea>
        <SwitchRow v-model="f.private!" :label="t('general.private')" :hint="t(state.single ? 'general.privateAlone' : 'general.privateHint')" />
        <div class="g2">
          <label v-if="show(f.repeat)"><span class="lab">{{ t('calendar.repeat') }}</span><select v-model="f.repeat" class="inp"><option v-for="(l, k) in REP" :key="k" :value="k">{{ t(l) }}</option></select></label>
          <WeekdayPick v-if="weekly" v-model="wdays" style="grid-column: 1 / -1; order: 1" />
          <label v-if="f.repeat"><span class="lab">{{ t('calendar.untilOptional') }}</span><input v-model="f.until" class="inp" type="date" :min="f.day"></label>
          <label v-if="show(f.reminder !== 15)" style="order:2"><span class="lab">{{ t('calendar.reminder') }}</span><select v-model="f.reminder" class="inp"><option v-for="[v, l] in REM" :key="l" :value="v">{{ l }}</option></select></label>
          <label v-if="show(f.blocker)" style="order:2"><span class="lab">{{ t('calendar.buffer') }}</span><select v-model="f.blocker" class="inp"><option v-for="m in BLK" :key="m" :value="m">{{ m ? t('calendar.each', { time: duration(m) }) : t('calendar.noBuffer') }}</option></select></label>
        </div>
        <p v-if="f.repeat && !f.private" class="k-offday">{{ t('general.workOnly') }}</p>
        </template>
        </div>
        <div class="df foot"><button v-if="!isNew" type="button" class="btn" :disabled="busy" @click="remove">{{ t('general.delete') }}</button><button v-if="!everything && !f.off" type="button" class="btn" @click="more = true">{{ t('calendar.moreFields') }}</button><span></span><button type="submit" class="btn sug" :disabled="busy || offDay || noDay">{{ t('general.save') }}</button></div>
      </form>
    </div>
  </Teleport>
</template>
