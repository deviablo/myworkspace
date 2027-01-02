<!-- House or moon on a marked day; marking is done via "New event" -->
<script setup lang="ts">
import { computed } from 'vue'
import Icon from '../components/Icon.vue'
import { t } from '../i18n'
import { shortDay } from '../i18n/format'
import { cal, openMark, type Place, placeOf, PLACES } from './store'

const props = defineProps<{ day: string; kind: Place }>()
const on = computed(() => placeOf(props.day) === props.kind)
const can = computed(() => !!cal.presence[props.day]?.can.includes(props.kind))
</script>

<template>
  <button v-if="on && can" type="button" class="k-place on" :class="kind" :title="t(PLACES[kind].name)" :aria-label="`${t(PLACES[kind].name)}, ${shortDay(day)}`" @click.stop="openMark(day)"><Icon :name="PLACES[kind].icon" /></button>
  <span v-else class="k-place" :class="[kind, { on }]" :title="on ? t(PLACES[kind].name) : undefined"><Icon v-if="on" :name="PLACES[kind].icon" /></span>
</template>
