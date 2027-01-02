<script setup lang="ts">
// The setup link is shown only once; the server stores nothing but its hash
import AppDialog from '../components/AppDialog.vue'
import Icon from '../components/Icon.vue'
import { t } from '../i18n'
import { copy } from './ui'
defineProps<{ name: string; login: string; link: string }>()
const emit = defineEmits<{ close: [] }>()
</script>
<template>
  <AppDialog :title="t('settings.linkFor', { name })" :action="t('settings.finish')" @close="emit('close')" @act="emit('close')">
    <p style="margin-top:0">{{ t('settings.linkText', { name, login }) }}</p>
    <div class="s-url"><input class="inp" readonly :value="link" :aria-label="t('settings.link')" @focus="($event.target as HTMLInputElement).select()"><button type="button" class="btn" @click="copy(link, 'settings.copied')"><Icon name="copy" /> {{ t('settings.copy') }}</button></div>
  </AppDialog>
</template>
