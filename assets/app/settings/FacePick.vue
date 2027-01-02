<script setup lang="ts">
import PersonFace from '../components/PersonFace.vue'
import type { Person } from './people'
defineProps<{ people: (Person & { key: string })[] }>()
const keys = defineModel<string[]>({ required: true })
const toggle = (k: string) => { keys.value = keys.value.includes(k) ? keys.value.filter((x) => x !== k) : [...keys.value, k] }
</script>
<template><div class="s-faces"><button v-for="p in people" :key="p.key" type="button" :class="{ on: keys.includes(p.key), wait: p.key[0] === 'i' }" :aria-pressed="keys.includes(p.key)" @click="toggle(p.key)"><PersonFace :person="p" size="sm" />{{ p.first }}</button></div></template>
