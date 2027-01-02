<script setup lang="ts">
import Icon from './components/Icon.vue'
import SpotSearch from './components/SpotSearch.vue'
import TipLayer from './components/TipLayer.vue'
import { confirm, state, toast } from './api'
import ConfirmDialog from './settings/ConfirmDialog.vue'
import { startChanges } from './changes'
import { startUndo } from './undo'
import { reminders, show, startReminders } from './reminders'
import { enablePush, later, push, startPush } from './push'
import { loadTasks, startTasks, teamCall } from './tasks/store'
import { cal, showEvent } from './cal/store'
import ComposeDock from './mail/ComposeDock.vue'
import { mail, mailNews, openNew, startMail } from './mail/store'
import { badge } from './pwa'
import { t, type Key } from './i18n'
import { useRoute, useRouter } from 'vue-router'
import { computed, onMounted, watch, watchEffect } from 'vue'

const route = useRoute(), router = useRouter()
// A new day: the sprint may have ended or a task may be overdue
watch(() => cal.today, () => { loadTasks() })
onMounted(() => { startReminders(); startTasks(() => route.path.startsWith('/tasks')); startMail(); startUndo(); startChanges() })
const areas: { to: string; name: Key; icon: string; dot?: () => boolean }[] = [
  { to: '/calendar', name: 'general.calendar', icon: 'cal' },
  { to: '/tasks', name: 'general.tasks', icon: 'tasks', dot: () => teamCall.value },
  { to: '/notes', name: 'general.notes', icon: 'note' },
  { to: '/mail', name: 'general.mail', icon: 'mail', dot: mailNews },
]
function openTarget(url: string) {
  const u = new URL(url, location.origin), q = u.searchParams
  if (u.pathname === '/calendar' && q.get('event')) { showEvent(Number(q.get('event')), q.get('day') ?? cal.today); router.push('/calendar') }
  else if (u.pathname === '/mail' && q.get('box')) router.push('/mail').then(() => openNew(Number(q.get('box')), Number(q.get('uid')))).catch(() => {})
  else router.push(u.pathname + u.search)
}
function openCard() { const c = reminders.card!; reminders.card = null; openTarget(c.url) }
onMounted(async () => {
  startPush()
  navigator.serviceWorker?.addEventListener('message', (e) => {
    if (e.data?.open) openTarget(e.data.open)
    else if (e.data?.push) {
      // Confirm receipt, otherwise the service worker shows something itself
      e.ports[0]?.postMessage('ok')
      const p = e.data.push
      show(p.key, { title: p.title, text: p.body, url: p.url })
    }
  })
  await router.isReady()
  if (route.query.event || route.query.box) openTarget(route.fullPath)
})
if (state.tried) reminders.card = { title: t('settings.tried'), text: t('settings.triedText'), url: '/settings/profile' }
const asking = computed(() => push.state === 'off' && !push.later && !reminders.card)
async function turnOn() { try { if (await enablePush()) toast(t('settings.pushOn')); else later() } catch (e) { toast((e as Error).message) } }
watchEffect(() => badge(mail.accounts.reduce((n, a) => n + (a.unread || 0), 0)))
/** Phone: tapping "Calendar" again goes to today */
function again(to: string) { if (to === '/calendar' && cal.narrow && route.path === to) { cal.view = 'week'; cal.anchor = cal.today; cal.jump++ } }
</script>

<template>
  <div class="app">
    <nav class="rail" :aria-label="t('general.areas')">
      <RouterLink v-for="a in areas" :key="a.to" :to="a.to" class="ib" :class="{ on: route.path.startsWith(a.to) }" :title="t(a.name)" @click="again(a.to)"><Icon :name="a.icon" /><span>{{ t(a.name) }}</span><i v-if="a.dot?.()" class="raildot" :title="t(a.to === '/mail' ? 'general.newMail' : 'general.todo')"></i></RouterLink>
    </nav>
    <div class="body">
      <RouterView />
    </div>
    <ConfirmDialog v-if="confirm.ask" />
    <SpotSearch />
    <TipLayer />
    <ComposeDock />
    <div v-if="reminders.card" class="remind" role="alert">
      <Icon name="bell" />
      <div class="w"><b>{{ reminders.card.title }}</b><small>{{ reminders.card.text }}</small></div>
      <div class="rbtns"><button type="button" class="btn" @click="reminders.card = null">{{ t('general.close') }}</button><button type="button" class="btn sug" @click="openCard">{{ t('general.open') }}</button></div>
    </div>
    <div v-else-if="asking" class="remind"><Icon name="bell" /><div class="w"><b>{{ t('settings.pushAsk') }}</b></div><div class="rbtns"><button type="button" class="btn" @click="later">{{ t('settings.pushLater') }}</button><button type="button" class="btn sug" @click="turnOn">{{ t('settings.pushEnable') }}</button></div></div>
    <Teleport to="body"><div v-if="state.paused" class="pausing" role="alertdialog" aria-modal="true" :aria-label="t('general.paused')"><div><img :src="state.icons.any" alt=""><h2>{{ t('general.paused') }}</h2><p>{{ state.old === null ? '\u00a0' : t(state.old ? 'general.pausedOld' : 'general.pausedText') }}</p><i></i></div></div></Teleport>
    <div v-if="state.offline" class="toast">{{ t('general.offline') }}</div>
    <div v-else-if="state.toast" class="toast">{{ state.toast.text }}<u v-if="state.toast.undo" @click="state.toast.undo!(); state.toast = null">{{ t('general.undo') }}</u></div>
  </div>
</template>
