<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue'
import AppDialog from '../components/AppDialog.vue'
import ChoiceBar from '../components/ChoiceBar.vue'
import DurationPick from '../components/DurationPick.vue'
import HintDot from '../components/HintDot.vue'
import Icon from '../components/Icon.vue'
import PersonFace from '../components/PersonFace.vue'
import SwitchRow from '../components/SwitchRow.vue'
import WeekdayPick from '../components/WeekdayPick.vue'
import { state, toast } from '../api'
import { t } from '../i18n'
import { duration, shortDay } from '../i18n/format'
import { cal, range, type Slot, tm, wd } from '../cal/store'
import { limitOf } from '../cal/tasks'
import { board } from './board'
import OriginLink from './OriginLink.vue'
import { backlog, change, people, projectOf, removeTask, REPEAT, type Repeat, type Task, tk } from './store'

/** from: from a mail or note. pick: new tasks can be a project task or an other task */
interface From { title: string; note?: string; origin: { fromMail: { account: number; message: string } } | { fromNote: number } | null }
const props = defineProps<{ task: Task | null; own: boolean; pick?: boolean; from?: From; plan?: { slot: Slot | null; occ: string | null } }>()
const emit = defineEmits<{ close: [] }>()
const slot = props.plan?.slot ?? null
const timed = !!props.plan && !!props.task
const series = !!slot?.repeat
/** A single occurrence of a routine that is in the list: only its slot can change here */
const once = timed && !slot && !!props.plan!.occ
/** The content of sprint tasks belongs to the team */
const fixed = timed && !!props.task?.team
const f = reactive({
  title: props.task?.title ?? props.from?.title ?? '', note: props.task?.note ?? props.from?.note ?? '', minutes: slot?.minutes ?? props.task?.minutes ?? null as number | null,
  repeat: props.task?.repeat ?? '' as Repeat, private: props.task?.private ?? false, who: props.task?.who ?? null as number | null,
  day: slot?.day ?? '', start: slot?.start ?? 540, project: props.task?.project ?? (props.task ? null : board.project ?? (tk.projects.length ? null : -1)) as number | null, newProject: '',
})
const own = ref(props.own)
const wdays = ref<number[]>(props.task?.days?.length ? [...props.task.days] : [wd(slot?.day ?? cal.today)])
const weekly = computed(() => own.value && !once && (f.repeat === 'weekly' || f.repeat === 'biweekly'))
/** Routines are scheduled right away, one-off tasks go into the list without a date */
const times = computed(() => timed || (own.value && !props.from && !!f.repeat))
const dated = computed(() => once || (!weekly.value && f.repeat !== 'daily'))
watch(() => f.repeat, (r) => { if (r && !f.day) f.day = cal.today })
const busy = ref(false), sure = ref(false)
const ready = computed(() => f.title.trim() !== '' && f.minutes !== null && (own.value || fixed || (f.project === -1 ? f.newProject.trim() !== '' : f.project !== null)))
const mayAssign = computed(() => cal.narrow && !timed && !!props.task?.team && !tk.sprint.running)
const days = computed(() => { const l = range(cal.today, 32).filter((d) => f.repeat === 'monthly' || d <= limitOf(!!props.task?.team)); return slot && !l.includes(slot.day) ? [slot.day, ...l] : l })
const starts = computed(() => [...new Set([...Array.from({ length: 96 }, (_, i) => i * 15), f.start])].sort((a, b) => a - b))

async function store(): Promise<boolean> {
  const id = props.task?.id, at = '/' + id
  if (once || fixed) {
    if (f.day === (slot?.day ?? '') && (!f.day || (f.start === slot?.start && f.minutes === slot?.minutes))) return true
    return change('PUT', at + '/slot', f.day ? { day: f.day, start: f.start, minutes: f.minutes, occ: props.plan!.occ } : { day: null, occ: props.plan!.occ })
  }
  const content = { title: f.title, note: f.note, minutes: f.minutes }
  if (own.value) return change(id ? 'PATCH' : 'POST', id ? at : '', { ...content, private: f.private, repeat: f.repeat, days: weekly.value ? wdays.value : [], day: dated.value && times.value ? f.day || null : null, start: f.start, occ: props.plan?.occ ?? null, ...props.from?.origin })
  const project = f.project === -1 ? { newProject: f.newProject } : { project: f.project }
  if (!id) return change('POST', '', { ...content, team: true, ...project, ...props.from?.origin })
  if (!await change('PATCH', at, { ...content, ...project })) return false
  return !mayAssign.value || f.who === props.task!.who || change('POST', at + '/move', { who: f.who, before: f.who === null ? backlog.value[0]?.id ?? null : null })
}
async function save() {
  if (!ready.value || busy.value) return
  busy.value = true
  const ok = await store()
  busy.value = false
  if (ok && (props.from || (props.plan && !props.task && !own.value))) toast(t(own.value ? 'tasks.inOwn' : 'tasks.inBacklog'))
  if (ok) emit('close')
}
function remove() {
  if (!props.task || fixed) return emit('close')
  if (props.task.planned && props.task.repeat && !sure.value) { sure.value = true; return }
  emit('close')
  removeTask(props.task)
}
</script>

<template>
  <AppDialog v-if="!sure" :title="fixed ? f.title : task ? t('tasks.task') : from || pick ? t('tasks.new') : own ? t('tasks.extra') : t('tasks.new')" :action="t('general.save')" :cancel="t('general.delete')" :confirm="!!task && !fixed" closable :busy="busy" :disabled="!ready" @close="emit('close')" @cancel="remove" @act="save">
    <form @submit.prevent="save">
      <div v-if="pick || from" class="field"><span>{{ t('tasks.kind') }}</span><ChoiceBar :model-value="own ? 1 : 0" :options="[[0, t('tasks.projectTask'), state.single ? undefined : t('tasks.toBacklog')], [1, t('general.extraTask'), t('tasks.toOwn')]]" :label="t('tasks.kind')" class="wide" @update:model-value="own = $event === 1" /></div>
      <p v-if="fixed && projectOf(task!.project)" class="pj big"><i :style="{ background: projectOf(task!.project)!.color }"></i>{{ projectOf(task!.project)!.name }}</p>
      <OriginLink v-if="task" :origin="task.origin" class="up" @open="emit('close')" />
      <p v-if="fixed && f.note" class="k-desc pre">{{ f.note }}</p>
      <template v-if="!fixed">
        <label class="field"><span>{{ t('tasks.what') }}</span><input v-model="f.title" class="inp" maxlength="200" autofocus></label>
        <label class="field"><span>{{ t('tasks.note') }}</span><textarea v-model="f.note" class="inp" rows="3" maxlength="5000"></textarea></label>
      </template>
      <div v-if="!timed" class="field"><span>{{ t('tasks.howLong') }}</span><DurationPick v-model="f.minutes" /></div>
      <div v-if="!own && !fixed" class="field"><span>{{ t('tasks.project') }}</span><select v-model="f.project" class="inp" :aria-label="t('tasks.project')"><option :value="null" disabled>{{ t('tasks.chooseProject') }}</option><option v-for="p in [...tk.projects].sort((a, b) => a.name.localeCompare(b.name))" :key="p.id" :value="p.id">{{ p.name }}</option><option :value="-1">{{ t('tasks.newProject') }}</option></select>
        <input v-if="f.project === -1" v-model="f.newProject" class="inp" style="margin-top:8px" maxlength="60" :placeholder="t('tasks.projectName')" :aria-label="t('tasks.projectName')"></div>
      <div v-if="mayAssign" class="field" role="radiogroup" :aria-label="t('tasks.who')"><span>{{ t('tasks.who') }}</span><div class="tk-whos">
        <label v-for="p in [null, ...people]" :key="p?.id ?? 0"><input v-model="f.who" type="radio" name="who" :value="p?.id ?? null"><PersonFace v-if="p && !state.single" :person="p" /><span v-else class="tk-box"><Icon :name="p ? 'user' : 'stack'" /></span>{{ p ? p.name.split(' ')[0] : t('general.backlog') }}</label>
      </div></div>
      <SwitchRow v-if="own" v-model="f.private" :label="t('general.private')" :hint="t(state.single ? 'general.privateAlone' : 'general.privateHint')" />
      <label v-if="own && !from && !once" class="field"><span>{{ t('tasks.repeat') }}</span><select v-model="f.repeat" class="inp"><option v-for="(l, k) in REPEAT" :key="k" :value="k">{{ t(l) }}</option></select><small v-if="f.repeat && !f.private" class="help">{{ t('general.workOnly') }}</small></label>
      <WeekdayPick v-if="weekly" v-model="wdays" class="field" />
      <div v-if="times" :class="timed && dated ? 'k-three' : 'k-two'">
        <label v-if="dated" class="field"><span>{{ t('tasks.day') }}<HintDot v-if="series" :text="t('tasks.seriesHint')" /></span><select v-model="f.day" class="inp"><option v-if="!f.repeat || once" value="">{{ t('tasks.unplanned') }}</option><option v-for="d in days" :key="d" :value="d">{{ shortDay(d) }}</option></select></label>
        <label class="field"><span>{{ t('tasks.start') }}</span><select v-model="f.start" class="inp" :disabled="!f.day && dated"><option v-for="m in starts" :key="m" :value="m">{{ tm(m) }}</option></select></label>
        <label v-if="timed" class="field"><span>{{ t('general.duration') }}</span><select v-model="f.minutes" class="inp"><option v-for="m in tk.durations" :key="m" :value="m">{{ duration(m) }}</option></select></label>
      </div>
      <button type="submit" hidden></button>
    </form>
  </AppDialog>
  <AppDialog v-else :title="t('tasks.deleteAsk', { title: f.title })" confirm danger :action="t('general.delete')" :busy="busy" @close="sure = false" @act="remove"><p style="margin:0">{{ t('tasks.deleteSeries') }}</p></AppDialog>
</template>
