<script setup lang="ts">
import { computed } from 'vue'
import Icon from '../components/Icon.vue'
import { t } from '../i18n'
import { longDay, weekdays } from '../i18n/format'
import { add, cal, dayNo, monday, placeOf, PLACES, range, weekNo } from './store'
const month = computed(() => cal.anchor.slice(0, 7))
const cells = computed(() => { const from = monday(month.value + '-01'); let n = 28; while (add(from, n).slice(0, 7) === month.value) n += 7; return range(from, n) })
const count = (d: string) => Math.min(3, cal.events.filter((e) => e.day === d && !e.cancelled).length)
function open(d: string) { cal.anchor = d; cal.view = 'week' }
</script>

<template>
  <div class="k-pm">
    <i>{{ t('calendar.weekNoShort') }}</i><i v-for="w in weekdays()" :key="w">{{ w }}</i>
    <template v-for="(d, i) in cells" :key="d"><button v-if="i % 7 === 0" type="button" class="kw" :aria-label="t('calendar.weekNoLong', { n: weekNo(d) })" @click="open(d)">{{ weekNo(d) }}</button>
    <button type="button" :class="{ out: d.slice(0, 7) !== month, today: d === cal.today }" :aria-label="`${longDay(d)}${count(d) ? ', ' + t('calendar.hasEvents') : ''}${placeOf(d) ? ', ' + t(PLACES[placeOf(d)!].name) : ''}`" @click="open(d)"><b>{{ dayNo(d) }}</b><span><Icon v-if="placeOf(d)" :name="PLACES[placeOf(d)!].icon" :class="placeOf(d)!" /><u v-for="n in count(d)" :key="n"></u></span></button></template>
  </div>
</template>
