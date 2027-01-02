<script setup lang="ts">
import { computed, nextTick, onMounted, watch } from 'vue'
import Icon from '../components/Icon.vue'
import PersonFace from '../components/PersonFace.vue'
import { state } from '../api'
import { t } from '../i18n'
import { duration, shortDay } from '../i18n/format'
import { board, type Col, colKey } from './board'
import { awayDays, backlog, ofPerson, people, type Task, tk } from './store'
import TaskCol from './TaskCol.vue'
import PhoneOwn from './PhoneOwn.vue'

const emit = defineEmits<{ create: []; open: [Task]; plan: [Task] }>()
const owns = computed(() => tk.own.filter((x) => !x.done).length + tk.next.filter((x) => !x.team && !x.done).length)
const tab = computed<Col>(() => (board.tab !== undefined && (board.tab === null || board.tab === 'own' || people.value.some((p) => p.id === board.tab)) ? board.tab : tk.sprint.running ? state.me.id : null))
const person = computed(() => people.value.find((p) => p.id === tab.value) ?? null)
const sum = (id: number) => duration(ofPerson(id).reduce((n, x) => n + x.minutes, 0))
const gone = computed(() => (person.value && !state.single ? awayDays(person.value.id) : []))
const show = () => nextTick(() => document.querySelector('.tk-tabs .on')?.scrollIntoView({ block: 'nearest', inline: 'center' }))
onMounted(show); watch(tab, show)
</script>

<template>
  <div class="tk-tabs" role="group" :aria-label="t('general.tasks')">
    <button type="button" :aria-pressed="tab === null" :class="{ on: tab === null }" @click="board.tab = null"><span class="tk-box"><Icon name="stack" /></span>{{ t('general.backlog') }}<small>{{ backlog.length }}</small></button>
    <button type="button" :aria-pressed="tab === 'own'" :class="{ on: tab === 'own' }" @click="board.tab = 'own'"><span class="tk-box"><Icon name="tasks" /></span>{{ t('tasks.others') }}<small>{{ owns }}</small></button>
    <button v-for="p in people" :key="p.id" type="button" :aria-pressed="tab === p.id" :class="{ on: tab === p.id, me: p.id === state.me.id }" @click="board.tab = p.id"><span v-if="state.single" class="tk-box"><Icon name="user" /></span><PersonFace v-else :person="p" />{{ p.name.split(' ')[0] }}<small><Icon v-if="!state.single && awayDays(p.id).length" name="moon" :title="t('calendar.away')" />{{ sum(p.id) }}</small></button>
  </div>
  <p v-if="gone.length" class="tk-gone"><Icon name="moon" />{{ t('calendar.away') }}: {{ gone.map(shortDay).join(', ') }}</p>
  <PhoneOwn v-if="tab === 'own'" @plan="emit('plan', $event)" />
  <TaskCol v-else :key="colKey(tab)" phone :person="person" :tasks="person ? ofPerson(person.id) : backlog" :cols="[]" :locked="tk.sprint.running" @open="emit('open', $event)" @create="emit('create')" @plan="emit('plan', $event)" />
</template>
