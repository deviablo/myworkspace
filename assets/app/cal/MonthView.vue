<script setup lang="ts">
import { computed } from 'vue'
import { t } from '../i18n'
import { longDay, weekdays } from '../i18n/format'
import DayMarks from './DayMarks.vue'
import PlaceButton from './PlaceButton.vue'
import { add, awayAt, cal, dayNo, isPast, monday, placeOf, PLACES, range, subOf, tm, weekNo } from './store'

const month = computed(() => cal.anchor.slice(0, 7))
const cells = computed(() => { const from = monday(month.value + '-01'); let n = 28; while (add(from, n).slice(0, 7) === month.value) n += 7; return range(from, n) })
const list = (d: string) => [
  ...cal.events.filter((e) => e.day === d).map((e) => ({ key: 'e' + e.id, start: e.start, title: e.title, off: e.cancelled, news: e.news, color: '', dim: isPast(e), priv: e.private })),
  ...awayAt(d).map((a) => ({ key: 'a' + a.id, start: a.start, title: t(PLACES[a.kind].name), off: false, news: null, color: `var(--k-${a.kind})`, dim: isPast(a), priv: false })),
  ...cal.feed.filter((f) => f.day === d).map((f) => ({ key: 'f' + f.id, start: f.start, title: f.title, off: false, news: null, color: subOf(f.sub)?.color ?? '', dim: isPast(f), priv: false })),
].sort((a, b) => a.start - b.start)
const MAX = 3
const shown = (d: string) => { const l = list(d); return l.length > MAX ? l.slice(0, MAX - 1) : l }
function open(d: string) { cal.anchor = d; cal.view = 'week' }
</script>

<template>
  <div class="k-month" :style="{ '--rows': cells.length / 7 }">
    <div class="k-mh kw" aria-hidden="true">{{ t('calendar.weekNoShort') }}</div><div v-for="w in weekdays()" :key="w" class="k-mh">{{ w }}</div>
    <template v-for="(d, i) in cells" :key="d"><button v-if="i % 7 === 0" type="button" class="k-mkw" :title="t('calendar.weekNoLong', { n: weekNo(d) })" @click="open(d)">{{ weekNo(d) }}</button>
    <div class="k-md" :class="{ out: d.slice(0, 7) !== month, today: d === cal.today, away: placeOf(d) === 'away' }" :data-d="d" @click="open(d)">
      <div class="k-mt"><button type="button" class="k-mn" :title="t('calendar.openWeek', { day: longDay(d) })" :aria-current="d === cal.today ? 'date' : undefined" @click.stop="open(d)">{{ dayNo(d) }}</button><PlaceButton :day="d" kind="home" /><PlaceButton :day="d" kind="away" /></div>
      <span v-for="e in shown(d)" :key="e.key" class="k-mi" :class="{ off: e.off, dim: e.dim, priv: e.priv }" :style="e.color ? { '--c': e.color } : {}">{{ tm(e.start) }} {{ e.title }}<i v-if="e.news" class="k-news"></i></span>
      <span v-if="list(d).length > MAX" class="k-more">{{ t('calendar.more', { n: list(d).length - MAX + 1 }) }}</span>
      <DayMarks :day="d" />
    </div></template>
  </div>
</template>
