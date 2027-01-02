<script setup lang="ts">
import { computed, nextTick, ref } from 'vue'
import Icon from '../components/Icon.vue'
import IconButton from '../components/IconButton.vue'
import PersonFace from '../components/PersonFace.vue'
import { state } from '../api'
import { held, wasDragged } from '../drag'
import { t } from '../i18n'
import { duration, shortDay, weekdayShort } from '../i18n/format'
import { add, tm, wd } from '../cal/store'
import { type Person, team } from '../people'
import { board, type Col, colKey, dragTask, keys } from './board'
import OriginLink from './OriginLink.vue'
import MineList from './MineList.vue'
import TaskMark from './TaskMark.vue'
import { awayDays, projectOf, type Task, tk } from './store'
import ProjectFilter from './ProjectFilter.vue'

const props = defineProps<{ person: Person | null; tasks: Task[]; cols: { id: Col; name: string }[]; locked: boolean; phone?: boolean }>()
const emit = defineEmits<{ create: []; open: [Task]; plan: [Task] }>()
const mine = computed(() => props.phone && props.person?.id === state.me.id)
const at = (x: Task) => { const s = tk.next.find((y) => y.task === x.id); return s ? `${shortDay(s.day)}, ${tm(s.start)}` : '' }
const key = computed(() => colKey(props.person?.id ?? null))
const sum = computed(() => props.tasks.reduce((n, x) => n + x.minutes, 0))
const face = (id: number | null) => team.find((p) => p.id === id)
const away = computed(() => {
  const l = props.person && !state.single ? awayDays(props.person.id) : []
  if (!l.length) return null
  const a = l[0], z = l[l.length - 1], day = (d: string) => weekdayShort(wd(d))
  return { short: l.length === 1 ? day(a) : add(a, l.length - 1) === z ? `${day(a)}–${day(z)}` : t('tasks.days', { n: l.length }), tip: [t('calendar.away'), ...l.map(shortDay)].join('\n') }
})
const LOTS = 10
const q = ref(''), finding = ref(false), input = ref<HTMLInputElement>()
const lots = computed(() => !props.person && (props.tasks.length > LOTS || finding.value || !!q.value))
const list = computed(() => props.person || board.project === null ? found.value : found.value.filter((x) => x.project === board.project))
const found = computed(() => { const s = q.value.trim().toLowerCase(); return !props.person && s ? props.tasks.filter((x) => s.split(/\s+/).every((w) => (x.title + ' ' + x.note).toLowerCase().includes(w))) : props.tasks })
function find() { finding.value = !finding.value; q.value = ''; if (finding.value) nextTick(() => input.value?.focus()) }
function open(x: Task) { if (!wasDragged()) emit('open', x) }
</script>

<template>
  <section class="tk-col" :class="{ back: !person, mine: person?.id === state.me.id, over: held.on && board.over === key && !board.at }" :data-col="key" :aria-label="person?.name ?? t('general.backlog')">
    <header v-if="!phone">
      <PersonFace v-if="person && !state.single" :person="person" /><span v-else-if="!person" class="tk-box"><Icon name="stack" /></span>
      <h3 :title="person?.name">{{ person ? person.name.split(' ')[0] : t('general.backlog') }}</h3>
      <span v-if="away" class="tk-away" tabindex="0" :data-tip="away.tip" :aria-label="away.tip.replaceAll('\n', ', ')"><Icon name="moon" /><span>{{ away.short }}</span></span>
      <span v-if="person" class="tk-sum" :title="t('tasks.planned')"><Icon name="clock" />{{ duration(sum) }}</span>
      <IconButton v-if="lots" icon="search" class="sm" :class="{ on: finding }" :title="t('tasks.find')" :aria-expanded="finding" @click="find" />
      <span v-if="!person" class="tk-num">{{ tasks.length }}</span>
    </header>
    <label v-if="finding || (phone && lots)" class="tk-find"><Icon name="search" /><input ref="input" v-model="q" class="inp" type="search" :placeholder="t('general.search')" :aria-label="t('tasks.find')" autocomplete="off" data-bwignore data-1p-ignore data-lpignore="true" @keydown.esc.stop="phone ? (q = '') : find()"></label>
    <ProjectFilter v-if="!person" />
    <div class="tk-list">
      <template v-if="locked">
        <div v-for="x in list" :key="x.id" class="tk-card locked" :class="{ done: x.done, tap: mine && !x.done }" :data-task="x.id" role="button" tabindex="0" :title="x.title" @click="mine && !x.done ? emit('plan', x) : emit('open', x)" @keydown.enter.self="mine && !x.done ? emit('plan', x) : emit('open', x)">
          <TaskMark v-if="person" :task="x" @click.stop /><span class="w">{{ x.title }}<small v-if="projectOf(x.project)" class="pj"><i :style="{ background: projectOf(x.project)!.color }"></i>{{ projectOf(x.project)!.name }}</small></span><small v-if="mine && !x.done" class="at" :class="{ no: !at(x) }"><Icon name="cal" />{{ at(x) || t('tasks.unplanned') }}</small><OriginLink small :origin="x.origin" />
          <span v-if="!person && x.open" class="k-open" :title="t('calendar.openSprints', { n: x.open })">{{ x.open }}×</span>
        </div>
        <MineList v-if="person?.id === state.me.id && !phone" @plan="emit('plan', $event)" />
      </template>
      <div v-for="x in list" v-else :key="x.id" class="tk-card" :class="{ held: held.on && board.id === x.id, before: board.at?.id === x.id && !board.at.after, after: board.at?.id === x.id && board.at.after }" :data-task="x.id" role="button" tabindex="0" :title="x.title" :aria-keyshortcuts="phone ? undefined : 'Shift+ArrowLeft Shift+ArrowRight Shift+ArrowUp Shift+ArrowDown'"
        @pointerdown="phone || dragTask($event, x)" @click="open(x)" @keydown.enter.self.prevent="emit('open', x)" @keydown.space.self.prevent="emit('open', x)" @keydown.self="keys($event, x, cols)">
        <span class="w">{{ x.title }}<small v-if="projectOf(x.project)" class="pj"><i :style="{ background: projectOf(x.project)!.color }"></i>{{ projectOf(x.project)!.name }}</small></span>
        <span v-if="x.open" class="k-open" :title="t('calendar.openSprints', { n: x.open })">{{ x.open }}×</span>
        <small>{{ duration(x.minutes) }}</small>
        <PersonFace v-if="!person && !state.single && face(x.last)" :person="face(x.last)!" class="pale" />
      </div>
      <div v-if="person && !locked && !phone" class="tk-free" aria-hidden="true"><Icon name="plus" /></div>
      <MineList v-if="!locked && !phone && person?.id === state.me.id" @plan="emit('plan', $event)" />
      <p v-if="!(person && !locked && !phone) && !tasks.length && (!person || phone)" class="tk-none">{{ t('tasks.empty') }}<button v-if="!person && !phone" type="button" class="btn" @click="emit('create')"><Icon name="plus" /> {{ t('tasks.new') }}</button></p>
      <p v-else-if="(q || board.project !== null) && !person && !list.length" class="tk-none">{{ t('general.noHits') }}</p>
    </div>
  </section>
</template>
