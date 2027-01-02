<script setup lang="ts">
import { avStyle } from '../api'
defineProps<{ person: { id: number; name: string; color: string; avatar?: string | null }; size?: 'sm' | 'lg' }>()
</script>

<template><span class="avatar" :class="size" :style="avStyle(person)" :title="person.name">{{ person.name[0] }}</span></template>
