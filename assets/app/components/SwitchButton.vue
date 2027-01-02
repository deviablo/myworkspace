<script setup lang="ts">
defineProps<{ label: string; disabled?: boolean; reason?: string }>()
const on = defineModel<boolean>({ required: true })
</script>
<template><button type="button" class="sw" role="switch" :class="{ on }" :aria-checked="on" :aria-label="label" :title="reason" :disabled="disabled" @click="on = !on"></button></template>
