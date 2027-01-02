<script setup lang="ts">
import FlagIcon from '../components/FlagIcon.vue'
import Icon from '../components/Icon.vue'
import { t, type Lang } from '../i18n'
defineProps<{ modelValue: Lang; label: string }>()
const emit = defineEmits<{ 'update:modelValue': [Lang] }>()
const LANGS = [['de', 'settings.inGerman', 'settings.dayGerman'], ['en', 'settings.inEnglish', 'settings.dayEnglish']] as const
</script>

<template>
  <div class="s-2" role="radiogroup" :aria-label="label">
    <button v-for="[l, name, day] in LANGS" :key="l" type="button" role="radio" class="s-pick" :lang="l" :aria-checked="modelValue === l" :class="{ on: modelValue === l }" @click="emit('update:modelValue', l)"><FlagIcon :lang="l" /><span class="w"><b>{{ t(name) }}</b><small>{{ t(day) }}</small></span><Icon v-if="modelValue === l" name="check" /></button>
  </div>
</template>
