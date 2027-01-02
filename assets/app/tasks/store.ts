import { computed, reactive, watch } from 'vue'
import { api, ApiError, state, toast } from '../api'
import { onChange } from '../changes'
import { held } from '../drag'
import { hideGone, load, type Slot } from '../cal/store'
import { type Key, t } from '../i18n'
import { weekdayShort } from '../i18n/format'
import { loadPeople, type Person, team } from '../people'
import { keep, remove } from '../undo'

export type Repeat = '' | 'daily' | 'weekly' | 'biweekly' | 'monthly'
export type Origin = { note: number } | { account: number; message: string } | null
export interface Task {
  id: number; title: string; note: string; minutes: number
  /** Project task of the team (backlog, sprint); otherwise an other task, and then only one's own */
  team: boolean
  who: number | null; done: boolean; inSprint: boolean
  /** Who had it in the previous sprint, and in how many sprints it stayed open */
  last: number | null; open: number
  private: boolean; repeat: Repeat; /** chosen weekdays, empty = a single one */ days: number[]; project: number | null; planned: boolean; origin: Origin
}
/** occ: only this occurrence of a routine; back: was in the calendar but did not get done */
export interface OwnTask extends Task { occ: string | null; back: boolean }
export interface Sprint {
  n: number; running: boolean; over: boolean; days: string[]; away: Record<number, string[]>
  weeks?: 1 | 2; start?: string; end?: string
  next?: Record<1 | 2, { start: string; end: string }>
}
export interface Project { id: number; name: string; color: string }
interface State {
  sprint: Sprint; team: Task[]; own: OwnTask[]; todo: { id: number; back: boolean }[]
  projects: Project[]
  /** Deleted projects with their open tasks; until: gone for good on this day */
  archive: (Project & { until: string; tasks: number })[]
  next: Slot[]
  history: { n: number; done: number; open: number }[]
  durations: number[]
}

export const tk = reactive<State & { loaded: boolean }>({
  loaded: false, sprint: { n: 1, running: false, over: false, days: [], away: {} }, team: [], own: [], todo: [], projects: [], archive: [], next: [], history: [], durations: [15, 30, 45, 60, 90, 120, 150, 180, 210, 240],
})

const clean = (r: State): Partial<State> => ({ team: keep('task', r.team), own: keep('task', r.own), todo: keep('task', r.todo), next: keep('slot', r.next) })
const set = (r: State) => { Object.assign(tk, r, clean(r), { loaded: true }) }
export function removeTask(x: Task) {
  remove({ url: '/api/tasks/' + x.id, text: t('general.deleted'), hides: { task: (y) => y.id === x.id, slot: (s) => s.task === x.id }, reload: () => { loadTasks(); load() } })
  Object.assign(tk, clean(tk))
  hideGone()
}

let version = 0
let later = false
/** An older response must not overwrite a newer state */
async function take<T extends State>(req: Promise<T>): Promise<T> {
  const v = ++version
  const r = await req
  if (v !== version) return r
  if (held.down) later = true
  else set(r)
  return r
}

export async function loadTasks() {
  const v = ++version
  try {
    const r = await api<State>('GET', '/api/tasks')
    if (v !== version) return
    // Nothing jumps while someone is dragging; the new state follows right after
    if (held.down) { later = true; return }
    set(r)
  } catch { /* keep the current state */ }
}
watch(() => held.down, (down) => { if (!down && later) { later = false; window.setTimeout(loadTasks) } })

/** If someone else was faster, a short message and the new state appear */
export async function change(method: string, path: string, body?: unknown): Promise<boolean> {
  try { await take(api<State>(method, '/api/tasks' + path, body)); return true } catch (e) {
    toast((e as Error).message)
    if (e instanceof ApiError) loadTasks()
    return false
  }
}

export async function moveTask(x: Task, who: number | null, before: number | null) {
  const was = tk.team, l = was.filter((y) => y.id !== x.id), i = l.findIndex((y) => y.id === before)
  l.splice(i < 0 ? l.length : i, 0, { ...x, who })
  tk.team = l
  const mine = ++moves
  if (await change('POST', `/${x.id}/move`, { who, before }) || mine !== moves) return
  if (held.down) later = true
  else tk.team = was
}
let moves = 0

export const REPEAT: Record<Repeat, Key> = { '': 'tasks.never', daily: 'tasks.daily', weekly: 'tasks.weekly', biweekly: 'tasks.biweekly', monthly: 'tasks.monthly' }

export const rhythm = (x: { repeat: Repeat; days?: number[] }) => t(REPEAT[x.repeat]) + (x.days?.length ? ': ' + daysText(x.days) : '')
export const daysText = (l: number[]) => [...l].sort().map(weekdayShort).join(', ')
export const projectOf = (id: number | null) => tk.projects.find((p) => p.id === id) ?? null

export const backlog = computed(() => tk.team.filter((t) => !t.done && t.who === null))
export const sprintTasks = computed(() => tk.team.filter((t) => (tk.sprint.running ? t.inSprint : t.who !== null && !t.done)))
export const people = computed<Person[]>(() => (state.single ? team.filter((p) => p.id === state.me.id) : team))
export const plan = reactive({ weeks: 1 as 1 | 2 })
export const awayDays = (id: number) => { const end = tk.sprint.end ?? tk.sprint.next?.[plan.weeks].end ?? ''; return (tk.sprint.away[id] ?? []).filter((d) => d <= end).sort() }
export const ofPerson = (id: number) => sprintTasks.value.filter((x) => x.who === id).sort((a, b) => Number(a.done) - Number(b.done))
export const teamCall = computed(() => (tk.sprint.running ? tk.sprint.over : tk.team.length > 0))
export const mayCheck = (t: Task) => t.who === state.me.id && (!t.team || (tk.sprint.running && t.inSprint))

export function startTasks(looking: () => boolean) {
  loadTasks()
  onChange('people', () => (held.down ? false : void loadPeople(true)))
  onChange('tasks', () => { loadTasks() }, () => looking() && !state.single && (!tk.sprint.running || tk.sprint.over))
}

export const asTask = (s: Slot): Task => ({ id: s.task, title: s.title, note: s.note, minutes: s.minutes, team: false, who: state.me.id, done: s.done, inSprint: false, last: null, open: 0, private: s.private, repeat: s.repeat, days: s.days, project: null, planned: true, origin: s.origin })
