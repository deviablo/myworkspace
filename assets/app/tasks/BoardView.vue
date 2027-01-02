<!-- The backlog stays on the left; beside it at most three people per row, in narrow windows two -->
<script setup lang="ts">
import { computed } from 'vue'
import { held } from '../drag'
import { t } from '../i18n'
import { board } from './board'
import { backlog, ofPerson, people, type Task, tk } from './store'
import TaskCol from './TaskCol.vue'

const emit = defineEmits<{ create: []; open: [Task]; plan: [Task] }>()
const cols = computed(() => [{ id: null, name: t('general.backlog') }, ...people.value])
// Four are split evenly, so that nobody sits alone in the second row
const per = computed(() => (people.value.length === 4 ? 2 : Math.max(1, Math.min(3, people.value.length))))
</script>

<template>
  <div class="tk-cols" :class="{ solo: people.length < 2 }" :style="{ '--c': per, '--r': Math.ceil(people.length / per), '--c2': Math.min(per, 2), '--r2': Math.ceil(people.length / 2) }">
    <TaskCol :person="null" :tasks="backlog" :cols="cols" :locked="tk.sprint.running" @open="emit('open', $event)" @create="emit('create')" />
    <TaskCol v-for="p in people" :key="p.id" :person="p" :tasks="ofPerson(p.id)" :cols="cols" :locked="tk.sprint.running" @open="emit('open', $event)" @create="emit('create')" @plan="emit('plan', $event)" />
    <div v-if="held.on" class="dragchip" :style="{ left: held.x + 'px', top: held.y + 'px' }">{{ held.label }}</div>
    <span class="vh" aria-live="polite">{{ board.said }}</span>
  </div>
</template>
