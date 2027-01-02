<script setup lang="ts" generic="T extends string | number">
// The third value of an option is its tooltip
defineProps<{ options: readonly (readonly [T, string, string?])[]; modelValue: T; label: string; locked?: boolean }>()
const emit = defineEmits<{ 'update:modelValue': [T] }>()
</script>

<template>
  <span class="vseg" :class="{ locked }" role="radiogroup" :aria-label="label" :aria-disabled="locked || undefined">
    <button v-for="[k, l, tip] in options" :key="k" type="button" role="radio" :aria-checked="k === modelValue" :class="{ on: k === modelValue }" :data-tip="tip" :aria-description="tip" :disabled="locked" @click="emit('update:modelValue', k)">{{ l }}</button>
  </span>
</template>
