// My tasks next to and in the week. The rules live on the server; this only shows what is possible.
import { computed, reactive } from 'vue'
import { toast } from '../api'
import { t } from '../i18n'
import { shortDay } from '../i18n/format'
import { change, type OwnTask, type Task, tk } from '../tasks/store'
import type { Target } from './drag'
import { add, AHEAD, askScope, cal, load, type Slot, span, tm } from './store'

export type SlotX = Slot
export const plan = reactive({ open: null as null | { task: Task | OwnTask | null; slot: Slot | null; occ: string | null; /** new task: preselect other task instead of project task */ own?: boolean } })

export const todo = computed(() => tk.todo.flatMap((x) => { const t = tk.team.find((y) => y.id === x.id); return t ? [{ ...t, back: x.back, occ: null as string | null }] : [] }))
export const trayCount = computed(() => todo.value.length + tk.own.filter((t) => !t.done).length)
export const limitOf = (team: boolean) => (team && tk.sprint.end ? tk.sprint.end : add(cal.today, AHEAD))

async function then(ok: Promise<boolean>, text?: string) { if (await ok && text) toast(text); await load() }

export const checkSlot = (s: Slot) => then(change('POST', `/${s.task}/check`, { done: !s.done, occ: s.occ }))
export const checkTask = (t: Task) => then(change('POST', `/${t.id}/check`, { done: !t.done }))
export const placeTask = (t: { id: number; occ: string | null }, at: Target) => then(change('PUT', `/${t.id}/slot`, { ...at, occ: t.occ }))
/** Only a single occurrence of a routine can go back to the bar */
export async function moveSlot(s: Slot, at: Target | 'tray') {
  if (at === 'tray') return then(change('PUT', `/${s.task}/slot`, { day: null, occ: s.occ }), s.repeat ? t('calendar.trayOnce') : undefined)
  if (at.day === s.day && at.start === s.start && (at.minutes ?? s.minutes) === s.minutes) return
  const to = { minutes: s.minutes, ...at }, was = { day: s.day, start: s.start, minutes: s.minutes }
  Object.assign(s, to)
  if (s.repeat) {
    const how = await askScope(s.title, at.minutes === undefined ? 'calendar.askMove' : 'calendar.askChange', undefined, true)
    if (!how) { Object.assign(s, was); return }
    if (how === 'following') return then(change('PUT', `/${s.task}/slot`, { ...to, occ: s.occ, all: true }), t('calendar.seriesMoved'))
  }
  return then(change('PUT', `/${s.task}/slot`, { ...to, occ: s.occ }), s.repeat ? t('calendar.onlyOnce', { when: `${shortDay(at.day)}, ${at.minutes === undefined ? tm(at.start) : span(to)}` }) : undefined)
}

export const taskOf = (s: Slot): Task => tk.team.find((t) => t.id === s.task) ?? { id: s.task, title: s.title, note: s.note, minutes: s.minutes, team: s.team, who: null, done: s.done, inSprint: s.team, last: null, open: 0, private: s.private, repeat: s.repeat, days: s.days, project: s.project, planned: true, origin: s.origin }
export function openSlot(s: Slot) {
  if (s.done || s.missed) return
  plan.open = { task: taskOf(s), slot: s, occ: s.occ }
}
