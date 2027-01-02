<!-- Only I see these tasks, but others often look at the screen here, so private ones show no title -->
<script setup lang="ts">
import { computed } from 'vue'
import Icon from '../components/Icon.vue'
import { state } from '../api'
import { tm } from '../cal/store'
import { t } from '../i18n'
import { duration, shortDay } from '../i18n/format'
import { asTask, change, rhythm, type Task, tk } from './store'

const emit = defineEmits<{ plan: [Task] }>()
const name = (x: { private: boolean; title: string }) => (x.private && !state.single ? t('general.private') : x.title)
const list = computed(() => [
  ...tk.own.map((x) => ({ key: 'o' + x.id + (x.occ ?? ''), id: x.id, occ: x.occ, name: name(x), private: x.private, done: x.done, sub: '', every: '', minutes: x.minutes, task: x as Task })),
  ...tk.next.filter((s) => !s.team).map((s) => ({ key: 's' + s.task, id: s.task, occ: s.occ, name: name(s), private: s.private, done: s.done, sub: `${shortDay(s.day)}, ${tm(s.start)}`, every: s.repeat ? rhythm(s) : '', minutes: s.minutes, task: asTask(s) })),
].sort((a, b) => Number(a.done) - Number(b.done)))
</script>

<template>
  <div v-if="list.length" class="tk-mine">
    <h4><span>{{ t('calendar.extra') }}<button v-if="!state.single" type="button" class="hinti" :data-tip="t('tasks.onlyYou')" :aria-label="t('tasks.onlyYou')">i</button></span><span class="tk-num">{{ list.filter((x) => !x.done).length || '' }}</span></h4>
    <div v-for="x in list" :key="x.key" class="tk-card locked" :class="{ priv: x.private, done: x.done, tap: !x.done }" :title="[x.name, x.sub, x.every].filter(Boolean).join(' · ')" :role="x.done ? undefined : 'button'" :tabindex="x.done ? -1 : 0" @click="x.done || emit('plan', x.task)" @keydown.enter.self="x.done || emit('plan', x.task)">
      <button type="button" class="k-tick" :class="{ on: x.done }" :aria-label="t(x.done ? 'calendar.uncheck' : 'calendar.check', { title: x.name })" :aria-pressed="x.done" @click.stop="change('POST', `/${x.id}/check`, { done: !x.done, occ: x.occ })"><Icon name="check" /></button>
      <span class="w">{{ x.name }}<small v-if="x.sub" class="pj">{{ x.sub }}</small></span>
      <Icon v-if="x.private" name="lock" class="mut" /><Icon v-if="x.every" name="repeat" class="mut" /><small>{{ duration(x.minutes) }}</small>
    </div>
  </div>
</template>
