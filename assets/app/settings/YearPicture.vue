<script setup lang="ts">
// One box per day: home blue, absence yellow (half a box for part of the day), public holidays red
import { computed } from 'vue'
import { type Key, t } from '../i18n'
import { longDay, monthShort, time } from '../i18n/format'
const props = defineProps<{ days: Record<string, 'home' | 'away'>; parts: Record<string, { kind: 'home' | 'away'; start: number; minutes: number }[]>; holidays: Record<string, string>; today: string }>()
const pad = (n: number) => String(n).padStart(2, '0')
const months = computed(() => Array.from({ length: 12 }, (_, m) => {
  const y = Number(props.today.slice(0, 4)), first = (new Date(y, m, 1).getDay() + 6) % 7
  return { name: monthShort(`${y}-${pad(m + 1)}-01`), gap: first, days: Array.from({ length: new Date(y, m + 1, 0).getDate() }, (_, d) => ({ day: `${y}-${pad(m + 1)}-${pad(d + 1)}`, end: (first + d) % 7 > 4 })) }
}))
const PLACE = { home: 'settings.homeoffice', away: 'settings.away' } as const
const tip = (d: string) => {
  const what = [props.holidays[d] && t(`calendar.${props.holidays[d]}` as Key), props.days[d] && t(PLACE[props.days[d]]), ...(props.parts[d] ?? []).map((p) => `${t(PLACE[p.kind])} ${time(p.start)} – ${time(p.start + p.minutes)}`)].filter(Boolean)
  return what.length ? `${longDay(d)}: ${what.join(', ')}` : undefined
}
const half = (d: string) => { const k = [...new Set((props.parts[d] ?? []).map((p) => p.kind))]; return !k.length ? '' : k.length > 1 ? 'half home h-away' : `half h-${k[0]}` }
</script>
<template>
  <div class="s-year" aria-hidden="true">
    <div v-for="m in months" :key="m.name"><small>{{ m.name }}</small><span><i v-for="n in m.gap" :key="'g' + n" class="gap"></i><i v-for="d in m.days" :key="d.day" :class="[days[d.day] ?? (holidays[d.day] ? 'hol' : ''), half(d.day), { end: d.end, later: d.day > today, now: d.day === today }]" :title="tip(d.day)"></i></span></div>
  </div>
</template>
