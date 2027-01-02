<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref, watch } from 'vue'
import AppDialog from '../components/AppDialog.vue'
import ChoiceBar from '../components/ChoiceBar.vue'
import Icon from '../components/Icon.vue'
import IconButton from '../components/IconButton.vue'
import PageHead from '../components/PageHead.vue'
import { api, pref } from '../api'
import { onChange } from '../changes'
import { t } from '../i18n'
import { month, weekRange, weekRangeShort } from '../i18n/format'
import { loadTasks } from '../tasks/store'
import TaskDialog from '../tasks/TaskDialog.vue'
import AgendaView from './AgendaView.vue'
import BookingDialogs from './BookingDialogs.vue'
import { loadLinks } from './bookings'
import DaySheet from './DaySheet.vue'
import { held } from '../drag'
import EventForm from './EventForm.vue'
import MonthView from './MonthView.vue'
import PhoneMonth from './PhoneMonth.vue'
import SideBar from './SideBar.vue'
import { add, cal, load, monday, newEvent, paint, scope, weekNo } from './store'
import SubDialog from './SubDialog.vue'
import TaskRail from './TaskRail.vue'
import { plan, trayCount } from './tasks'
import WeekView from './WeekView.vue'

// Fetch other people's changes, but never while someone is dragging or writing
const quiet = () => held.down || !!paint.on || !!cal.form || !!plan.open
const offs = [onChange('calendar', () => (quiet() ? false : void load())), onChange('tasks', () => (quiet() ? false : void load()))]
onUnmounted(() => { offs.forEach((f) => f()); cal.form = null; plan.open = null })
watch(() => [cal.view, cal.anchor, cal.narrow], () => { pref.set('ws.cal.view', cal.view); cal.phoneDays = 35; drawer.value = ''; load() })
watch(() => cal.today, () => { load() })
onMounted(async () => {
  load(); loadTasks(); loadLinks().catch(() => {})
  try { if ((await api<{ refreshed: number }>('POST', '/api/subscriptions/refresh')).refreshed) load() } catch { /* carry on with the current state */ }
})

const drawer = ref<'' | 'side' | 'tray'>('')
const mq = window.matchMedia('(max-width: 1100px)'), tight = ref(mq.matches)
const onMq = () => { tight.value = mq.matches }
onMounted(() => mq.addEventListener('change', onMq)); onUnmounted(() => mq.removeEventListener('change', onMq))
const y = (d: string) => (d.slice(0, 4) === cal.today.slice(0, 4) ? '' : ' ' + d.slice(0, 4))
const title = computed(() => {
  if (cal.narrow && cal.view === 'week') { const d = cal.phoneTop || cal.anchor; return month(d) + y(d) }
  if (cal.view === 'month') return `${month(cal.anchor)} ${cal.anchor.slice(0, 4)}`
  const a = monday(cal.anchor), b = add(a, 6)
  return tight.value ? weekRangeShort(a, b) : weekRange(a, b)
})
function step(n: number) {
  if (cal.view === 'week') { cal.anchor = add(cal.anchor, 7 * n); return }
  const [yy, m] = cal.anchor.split('-').map(Number), d = new Date(yy, m - 1 + n, 1)
  cal.anchor = `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-01`
}
const today = () => { cal.anchor = cal.today }
</script>

<template>
  <PageHead :sub="cal.narrow && cal.view === 'week' ? t('calendar.weekNo', { n: weekNo(cal.phoneTop || cal.anchor) }) : undefined" :title="title" :action="t('calendar.new')" :loading="!cal.loaded" @act="newEvent()">
    <template #nav>
      <template v-if="!cal.narrow || cal.view === 'month'"><IconButton icon="prev" :title="t('calendar.back')" @click="step(-1)" /><IconButton icon="next" :title="t('calendar.next')" @click="step(1)" /></template>
      <template v-if="!cal.narrow"><button class="btn" type="button" @click="today">{{ t('calendar.today') }}</button><span class="t k-title">{{ title }}</span></template>
    </template>
    <template #switch>
      <template v-if="cal.narrow">
        <IconButton :icon="cal.view === 'week' ? 'cal' : 'list'" :title="cal.view === 'week' ? t('calendar.month') : t('calendar.list')" @click="cal.view = cal.view === 'week' ? 'month' : 'week'" />
      </template>
      <template v-else>
        <template v-if="cal.view === 'week'">
          <IconButton icon="burger" :title="t('calendar.manage')" class="k-dside" @click="drawer = drawer === 'side' ? '' : 'side'" />
          <button type="button" class="ib k-count k-dtray" :title="t('calendar.myTasks')" :aria-label="t('calendar.myTasks')" @click="drawer = drawer === 'tray' ? '' : 'tray'"><Icon name="tasks" /><i v-if="trayCount">{{ trayCount }}</i></button>
        </template>
        <ChoiceBar v-model="cal.view" :options="[['week', t('calendar.week')], ['month', t('calendar.month')]]" :label="t('calendar.view')" />
      </template>
    </template>
  </PageHead>
  <template v-if="cal.narrow"><AgendaView v-if="cal.view === 'week'" /><PhoneMonth v-else /></template>
  <div v-else class="content k-cal" :class="[cal.view, drawer && 'open-' + drawer]">
    <template v-if="cal.view === 'week'">
      <div v-if="drawer" class="k-scrim" @click="drawer = ''"></div>
      <SideBar mini />
      <WeekView />
      <TaskRail @pointerleave="drawer === 'tray' && held.on && (drawer = '')" />
    </template>
    <MonthView v-else />
  </div>
  <EventForm v-if="cal.form" :key="`${cal.form.id ?? (cal.form.absence ? 'a' + cal.form.absence : cal.form.marked ? 'm' + cal.form.marked.day : 'neu')}`" />
  <DaySheet />
  <BookingDialogs />
  <SubDialog />
  <TaskDialog v-if="plan.open" :key="(plan.open.task?.id ?? 'neu') + (plan.open.occ ?? '')" :task="plan.open.task" :own="plan.open.task ? !plan.open.task.team : !!plan.open.own" :pick="!plan.open.task" :plan="plan.open" @close="plan.open = null; load()" />
  <AppDialog v-if="scope.ask" :title="t(scope.ask.what, { title: scope.ask.title })" @close="scope.ask.pick(null)">
    <div class="k-four"><button type="button" class="btn" autofocus @click="scope.ask.pick('one')">{{ t(scope.ask.days || scope.ask.task ? 'calendar.onlyDay' : 'calendar.onlyThis') }}</button><button type="button" class="btn" @click="scope.ask.pick('following')">{{ scope.ask.days ? t('calendar.allDays', { n: scope.ask.days }) : t(scope.ask.task ? 'calendar.wholeSeries' : 'calendar.following') }}</button></div>
  </AppDialog>
</template>
