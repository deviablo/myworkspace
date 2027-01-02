<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import AppDialog from '../components/AppDialog.vue'
import ChoiceBar from '../components/ChoiceBar.vue'
import HintDot from '../components/HintDot.vue'
import Icon from '../components/Icon.vue'
import PageHead from '../components/PageHead.vue'
import { pref } from '../api'
import { plan as askSoon } from '../changes'
import { t } from '../i18n'
import { duration, shortDay } from '../i18n/format'
import { loadPeople } from '../people'
import { cal, type Slot } from '../cal/store'
import { board } from './board'
import BoardView from './BoardView.vue'
import CloseView from './CloseView.vue'
import OriginLink from './OriginLink.vue'
import PhoneBoard from './PhoneBoard.vue'
import { change, loadTasks, people, plan, projectOf, sprintTasks, type Task, tk } from './store'
import TaskDialog from './TaskDialog.vue'

loadPeople(); loadTasks()
const route = useRoute(), router = useRouter()
const open = ref<{ task: Task | null; own?: boolean; plan?: { slot: Slot | null; occ: string | null } } | null>(null)
function planned(x: Task) { const s = tk.next.find((y) => y.task === x.id) ?? null; open.value = { task: x, own: !x.team, plan: { slot: s, occ: s?.occ ?? null } } }
const create = () => { open.value = { task: null, own: cal.narrow && board.tab === 'own' } }
const ask = ref<'' | 'abort' | 'close'>(''), busy = ref(false)
plan.weeks = pref.get('ws.sprint.weeks') === '2' ? 2 : 1
const weeks = computed({ get: () => tk.sprint.weeks ?? plan.weeks, set: (w) => { plan.weeks = w; pref.set('ws.sprint.weeks', String(w)) } })
const when = (p?: { start?: string; end?: string }) => (p?.start && p.end ? `${shortDay(p.start)} – ${shortDay(p.end)}` : undefined)
const lengths = computed(() => ([[1, t('tasks.week1')], [2, t('tasks.week2')]] as const).map(([n, l]) => [n, l, tk.sprint.running ? undefined : when(tk.sprint.next?.[n])] as const))
watch(() => [tk.sprint.running, tk.sprint.over], askSoon, { immediate: true })

watch(() => [route.query.id, tk.loaded] as const, ([id, loaded]) => {
  if (!id || !loaded) return
  const x = tk.team.find((y) => y.id === Number(id))
  if (x) board.tab = x.who
  if (x) open.value = { task: x }
  router.replace('/tasks')
}, { immediate: true })

// During a sprint project tasks can only be read
const look = computed(() => (tk.sprint.running && open.value?.task?.team && !open.value.plan ? open.value.task : null))

async function run(what: 'start' | 'abort' | 'close') {
  busy.value = true
  await change('POST', '/sprint/' + what, what === 'start' ? { weeks: weeks.value } : {})
  busy.value = false; ask.value = ''
}
const left = computed(() => sprintTasks.value.filter((x) => !x.done).length)
const main = computed(() => (!tk.sprint.running ? { text: t('tasks.startSprint'), act: () => run('start'), off: !sprintTasks.value.length, go: true }
  : tk.sprint.over ? { text: t('tasks.closeSprint'), act: () => { ask.value = 'close' }, off: false, go: true } : { text: t('tasks.abortSprint'), act: () => { ask.value = 'abort' }, off: false, go: false }))
</script>

<template>
  <PageHead :title="t('calendar.sprintN', { n: tk.sprint.n })" :action="t('tasks.new')" no-fab :loading="!tk.loaded" @act="open = { task: null }" />
  <div v-if="tk.loaded" class="content tk">
    <div class="tk-head">
      <h2 :tabindex="tk.sprint.running ? 0 : undefined" :data-tip="tk.sprint.running ? when(tk.sprint) : undefined" :aria-description="tk.sprint.running ? when(tk.sprint) : undefined">{{ t('calendar.sprintN', { n: tk.sprint.n }) }}</h2>
      <HintDot v-if="!tk.sprint.running" class="tk-how" :text="t('tasks.how')" />
      <ChoiceBar v-if="!tk.sprint.over" v-model="weeks" :options="lengths" :label="t('tasks.length')" :locked="tk.sprint.running" />
      <button type="button" class="btn tk-go" :class="{ sug: main.go }" :disabled="busy || main.off" @click="main.act">{{ main.text }}</button>
    </div>
    <CloseView v-if="tk.sprint.over" />
    <PhoneBoard v-else-if="cal.narrow" @open="open = { task: $event }" @create="create" @plan="planned" />
    <BoardView v-else @open="open = { task: $event }" @create="create" @plan="planned" />
  </div>
  <div v-if="tk.loaded" class="tk-foot"><button type="button" class="btn" @click="create"><Icon name="plus" /> {{ t('tasks.new') }}</button><button type="button" class="btn" :class="{ sug: main.go }" :disabled="busy || main.off" @click="main.act">{{ main.text }}</button></div>
  <AppDialog v-if="look" :title="look.title" @close="open = null">
    <p v-if="projectOf(look.project)" class="pj big"><i :style="{ background: projectOf(look.project)!.color }"></i>{{ projectOf(look.project)!.name }}</p>
    <OriginLink :origin="look.origin" class="up" @open="open = null" />
    <p class="k-desc">{{ duration(look.minutes) }} · {{ people.find((p) => p.id === look!.who)?.name ?? t('general.backlog') }}</p>
    <p v-if="look.note" class="k-desc pre">{{ look.note }}</p>
    <p class="muted small" style="margin:0">{{ t('tasks.lockedNow') }}</p>
  </AppDialog>
  <TaskDialog v-else-if="open" :key="open.task?.id ?? 'neu'" :task="open.task" :own="!!open.own" :plan="open.plan" :pick="!open.task" @close="open = null" />
  <AppDialog v-if="ask === 'abort'" :title="t('tasks.abortAsk', { n: tk.sprint.n })" confirm :action="t('tasks.abortSprint')" :cancel="t('tasks.keep')" :busy="busy" @close="ask = ''" @act="run('abort')">
    <p style="margin:0">{{ t('tasks.abortText') }}</p>
  </AppDialog>
  <AppDialog v-if="ask === 'close'" :title="t('tasks.closeAsk', { n: tk.sprint.n })" confirm :action="t('tasks.closeSprint')" :busy="busy" @close="ask = ''" @act="run('close')">
    <p style="margin:0">{{ left ? t('tasks.closeText', { n: left }) : t('tasks.closeAll') }}</p>
  </AppDialog>
</template>
