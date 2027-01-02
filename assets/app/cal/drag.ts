// Dragging in the week view, mouse and pen only: a finger scrolls, and on touch everything works by tapping.
import { reactive } from 'vue'
import { grab } from '../drag'
import { cal, snap } from './store'

/** Pixels per hour, same as --h in calendar.css */
export const PX = 72
export interface Target { day: string; start: number; minutes?: number }
export interface Item {
  label: string; minutes: number
  /** Last allowed day for tasks; if set, past days are blocked too */
  until?: string
  tray?: boolean
  drop: (t: Target | 'tray', copy: boolean) => void
}
export const drag = reactive({
  at: null as null | Target & { minutes: number },
  no: '', tray: false,
  size: null as null | { key: string; start: number; minutes: number },
})
const end = () => { drag.at = null; drag.no = ''; drag.tray = false; drag.size = null }

const under = (x: number, y: number, sel: string) => (document.elementFromPoint(x, y) as HTMLElement | null)?.closest<HTMLElement>(sel) ?? null
export function minuteAt(el: HTMLElement, y: number, minutes: number, round = Math.floor) {
  const m = ((y - el.getBoundingClientRect().top) / PX) * 60
  return Math.max(0, Math.min(1440 - minutes, round(m / 15) * 15))
}
function scroll(x: number) {
  const el = document.querySelector<HTMLElement>('.k-scroll')
  if (!el) return null
  const q = el.getBoundingClientRect()
  return x < q.left || x > q.right ? null : { el, top: q.top + (el.querySelector<HTMLElement>('.k-head')?.offsetHeight ?? 0) }
}

export function startDrag(e: PointerEvent, it: Item, inCalendar: boolean) {
  if ((e.target as HTMLElement).closest('button.k-tick')) return
  const off = inCalendar ? e.clientY - (e.currentTarget as HTMLElement).getBoundingClientRect().top : 12
  grab(e, {
    label: it.label, end, scroll,
    look(x, y) {
      end()
      const el = under(x, y, '.k-day')
      if (!el) { drag.tray = !!it.tray && !!under(x, y, '.k-tray'); return }
      const day = el.dataset.d!
      if (it.until && (day < cal.today || day > it.until)) { drag.no = day; return }
      drag.at = { day, start: Math.max(0, Math.min(1440 - it.minutes, snap(((y - off - el.getBoundingClientRect().top) / PX) * 60))), minutes: it.minutes }
    },
    drop(ev) {
      if (drag.at) it.drop({ day: drag.at.day, start: drag.at.start }, ev.ctrlKey || ev.metaKey)
      else if (drag.tray) it.drop('tray', false)
    },
  })
}

export function startResize(e: PointerEvent, x: { key: string; start: number; minutes: number }, edge: 'top' | 'end', lim: { from: number; to: number; steps?: number[] }, done: (start: number, minutes: number) => void) {
  const el = (e.currentTarget as HTMLElement).closest<HTMLElement>('.k-day')!, stop = x.start + x.minutes
  const at = (y: number) => ((y - el.getBoundingClientRect().top) / PX) * 60, off = at(e.clientY) - (edge === 'end' ? stop : x.start)
  const room = edge === 'end' ? lim.to - x.start : stop - lim.from, steps = lim.steps?.filter((m) => m <= room)
  grab(e, {
    label: '', end, scroll, far: (_, dy) => Math.abs(dy) >= 3,
    look(_, y) {
      const m = snap(at(y) - off), want = edge === 'end' ? m - x.start : stop - m
      const minutes = steps ? steps.reduce((a, b) => (Math.abs(b - want) < Math.abs(a - want) ? b : a), steps[0] ?? x.minutes) : Math.min(room, Math.max(15, want))
      drag.size = { key: x.key, start: edge === 'end' ? x.start : stop - minutes, minutes }
    },
    drop() { if (drag.size) done(drag.size.start, drag.size.minutes) },
  })
}

export function startNew(e: PointerEvent, done: (day: string, start: number, minutes: number) => void) {
  if (e.target !== e.currentTarget) return
  const el = e.currentTarget as HTMLElement, day = el.dataset.d!, s = minuteAt(el, e.clientY, 15)
  grab(e, {
    label: '', end, scroll, far: (_, dy) => Math.abs(dy) >= 6,
    look(_, y) { const m = minuteAt(el, y, 0), a = Math.min(s, m), b = Math.min(1440, Math.max(s, m) + 15); drag.at = { day, start: a, minutes: b - a } },
    drop() { if (drag.at) done(day, drag.at.start, drag.at.minutes) },
  })
}
