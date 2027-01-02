<script setup lang="ts">
import Icon from '../components/Icon.vue'
import { t } from '../i18n'
import { change, mayCheck, type Task } from './store'
defineProps<{ task: Task }>()
</script>

<template>
  <button v-if="mayCheck(task)" type="button" class="k-tick" :class="{ on: task.done }" :aria-label="t(task.done ? 'calendar.uncheck' : 'calendar.check', { title: task.title })" :aria-pressed="task.done" @click="change('POST', `/${task.id}/check`, { done: !task.done })"><Icon name="check" /></button>
  <span v-else-if="task.done" class="tk-ok" role="img" :aria-label="t('general.done')" :title="t('general.done')"><Icon name="check" /></span>
</template>
