<script setup lang="ts">
import { ref } from 'vue'
import Icon from '../components/Icon.vue'
import { t } from '../i18n'
defineProps<{ label: string; fresh?: boolean; auto?: string }>()
const v = defineModel<string>({ required: true }), seen = ref(false)
</script>
<template>
  <label class="field"><span>{{ label }}</span><span class="y-pw"><input v-model="v" class="inp" :type="seen ? 'text' : 'password'" :autocomplete="auto ?? (fresh ? 'new-password' : 'off')" autocapitalize="none" spellcheck="false"><button type="button" class="ib" :aria-label="t('settings.showPassword')" :aria-pressed="seen" @click="seen = !seen"><Icon :name="seen ? 'eyeoff' : 'eye'" /></button></span>
    <span v-if="fresh" class="y-bar"><i :class="{ ok: v.length >= 12 }" :style="{ width: Math.min(1, v.length / 16) * 100 + '%' }"></i></span><slot /></label>
</template>
