<!-- First click start, second click end. Weekends only show for people who work then. -->
<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import IconButton from '../components/IconButton.vue'
import { t } from '../i18n'
import { longDay, month as monthName, shortDay, weekdayLetter } from '../i18n/format'
import { add, cal, dayNo, monday, range, wd } from './store'

/** cols: weekdays shown; open: can this day be picked? one: a single day only */
const props = defineProps<{ cols: number[]; open: (d: string) => boolean; one?: boolean }>()
const from = defineModel<string>('from', { required: true }), to = defineModel<string>('to', { required: true })
const emit = defineEmits<{ month: [string] }>()
const shown = ref(from.value.slice(0, 7)), half = ref(false), over = ref('')
const cells = computed(() => { const a = monday(shown.value + '-01'); let n = 28; while (add(a, n).slice(0, 7) === shown.value) n += 7; return range(a, n).filter((d) => props.cols.includes(wd(d))) })
function step(n: number) { const [y, m] = shown.value.split('-').map(Number), d = new Date(y, m - 1 + n, 1); shown.value = `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}` }
watch(shown, (m) => emit('month', m), { immediate: true })
watch(from, (d) => { if (!half.value) shown.value = d.slice(0, 7) })
function pick(d: string) {
  if (half.value && !props.one && d >= from.value) { to.value = d; half.value = false } else { half.value = !props.one; from.value = d; to.value = d }
}
const end = computed(() => (half.value && over.value > from.value ? over.value : to.value))
const count = computed(() => { let n = 0; for (let d = from.value, i = 0; d <= end.value && i < 400; d = add(d, 1), i++) if (props.open(d)) n++; return n })
</script>

<template>
  <div class="k-range">
    <p><b>{{ from === end ? longDay(from) : `${shortDay(from)} – ${shortDay(end)}` }}</b><small v-if="count > 1">{{ t('tasks.days', { n: count }) }}</small></p>
    <div class="k-mini" :style="{ gridTemplateColumns: `repeat(${cols.length}, 1fr)` }" @mouseleave="over = ''">
      <div class="mt"><IconButton icon="prev" :title="t('calendar.prevMonth')" class="sm" @click="step(-1)" /><b>{{ monthName(shown) }} {{ shown.slice(0, 4) }}</b><IconButton icon="next" :title="t('calendar.nextMonth')" class="sm" @click="step(1)" /></div>
      <i v-for="i in cols" :key="i" aria-hidden="true">{{ weekdayLetter(i) }}</i>
      <button v-for="d in cells" :key="d" type="button" :disabled="!open(d)" :aria-label="longDay(d)" :aria-pressed="open(d) && d >= from && d <= end" :class="{ out: d.slice(0, 7) !== shown, now: d === cal.today, in: d >= from && d <= end, first: d === from, last: d === end }" @mouseenter="over = d" @click="pick(d)"><span>{{ dayNo(d) }}</span></button>
    </div>
  </div>
</template>
