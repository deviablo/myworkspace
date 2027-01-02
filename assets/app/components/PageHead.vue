<script setup lang="ts">
// Header of all areas with fixed places
import { watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import Icon from './Icon.vue'
import IconButton from './IconButton.vue'
import UserMenu from './UserMenu.vue'
import { t } from '../i18n'
import { spot } from '../search'

/** title and sub: only visible on phones, on a computer the bar shows both */
const props = defineProps<{ title: string; sub?: string; action?: string; off?: boolean; noFab?: boolean; loading?: boolean }>()
const emit = defineEmits<{ act: [direct?: boolean] }>()

const route = useRoute(), router = useRouter()
watch(() => !!route.query.new && !!props.action && !props.loading, async (go) => {
  if (!go) return
  await router.replace({ query: { ...route.query, new: undefined } })
  emit('act', true)
}, { immediate: true, flush: 'post' })
</script>

<template>
  <header class="hb">
    <slot name="start" />
    <button v-if="action" type="button" class="btn sug hact" :disabled="off" @click="emit('act')"><Icon name="plus" /> {{ action }}</button>
    <h1 class="t ht">{{ title }}<small v-if="sub">{{ sub }}</small></h1>
    <slot name="nav" />
    <span class="spacer"></span>
    <slot name="switch" />
    <IconButton icon="search" :title="t('general.searchKey')" @click="spot.open = true" />
    <UserMenu />
  </header>
  <button v-if="action && !noFab" type="button" class="fab" :disabled="off" :title="action" :aria-label="action" @click="emit('act')"><Icon name="plus" /></button>
</template>
