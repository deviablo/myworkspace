<!-- Phone: continuous day list; empty days are collapsed -->
<script setup lang="ts">
import { computed, nextTick, onMounted, ref, watch } from 'vue'
import Icon from '../components/Icon.vue'
import { state } from '../api'
import { t } from '../i18n'
import { dayRange, longDay, month, weekdayShort } from '../i18n/format'
import { tk } from '../tasks/store'
import DayMarks from './DayMarks.vue'
import { sheet } from './sheet'
import { type Absence, awayAt, cal, type CalEvent, dayNo, load, marks, member, openAbsence, openEvent, openMark, placeOf, PLACES, range, span, subOf, wd } from './store'
import { checkSlot, openSlot, type SlotX } from './tasks'

type Card = { key: string; start: number; end: number; title: string; sub: string; color?: string; e?: CalEvent; s?: SlotX; a?: Absence }
const card = (key: string, x: { start: number; minutes: number; title: string }, sub: (string | undefined)[], more: Partial<Card> = {}): Card => ({ key, start: x.start, end: x.start + x.minutes, title: x.title, sub: [span(x), ...sub].filter(Boolean).join(' · '), ...more })
const cards = (d: string): Card[] => [
  ...cal.events.filter((e) => e.day === d).map((e) => card('e' + e.id, e, [e.cancelled ? t('calendar.cancelled') : '', e.location, people(e)], { e })),
  ...cal.slots.filter((s) => s.day === d).map((s) => card('t' + s.task + (s.occ ?? ''), s, [], { s })),
  ...awayAt(d).map((a) => card('a' + a.id, { ...a, title: t(PLACES[a.kind].name) }, [], { a })),
  ...cal.feed.filter((f) => f.day === d).map((f) => card('f' + f.id, f, [subOf(f.sub)?.name], { color: subOf(f.sub)?.color })),
  // Shared events are already listed as my own
  ...cal.others.filter((o) => o.day === d && !cal.events.some((e) => e.day === d && e.start === o.start && e.minutes === o.minutes && e.title === o.title && [e.owner, ...e.with.map((w) => w.id)].includes(o.who))).map((o, i) => card('o' + o.who + i, { ...o, title: o.title ?? t(o.away ? 'calendar.away' : 'calendar.busy') }, [member(o.who)?.first], { color: member(o.who)?.color })),
].sort((a, b) => a.start - b.start)
function people(e: CalEvent) {
  const ids = [e.owner, ...e.with.filter((w) => !w.out).map((w) => w.id)].filter((id) => id !== state.me.id)
  return ids.length > 3 ? t('calendar.people', { n: ids.length + 1 }) : ids.map((id) => member(id)?.first).join(' · ')
}

type Row = { t: 'month'; key: string; label: string } | { t: 'gap'; key: string; label: string } | { t: 'day'; key: string; list: Card[] }
const rows = computed<Row[]>(() => {
  const out: Row[] = []
  let gap: string[] = []
  const flush = () => {
    if (!gap.length) return
    const a = gap[0], b = gap[gap.length - 1]
    out.push({ t: 'gap', key: 'g' + a, label: t('calendar.nothingAt', { days: dayRange(a, b) }) })
    gap = []
  }
  range(cal.anchor, cal.phoneDays).forEach((d, i) => {
    if (i && dayNo(d) === 1) { flush(); out.push({ t: 'month', key: 'm' + d, label: month(d) + (d.slice(0, 4) === cal.today.slice(0, 4) ? '' : ' ' + d.slice(0, 4)) }) }
    const list = cards(d)
    if (!list.length && d !== cal.today && !placeOf(d) && !marks(d).length) { gap.push(d); return }
    flush()
    out.push({ t: 'day', key: d, list })
  })
  flush()
  return out
})
const nowAt = (l: Card[]) => { const i = l.findIndex((c) => c.start >= cal.now); return i < 0 ? l.length : i }
const sprint = (d: string) => (tk.sprint.running && tk.sprint.days.includes(d) ? (d < cal.today ? 'was' : 'is') : '')

const root = ref<HTMLElement>()
let more = false
function scroll() {
  const el = root.value
  if (!el) return
  let d = cal.anchor
  for (const x of el.querySelectorAll<HTMLElement>('[data-day]')) { if (x.offsetTop - el.offsetTop > el.scrollTop + 4) break; d = x.dataset.day! }
  cal.phoneTop = d
  if (!more && !cal.loading && cal.phoneDays < 366 && el.scrollTop + el.clientHeight > el.scrollHeight - 600) { more = true; cal.phoneDays += 28; load().finally(() => { more = false }) }
}
watch(() => [cal.jump, cal.anchor], () => nextTick(() => { root.value?.scrollTo({ top: 0 }); scroll() }))
watch(rows, () => nextTick(scroll))
onMounted(() => nextTick(scroll))
const tapDay = (d: string) => { sheet.day = d }
</script>

<template>
  <div ref="root" class="k-agenda" @scroll.passive="scroll">
    <template v-for="r in rows" :key="r.key">
      <h2 v-if="r.t === 'month'" class="k-amon" :data-day="r.key.slice(1)">{{ r.label }}</h2>
      <div v-else-if="r.t === 'gap'" class="k-agap">{{ r.label }}</div>
      <div v-else class="k-aday" :class="{ today: r.key === cal.today }" :data-day="r.key">
        <button type="button" class="k-adate" :class="sprint(r.key)" :aria-label="t('calendar.dayMenu', { day: longDay(r.key) })" @click="tapDay(r.key)"><small>{{ weekdayShort(wd(r.key)) }}</small><b>{{ dayNo(r.key) }}</b></button>
        <div class="k-alist">
          <div v-if="placeOf(r.key) || marks(r.key).length" class="k-around"><button v-if="placeOf(r.key)" type="button" class="k-here" :class="placeOf(r.key)!" @click="openMark(r.key)"><Icon :name="PLACES[placeOf(r.key)!].icon" />{{ t(PLACES[placeOf(r.key)!].name) }}</button><DayMarks :day="r.key" /></div>
          <template v-for="(c, i) in r.list" :key="c.key">
            <div v-if="r.key === cal.today && i === nowAt(r.list)" class="k-anow"></div>
            <button v-if="c.e" type="button" class="k-ac" :class="{ priv: c.e.private, dim: r.key < cal.today || (r.key === cal.today && c.end <= cal.now), off: c.e.cancelled }" @click="openEvent(c.e)"><span class="w"><b>{{ c.title }}</b><small>{{ c.sub }}</small></span><Icon v-if="c.e.private" name="lock" /><Icon v-if="c.e.repeat" name="repeat" /><i v-if="c.e.news" class="k-news"></i></button>
            <div v-else-if="c.s" class="k-ac task" :class="{ priv: c.s.private, done: c.s.done, missed: c.s.missed }" role="button" tabindex="0" @click="openSlot(c.s)" @keydown.enter.self="openSlot(c.s)">
              <span class="w"><b>{{ c.title }}</b><small>{{ c.sub }}</small></span><Icon v-if="c.s.private" name="lock" /><Icon v-if="c.s.repeat" name="repeat" />
              <span v-if="c.s.missed" class="k-back" :title="t('calendar.leftOver')">↩</span>
              <button v-else type="button" class="k-tick" :class="{ on: c.s.done }" :disabled="r.key < cal.today" :aria-label="t(c.s.done ? 'calendar.uncheck' : 'calendar.check', { title: c.title })" :aria-pressed="c.s.done" @click.stop="checkSlot(c.s)"><Icon name="check" /></button>
            </div>
            <button v-else-if="c.a" type="button" class="k-ac gone" :class="{ home: c.a.kind === 'home', dim: r.key < cal.today || (r.key === cal.today && c.end <= cal.now) }" @click="openAbsence(c.a)"><span class="w"><b>{{ c.title }}</b><small>{{ c.sub }}</small></span><Icon :name="PLACES[c.a.kind].icon" /></button>
            <div v-else class="k-ac other" :style="{ '--c': c.color }"><span class="w"><b>{{ c.title }}</b><small>{{ c.sub }}</small></span></div>
          </template>
          <div v-if="r.key === cal.today && r.list.length && nowAt(r.list) === r.list.length" class="k-anow"></div>
          <div v-if="r.key === cal.today && !r.list.length" class="k-none">{{ t('calendar.nothing') }}</div>
        </div>
      </div>
    </template>
  </div>
</template>
