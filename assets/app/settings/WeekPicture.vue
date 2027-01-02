<script setup lang="ts">
// Drag the edges for start and end, drag the middle to move, click to switch office, home, off
import { reactive, ref, watch } from 'vue'
import Icon from '../components/Icon.vue'
import { t } from '../i18n'
import { time, weekday, weekdayShort } from '../i18n/format'
import { later } from './ui'

const FROM = 300, TO = 1320, SHORTEST = 60, STEP = 15
type Span = [number, number]
const props = defineProps<{ workdays: number[]; homeofficeDays: number[]; hours: Span[] }>()
const emit = defineEmits<{ cycle: [number]; hours: [number, Span] }>()

const live = reactive<Span[]>(props.hours.map((x) => [...x] as Span))
const drag = ref<null | { i: number; part: 'a' | 'b' | 'm'; y: number; was: Span; px: number; on: boolean }>(null)
const waiting = new Set<number>()
watch(() => props.hours, (h) => h.forEach((x, i) => { if (drag.value?.i !== i && !waiting.has(i)) live[i] = [...x] as Span }))
const store = later(() => { for (const i of waiting) emit('hours', i, [...live[i]] as Span); waiting.clear() }, 500)

const kind = (i: number) => (!props.workdays.includes(i) ? 'free' : props.homeofficeDays.includes(i) ? 'home' : 'work')
const KIND = { free: 'settings.free', home: 'settings.homeoffice', work: 'settings.office' } as const
const place = ([a, b]: Span) => ({ top: `${((a - FROM) / (TO - FROM)) * 100}%`, bottom: `${((TO - b) / (TO - FROM)) * 100}%` })
const clamp = (v: number, a: number, b: number) => Math.max(a, Math.min(b, v))

function move(i: number, part: 'a' | 'b' | 'm', [a, b]: Span, d: number) {
  if (part === 'a') live[i] = [clamp(a + d, FROM, b - SHORTEST), b]
  else if (part === 'b') live[i] = [a, clamp(b + d, a + SHORTEST, TO)]
  else { const n = clamp(a + d, FROM, TO - (b - a)); live[i] = [n, n + b - a] }
}
function down(e: PointerEvent, i: number, part: 'a' | 'b' | 'm') {
  // By touch the middle scrolls the page, dragging is done with the handles
  if (e.button || (part === 'm' && e.pointerType === 'touch')) return
  const seg = (e.currentTarget as HTMLElement).closest('.s-seg') as HTMLElement
  drag.value = { i, part, y: e.clientY, was: [...live[i]] as Span, px: (TO - FROM) / seg.parentElement!.clientHeight, on: false }
  ;(e.currentTarget as HTMLElement).setPointerCapture(e.pointerId)
}
function pull(e: PointerEvent) {
  const d = drag.value
  if (!d || (!d.on && Math.abs(e.clientY - d.y) < 4)) return
  d.on = true
  move(d.i, d.part, d.was, Math.round(((e.clientY - d.y) * d.px) / STEP) * STEP)
}
let moved = false
function up(cancelled = false) {
  const d = drag.value
  drag.value = null
  if (!d) return
  // The click after a drag must not switch the day, nor must a tap on the handle
  if (d.on || d.part !== 'm') { moved = true; window.setTimeout(() => { moved = false }, 0) }
  if (cancelled) live[d.i] = d.was
  else if (live[d.i].join() !== d.was.join()) emit('hours', d.i, [...live[d.i]] as Span)
}
const click = (i: number) => { if (!moved) emit('cycle', i) }
function key(e: KeyboardEvent, i: number, part: 'a' | 'b') {
  if (e.key !== 'ArrowUp' && e.key !== 'ArrowDown') return
  e.preventDefault()
  move(i, part, live[i], e.key === 'ArrowUp' ? -STEP : STEP)
  waiting.add(i); store.soon()
}
const PARTS = [['a', 'settings.start', 0], ['b', 'settings.end', 1]] as const
</script>

<template>
  <div class="s-week">
    <div v-for="i in [0, 1, 2, 3, 4, 5, 6]" :key="i" class="s-wd" :class="kind(i)">
      <button type="button" :aria-label="t('settings.dayIs', { day: weekday(i), kind: t(KIND[kind(i)]) })" @click="emit('cycle', i)">{{ weekdayShort(i) }}</button>
      <div class="s-track" @click="click(i)">
        <div v-if="kind(i) !== 'free'" class="s-seg" :class="{ short: live[i][1] - live[i][0] < 165, drag: drag?.on && drag.i === i }" :style="place(live[i])" @pointerdown="down($event, i, 'm')" @pointermove="pull" @pointerup="up()" @pointercancel="up(true)">
          <em>{{ time(live[i][0]) }}</em><Icon :name="kind(i) === 'home' ? 'home' : 'building'" /><em>{{ time(live[i][1]) }}</em>
          <span v-for="[part, name, n] in PARTS" :key="part" class="s-grip" :class="part" role="slider" tabindex="0" aria-orientation="vertical" :aria-label="`${weekday(i)}, ${t(name)}`" :aria-valuemin="FROM" :aria-valuemax="TO" :aria-valuenow="live[i][n]" :aria-valuetext="time(live[i][n])"
            @pointerdown.stop="down($event, i, part)" @keydown="key($event, i, part)" @blur="store.flush()"></span>
        </div>
      </div>
    </div>
  </div>
  <div class="s-legend"><span><Icon name="building" />{{ t('settings.office') }}</span><span><Icon name="home" />{{ t('settings.homeoffice') }}</span><span><i></i>{{ t('settings.freeDay') }}</span></div>
</template>
