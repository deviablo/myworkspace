<!-- 0 = Monday. One day always stays selected. -->
<script setup lang="ts">
import { t } from '../i18n'
import { weekday, weekdayShort } from '../i18n/format'
const days = defineModel<number[]>({ required: true })
const flip = (i: number) => { const l = days.value; if (!l.includes(i)) days.value = [...l, i].sort(); else if (l.length > 1) days.value = l.filter((x) => x !== i) }
</script>

<template>
  <div class="wdays" role="group" :aria-label="t('tasks.weekdays')"><button v-for="i in [0, 1, 2, 3, 4, 5, 6]" :key="i" type="button" :class="{ on: days.includes(i) }" :aria-pressed="days.includes(i)" :aria-label="weekday(i)" @click="flip(i)">{{ weekdayShort(i) }}</button></div>
</template>
