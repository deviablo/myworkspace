import { nextTick, reactive } from 'vue'
import { grab } from '../drag'
import { t } from '../i18n'
import { backlog, moveTask, type Task } from './store'

/** A column: null = backlog, 'own' = my other tasks, otherwise the person */
export type Col = number | null | 'own'
export const board = reactive({
  id: 0,
  project: null as number | null,
  /** 'b' = backlog */
  over: '' as string,
  at: null as null | { id: number; after: boolean },
  /** Phone only; undefined = nothing tapped yet */
  tab: undefined as Col | undefined,
  /** For screen readers */
  said: '',
})
export const colKey = (c: Col) => (c === null ? 'b' : String(c))
const clear = () => { board.over = ''; board.at = null }
const end = () => { board.id = 0; clear() }
const under = (x: number, y: number, sel: string) => (document.elementFromPoint(x, y) as HTMLElement | null)?.closest<HTMLElement>(sel) ?? null

/** Which task follows in the full backlog; search may be hiding some */
function before(task: Task): number | null | undefined {
  const at = board.at, l = backlog.value.filter((x) => x.id !== task.id)
  if (!at) return undefined
  if (!at.after) return at.id
  return l[l.findIndex((x) => x.id === at.id) + 1]?.id ?? null
}

export function dragTask(e: PointerEvent, task: Task) {
  const mine = grab(e, {
    label: task.title, touch: true, end,
    look(x, y) {
      clear()
      const col = under(x, y, '[data-col]')
      if (!col) return
      board.over = col.dataset.col!
      if (board.over !== 'b') return
      const seen = [...col.querySelectorAll<HTMLElement>('[data-task]')], cards = seen.filter((c) => c.dataset.task !== String(task.id)), i = seen.findIndex((c) => c.dataset.task === String(task.id))
      const next = cards.find((c) => { const q = c.getBoundingClientRect(); return y < q.top + q.height / 2 }), last = cards[cards.length - 1]
      // It is already here, even if search hides something in between
      if (i >= 0 && next === seen[i + 1]) return
      board.at = next ? { id: Number(next.dataset.task), after: false } : last ? { id: Number(last.dataset.task), after: true } : null
    },
    drop() {
      if (!board.over) return
      const who = board.over === 'b' ? null : Number(board.over)
      if (who === null) { if (board.at || task.who !== null) moveTask(task, null, before(task) ?? null) } else if (who !== task.who) moveTask(task, who, null)
    },
    scroll(x, y) { const el = under(x, y, '.tk-list'); return el && { el, top: el.getBoundingClientRect().top } },
  })
  if (mine) board.id = task.id
}

/** With Shift the arrow keys take the task along: sideways to other people, up and down within the backlog */
export function keys(e: KeyboardEvent, task: Task, cols: { id: Col; name: string }[]) {
  const dx = e.key === 'ArrowRight' ? 1 : e.key === 'ArrowLeft' ? -1 : 0, dy = e.key === 'ArrowDown' ? 1 : e.key === 'ArrowUp' ? -1 : 0
  if ((!dx && !dy) || e.altKey || e.ctrlKey || e.metaKey) return
  e.preventDefault()
  const card = e.currentTarget as HTMLElement
  if (!e.shiftKey) {
    const list = [...card.closest('[data-col]')!.querySelectorAll<HTMLElement>('[data-task]')]
    if (dy) { list[list.indexOf(card) + dy]?.focus(); return }
    const all = [...document.querySelectorAll<HTMLElement>('[data-col]')], i = all.indexOf(card.closest<HTMLElement>('[data-col]')!)
    for (let n = i + dx; all[n]; n += dx) { const c = all[n].querySelector<HTMLElement>('[data-task]'); if (c) { c.focus(); return } }
    return
  }
  if (dx) {
    const to = cols[cols.findIndex((c) => c.id === task.who) + dx]
    if (!to) return
    moveTask(task, to.id as number | null, to.id === null ? backlog.value[0]?.id ?? null : null)
    board.said = t('tasks.nowAt', { title: task.title, name: to.name })
  } else if (task.who === null) {
    const list = [...card.closest('[data-col]')!.querySelectorAll<HTMLElement>('[data-task]')].map((c) => Number(c.dataset.task)), n = list[list.indexOf(task.id) + dy]
    if (n === undefined) return
    board.at = { id: n, after: dy > 0 }
    const next = before(task) ?? null
    board.at = null
    moveTask(task, null, next)
    board.said = t('tasks.placeAt', { title: task.title, n: backlog.value.findIndex((x) => x.id === task.id) + 1 })
  } else return
  nextTick(() => document.querySelector<HTMLElement>(`[data-task="${task.id}"]`)?.focus())
}
