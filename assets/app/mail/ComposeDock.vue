<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref } from 'vue'
import { phoneScreen } from '../screen'
import { fit, inline, slot, windows } from './compose'
import ComposeWindow from './ComposeWindow.vue'

const mq = phoneScreen
const phone = ref(mq.matches)
const onMq = () => { phone.value = mq.matches }
const front = computed(() => (windows.find((w) => !w.min) ?? windows[0])?.id)
const resized = () => fit()
function leave(e: BeforeUnloadEvent) { if (windows.some((w) => w.dirty)) e.preventDefault() }
onMounted(() => { mq.addEventListener('change', onMq); addEventListener('resize', resized); addEventListener('beforeunload', leave) })
onUnmounted(() => { mq.removeEventListener('change', onMq); removeEventListener('resize', resized); removeEventListener('beforeunload', leave) })
</script>

<template>
  <div v-if="windows.length" class="cdock">
    <div v-if="!phone && windows.some((w) => w.max)" class="cback" @click="windows.forEach((w) => { w.max = false })"></div>
    <Teleport v-for="w in windows" :key="w.id" :to="slot ?? 'body'" :disabled="!inline(w)"><ComposeWindow v-show="!phone || w.id === front" :win="w" :phone="phone" :below="inline(w)" /></Teleport>
  </div>
</template>
