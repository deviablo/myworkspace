<!-- What the day already holds, for events created outside the calendar -->
<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { api } from '../api'
import { t } from '../i18n'
import { shortDay } from '../i18n/format'
import { add, type CalEvent, type Feed, type Slot, span } from './store'

const props = defineProps<{ day: string; start: number; minutes: number }>()
const day = ref(''), list = ref<{ start: number; minutes: number; title: string }[]>([])
let n = 0
watch(() => props.day, async (d) => {
  const my = ++n
  if (!d) return
  try {
    const r = await api<{ events: CalEvent[]; slots: Slot[]; feed: Feed[] }>('GET', `/api/calendar?from=${d}&to=${add(d, 1)}`)
    if (my !== n) return
    list.value = [...r.events.filter((e) => !e.cancelled), ...r.slots.filter((s) => !s.missed), ...r.feed].filter((x) => x.day === d).sort((a, b) => a.start - b.start); day.value = d
  } catch { /* then without it */ }
}, { immediate: true })
const hits = (x: { start: number; minutes: number }) => x.start < props.start + props.minutes && x.start + x.minutes > props.start
const clash = computed(() => list.value.some(hits))
</script>

<template>
  <div v-if="day" class="k-look" :class="{ bad: clash }" role="status">
    <b>{{ list.length ? shortDay(day) : t('calendar.dayFree', { day: shortDay(day) }) }}</b>
    <span v-for="(x, i) in list" :key="i" :class="{ hit: hits(x) }"><time>{{ span(x) }}</time><i>{{ x.title }}</i><em v-if="hits(x)" class="vh">{{ t('calendar.overlaps') }}</em></span>
  </div>
</template>
