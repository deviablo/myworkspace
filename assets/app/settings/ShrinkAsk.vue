<script setup lang="ts">
import ChoiceBar from '../components/ChoiceBar.vue'
import { t } from '../i18n'
import type { Shrink } from './people'
defineProps<{ ask: Shrink | null }>()
const choice = defineModel<'keep' | 'delete'>({ required: true })
</script>
<template>
  <div v-if="ask" class="field"><span>{{ [ask.notes && t('settings.sharedNotes', { n: ask.notes }), ask.contacts && t('settings.sharedContacts', { n: ask.contacts })].filter(Boolean).join(', ') }}</span>
    <ChoiceBar v-model="choice" :label="t('settings.sharedThings')" :options="[['keep', t('settings.keep')], ['delete', t('general.delete')]] as const" /></div>
</template>
