<script setup lang="ts">
import { computed } from 'vue'
import Icon from '../components/Icon.vue'
import { state } from '../api'
import { tm } from '../cal/store'
import { t } from '../i18n'
import { duration, shortDay } from '../i18n/format'
import { asTask, change, rhythm, type Task, tk } from './store'

const emit = defineEmits<{ plan: [Task] }>()
const placed = computed(() => tk.next.filter((s) => !s.team))

const check = (id: number, done: boolean, occ: string | null) => change('POST', `/${id}/check`, { done, occ })
</script>

<template>
  <section class="tk-col"><div class="tk-list">
    <template v-if="tk.own.length">
      <h4 class="po-h">{{ t('tasks.open') }}</h4>
      <div v-for="x in tk.own" :key="x.id + (x.occ ?? '')" class="tk-card" :class="{ priv: x.private, done: x.done }" role="button" tabindex="0" @click="x.done || emit('plan', x)" @keydown.enter.self="emit('plan', x)">
        <button type="button" class="k-tick" :class="{ on: x.done }" :aria-label="t(x.done ? 'calendar.uncheck' : 'calendar.check', { title: x.title })" @click.stop="check(x.id, !x.done, x.occ)"><Icon name="check" /></button>
        <span class="w">{{ x.title }}</span><Icon v-if="x.private" name="lock" class="mut" /><small>{{ duration(x.minutes) }}</small>
      </div>
    </template>
    <template v-if="placed.length">
      <h4 class="po-h">{{ t('tasks.scheduled') }}</h4>
      <div v-for="s in placed" :key="s.task" class="tk-card" :class="{ priv: s.private, done: s.done }" role="button" tabindex="0" @click="s.done || emit('plan', asTask(s))" @keydown.enter.self="emit('plan', asTask(s))">
        <button type="button" class="k-tick" :class="{ on: s.done }" :aria-label="t(s.done ? 'calendar.uncheck' : 'calendar.check', { title: s.title })" @click.stop="check(s.task, !s.done, s.occ)"><Icon name="check" /></button>
        <span class="w">{{ s.title }}<small class="pj">{{ shortDay(s.day) }}, {{ tm(s.start) }}<template v-if="s.repeat"> · {{ rhythm(s) }}</template></small></span><Icon v-if="s.private" name="lock" class="mut" /><small>{{ duration(s.minutes) }}</small>
      </div>
    </template>
    <p v-if="!tk.own.length && !placed.length" class="tk-none">{{ t('tasks.empty') }}</p>
  </div></section>
</template>
