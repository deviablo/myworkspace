<script setup lang="ts">
import { t } from '../i18n'
import { duration } from '../i18n/format'
import { tk } from '../tasks/store'
defineProps<{ modelValue: number | null }>()
const emit = defineEmits<{ 'update:modelValue': [number] }>()
</script>

<template>
  <div class="durs" role="radiogroup" :aria-label="t('general.duration')">
    <button v-for="m in tk.durations" :key="m" type="button" role="radio" :aria-checked="m === modelValue" :class="{ on: m === modelValue }" @click="emit('update:modelValue', m)">{{ duration(m) }}</button>
  </div>
</template>
