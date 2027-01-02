<script setup lang="ts">
import { onMounted, onUnmounted, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import Icon from './Icon.vue'
import { state, avStyle } from '../api'
import { sheet } from '../cal/sheet'
import { cal } from '../cal/store'
import { t } from '../i18n'
import { settle } from '../undo'

const open = ref(false)
const route = useRoute(), router = useRouter()
const close = () => (open.value = false)
/** Finish pending deletions first, they need the session */
async function logout(e: Event) { const f = e.target as HTMLFormElement; await settle(); f.submit() }
onMounted(() => document.addEventListener('click', close))
onUnmounted(() => document.removeEventListener('click', close))
</script>

<template>
  <span style="position:relative">
    <button class="ib umbtn" type="button" :class="{ on: route.path.startsWith('/settings') }" :title="state.me.name" :aria-expanded="open" style="width:auto;padding:0 2px" @click.stop="open = !open">
      <span class="avatar" :style="avStyle(state.me)">{{ state.me.name[0] }}</span><i v-if="state.dot" class="swdot" :title="t('settings.system')"></i>
    </button>
    <div v-if="open" class="menu ummenu" @click.stop>
      <button v-if="cal.narrow && route.path === '/calendar'" type="button" @click="open = false; sheet.open = 'side'"><Icon name="cal" /> {{ t('calendar.manage') }}</button>
      <button type="button" @click="open = false; router.push('/settings')"><Icon name="gear" /> {{ t('general.settings') }}<i v-if="state.dot" class="s-dot"></i></button>
      <form method="post" action="/logout" @submit.prevent="logout"><button type="submit"><Icon name="logout" /> {{ t('general.logout') }}</button></form>
    </div>
  </span>
</template>
