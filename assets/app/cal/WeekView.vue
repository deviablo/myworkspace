<!-- Events are coloured blocks, tasks white cards, colleagues narrow strips on the right -->
<script setup lang="ts">
import { computed, nextTick, onMounted, ref, watch } from 'vue'
import Icon from '../components/Icon.vue'
import PersonFace from '../components/PersonFace.vue'
import { state } from '../api'
import { t } from '../i18n'
import { weekdayShort } from '../i18n/format'
import DayMarks from './DayMarks.vue'
import { drag, minuteAt, PX, startDrag, startNew, startResize } from './drag'
import { tk } from '../tasks/store'
import { wasDragged } from '../drag'
import PlaceButton from './PlaceButton.vue'
import { type Absence, awayAt, cal, type CalEvent, columns, dayNo, isPast, member, monday, moveAbsence, moveEvent, newEvent, newsText, openAbsence, openEvent, placeOf, PLACES, range, span, subOf, tm, wd, weekNo } from './store'
import { checkSlot, limitOf, moveSlot, openSlot, type SlotX } from './tasks'

const days = computed(() => range(monday(cal.anchor), 7))
const root = ref<HTMLElement>()
const hours = Array.from({ length: 24 }, (_, h) => h)

const opened = ref('')
async function open() {
  const w = days.value[0]
  if (!cal.loaded || cal.loading || opened.value === w) return
  opened.value = w
  await nextTick()
  const first = Math.min(480, ...[...cal.events, ...cal.slots, ...cal.feed].filter((x) => days.value.includes(x.day)).map((x) => x.start - ('blocker' in x ? x.blocker : 0)))
  root.value?.scrollTo({ top: Math.max(0, (first / 60) * PX - 12) })
}
onMounted(open)
watch(() => [days.value[0], cal.loading], open)

type Box = { key: string; start: number; minutes: number; e?: CalEvent; s?: SlotX; f?: (typeof cal.feed)[number] }
const boxes = computed(() => Object.fromEntries(days.value.map((d) => [d, columns<Box>([
  ...cal.events.filter((e) => e.day === d).map((e) => ({ key: 'e' + e.id, start: e.start, minutes: e.minutes, e })),
  ...cal.slots.filter((s) => s.day === d).map((s) => ({ key: 't' + s.task + (s.occ ?? ''), start: s.start, minutes: s.minutes, s })),
  ...cal.feed.filter((f) => f.day === d).map((f) => ({ key: 'f' + f.id, start: f.start, minutes: f.minutes, f })),
])])))
const laneW = 12
const inset = computed(() => cal.shown.length * laneW)
const y = (m: number) => (m / 60) * PX
/** Room on the left for the absence line where entries overlap one; side-by-side entries shift together */
const AWAY_W = 20
const gutter = (d: string, b: { from: number; to: number }) => (awayAt(d).some((a) => a.start < b.to && a.start + a.minutes > b.from) ? AWAY_W : 0)
const side = (b: { col: number; cols: number; from: number; to: number }, d: string) => { const g = gutter(d, b), w = `(100% - ${inset.value + g}px)`; return { left: `calc(${w} * ${b.col / b.cols} + ${g + 2}px)`, width: `calc(${w} / ${b.cols} - 4px)` } }
const now = (b: { key: string; day?: string; start: number; minutes: number }) => (drag.size?.key === b.key ? drag.size : b)
const place = (b: { key: string; start: number; minutes: number; col: number; cols: number; from: number; to: number }, d: string) => ({ top: y(now(b).start) + 1 + 'px', height: y(now(b).minutes) - 2 + 'px', ...side(b, d) })
const blockers = (e: CalEvent) => (e.blocker ? [[Math.max(0, e.start - e.blocker), e.start], [e.start + e.minutes, Math.min(1440, e.start + e.minutes + e.blocker)]].filter(([a, b]) => b > a) : [])
const people = (e: CalEvent) => [e.owner, ...e.with.filter((w) => !w.out).map((w) => w.id)].filter((id) => id !== state.me.id)

const lanes = (d: string) => cal.shown.flatMap((id, i) => {
  const m = member(id)
  if (!m) return []
  const at = { right: laneW * (cal.shown.length - 1 - i) + 1 + 'px', width: laneW - 2 + 'px', '--c': m.color }
  if (cal.presence[d]?.people.some((p) => p.id === id && p.place === 'away')) return [{ key: id + 'weg', away: true, tip: `${t('calendar.away')}\n${m.name}`, style: at }]
  return cal.others.filter((o) => o.who === id && o.day === d).map((o, n) => ({ key: `${id}-${n}`, away: !!o.away, tip: [o.title ?? t(o.away ? 'calendar.away' : 'calendar.busy'), span(o), o.location, m.name].filter(Boolean).join('\n'), style: { ...at, top: y(o.start) + 1 + 'px', height: y(o.minutes) - 2 + 'px' } }))
})

function clickDay(e: MouseEvent, day: string) { if (!wasDragged()) newEvent({ day, start: minuteAt(e.currentTarget as HTMLElement, e.clientY, 60) }) }
function clickEvent(e: CalEvent) { if (!wasDragged()) openEvent(e) }
function grabEvent(ev: PointerEvent, e: CalEvent) { if (e.host && e.id > 0) startDrag(ev, { label: e.title, minutes: e.minutes, drop: (at, copy) => { if (at !== 'tray') moveEvent(e, at, copy) } }, true) }
function grabSlot(ev: PointerEvent, s: SlotX) { if (!s.done && !s.missed) startDrag(ev, { label: s.title, minutes: s.minutes, until: limitOf(s.team), tray: true, drop: (at) => moveSlot(s, at) }, true) }
function sizeEvent(ev: PointerEvent, key: string, e: CalEvent, edge: 'top' | 'end') { startResize(ev, { key, start: e.start, minutes: e.minutes }, edge, { from: 0, to: 1440 }, (start, minutes) => moveEvent(e, { day: e.day, start, minutes }, false)) }
function sizeSlot(ev: PointerEvent, key: string, s: SlotX, edge: 'top' | 'end') {
  const others = cal.slots.filter((o) => o !== s && o.day === s.day), stop = s.start + s.minutes
  startResize(ev, { key, start: s.start, minutes: s.minutes }, edge, {
    from: Math.max(0, ...others.map((o) => o.start + o.minutes).filter((m) => m <= s.start)), to: Math.min(1440, ...others.map((o) => o.start).filter((m) => m >= stop)), steps: tk.durations,
  }, (start, minutes) => moveSlot(s, { day: s.day, start, minutes }))
}
const EDGES = ['top', 'end'] as const
const awayBox = (a: Absence) => { const x = now({ key: 'a' + a.id, start: a.start, minutes: a.minutes }); return { top: y(x.start) + 'px', height: y(x.minutes) + 'px' } }
function clickAway(a: Absence) { if (!wasDragged()) openAbsence(a) }
function grabAway(ev: PointerEvent, a: Absence) { startDrag(ev, { label: t(PLACES[a.kind].name), minutes: a.minutes, drop: (at) => { if (at !== 'tray') moveAbsence(a, at) } }, true) }
function sizeAway(ev: PointerEvent, a: Absence, edge: 'top' | 'end') { startResize(ev, { key: 'a' + a.id, start: a.start, minutes: a.minutes }, edge, { from: 0, to: 1440 }, (start, minutes) => moveAbsence(a, { day: a.day, start, minutes })) }
function clickSlot(s: SlotX) { if (!wasDragged()) openSlot(s) }
</script>

<template>
  <div ref="root" class="k-scroll">
    <div class="k-head">
      <div class="k-kw" :title="t('calendar.weekNoLong', { n: weekNo(days[0]) })">{{ t('calendar.weekNoShort') }}<b>{{ weekNo(days[0]) }}</b></div>
      <div v-for="d in days" :key="d" class="k-dh" :class="{ today: d === cal.today, past: d < cal.today }" :data-d="d">
        {{ weekdayShort(wd(d)) }}
        <div class="k-nr"><PlaceButton :day="d" kind="home" /><b :aria-current="d === cal.today ? 'date' : undefined">{{ dayNo(d) }}</b><PlaceButton :day="d" kind="away" /></div>
        <DayMarks :day="d" />
      </div>
    </div>
    <div class="k-grid">
      <div class="k-hours" aria-hidden="true"><div v-for="h in hours" :key="h">{{ h ? h + ':00' : '' }}</div></div>
      <div v-for="d in days" :key="d" class="k-day" :class="{ today: d === cal.today, past: d < cal.today, away: placeOf(d) === 'away', no: drag.no === d }" :data-d="d" @pointerdown="startNew($event, (day, start, minutes) => newEvent({ day, start, minutes }))" @click.self="clickDay($event, d)">
        <template v-for="b in boxes[d]" :key="b.key">
          <template v-if="b.e">
            <div v-for="[a, z] in blockers(b.e)" :key="a" class="k-blk" :class="{ priv: b.e.private }" :title="t('calendar.blocker')" :style="{ top: y(a) + 'px', height: y(z - a) + 'px', ...side(b, d) }"></div>
            <div class="k-ev" :class="{ priv: b.e.private, dim: isPast(b.e), off: b.e.cancelled, grab: b.e.host, tiny: now(b).minutes < 45, sizing: drag.size?.key === b.key }" :style="place(b, d)" :data-ev="`${b.e.id}@${d}`" role="button" tabindex="0" :title="`${b.e.title} · ${span(b.e)}`"
              @pointerdown="grabEvent($event, b.e)" @click="clickEvent(b.e)" @keydown.enter.self.prevent="openEvent(b.e)" @keydown.space.self.prevent="openEvent(b.e)">
              <b>{{ b.e.title }}</b><span class="t">{{ b.e.cancelled ? t('calendar.cancelled') : drag.size?.key === b.key ? span(drag.size) : tm(b.start) }}</span>
              <span v-if="b.minutes >= 45" class="k-ics"><template v-if="people(b.e).length > (b.cols > 1 ? 1 : 3)"><Icon name="people" /><b>{{ people(b.e).length + 1 }}</b></template><template v-else><PersonFace v-for="id in people(b.e)" :key="id" :person="member(id) ?? { id, name: '?', color: 'var(--muted)' }" /></template><Icon v-if="b.e.guests.length" name="mail" /><Icon v-if="b.e.private" name="lock" /><Icon v-if="b.e.repeat" name="repeat" /></span>
              <i v-if="b.e.news" class="k-news" :title="newsText(b.e.news)"></i>
              <template v-if="b.e.host && b.e.id > 0"><i v-for="edge in EDGES" :key="edge" class="k-grip" :class="edge" @pointerdown.stop="sizeEvent($event, b.key, b.e, edge)"></i></template>
            </div>
          </template>
          <div v-else-if="b.f" class="k-ev feed" :class="{ dim: isPast(b.f), tiny: b.minutes < 45 }" :style="{ ...place(b, d), '--c': subOf(b.f.sub)?.color }" :data-tip="[b.f.title, span(b.f), b.f.location, subOf(b.f.sub)?.name].filter(Boolean).join('\n')"><b>{{ b.f.title }}</b><span class="t">{{ tm(b.start) }}</span></div>
          <div v-else-if="b.s" class="k-task" :class="{ priv: b.s.private, tiny: now(b).minutes < 45, sizing: drag.size?.key === b.key, done: b.s.done, missed: b.s.missed }" :style="place(b, d)" role="button" tabindex="0" :title="`${b.s.title} · ${span(b.s)}`"
            @pointerdown="grabSlot($event, b.s)" @click="clickSlot(b.s)" @keydown.enter.self.prevent="openSlot(b.s)" @keydown.space.self.prevent="openSlot(b.s)">
            <span v-if="b.s.missed" class="k-back" :title="t('calendar.leftOver')">↩</span>
            <button v-else type="button" class="k-tick" :class="{ on: b.s.done }" :disabled="d < cal.today" :aria-label="t(b.s.done ? 'calendar.uncheck' : 'calendar.check', { title: b.s.title })" :aria-pressed="b.s.done" @click.stop="checkSlot(b.s)"><Icon name="check" /></button>
            <span class="w">{{ drag.size?.key === b.key ? span(drag.size) : b.s.title }}</span>
            <span v-if="b.s.repeat || b.s.private" class="k-ics"><Icon v-if="b.s.private" name="lock" /><Icon v-if="b.s.repeat" name="repeat" /></span>
            <template v-if="!b.s.done && !b.s.missed"><i v-for="edge in EDGES" :key="edge" class="k-grip" :class="edge" @pointerdown.stop="sizeSlot($event, b.key, b.s, edge)"></i></template>
          </div>
        </template>
        <div v-for="a in awayAt(d)" :key="'a' + a.id" class="k-off" :class="{ home: a.kind === 'home', dim: isPast(a), sizing: drag.size?.key === 'a' + a.id }" :style="awayBox(a)" :data-ev="`a${a.id}`" role="button" tabindex="0" :title="`${t(PLACES[a.kind].name)} · ${span(now({ key: 'a' + a.id, start: a.start, minutes: a.minutes }))}`"
          @pointerdown="grabAway($event, a)" @click="clickAway(a)" @keydown.enter.prevent="openAbsence(a)" @keydown.space.prevent="openAbsence(a)">
          <span><Icon :name="PLACES[a.kind].icon" /></span><i v-for="edge in EDGES" :key="edge" class="k-grip" :class="edge" @pointerdown.stop="sizeAway($event, a, edge)"></i>
        </div>
        <div v-for="l in lanes(d)" :key="l.key" class="k-lane" :class="{ away: l.away }" :style="l.style" tabindex="0" role="img" :data-tip="l.tip" :aria-label="l.tip.replaceAll('\n', ', ')"></div>
        <div v-if="d === cal.today" class="k-now" :style="{ top: y(cal.now) + 'px' }"></div>
        <div v-if="drag.at?.day === d" class="k-ghost" :style="{ top: y(drag.at.start) + 1 + 'px', height: y(drag.at.minutes) - 2 + 'px' }">{{ span(drag.at) }}</div>
        <div v-else-if="cal.form && !cal.form.id && !cal.form.absence && !cal.form.whole && cal.form.day === d" class="k-ghost draft" :style="{ top: y(cal.form.start) + 1 + 'px', height: y(cal.form.minutes) - 2 + 'px' }">{{ cal.form.off ? t(PLACES[cal.form.place ?? 'away'].name) : cal.form.title || t('calendar.new') }}</div>
      </div>
    </div>
  </div>
</template>
