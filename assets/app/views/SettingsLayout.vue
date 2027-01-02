<script setup lang="ts">
import { computed, watchEffect } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import Icon from '../components/Icon.vue'
import PageHead from '../components/PageHead.vue'
import { state } from '../api'
import { t, type Key } from '../i18n'
import { ui } from '../settings/ui'

const route = useRoute(), router = useRouter()
const home = computed(() => route.path.replace(/\/$/, '') === '/settings')
watchEffect(() => { if (state.single && route.path === '/settings/mailboxes') router.replace('/settings/mail') })
const title = computed(() => t(home.value ? 'general.settings' : ((route.meta.key as Key) ?? 'general.settings')))
</script>

<template>
  <PageHead :title="title">
    <template #start><RouterLink v-if="!home" :to="ui.panel ? route.path : '/settings'" class="ib setback" :title="t('settings.back')" :aria-label="t('settings.back')"><Icon name="prev" /></RouterLink></template>
  </PageHead>
  <div class="content set" :class="{ panel: ui.panel }"><RouterView /></div>
</template>
