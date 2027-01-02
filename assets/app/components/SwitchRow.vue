<!-- On or off in a window: the switch on the left, its name next to it -->
<script setup lang="ts">
import HintDot from './HintDot.vue'
import SwitchButton from './SwitchButton.vue'
const props = defineProps<{ label: string; hint?: string; note?: string; disabled?: boolean; reason?: string }>()
const on = defineModel<boolean>({ required: true })
</script>
<template>
  <div class="swrow"><SwitchButton v-model="on" :label="label" :disabled="disabled" :reason="reason" /><span class="w" @click="props.disabled || (on = !on)">{{ label }}<small v-if="note">{{ note }}</small></span><HintDot v-if="hint" :text="hint" /></div>
</template>
