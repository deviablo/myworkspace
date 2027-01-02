// Dragging for all areas. The area decides where things can go (look) and what happens then (drop).
import { reactive } from 'vue'

export interface Grab {
  label: string
  /** Also by touch: hold briefly, then drag. Otherwise touch only scrolls. */
  touch?: boolean
  far?: (dx: number, dy: number) => boolean
  look: (x: number, y: number) => void
  drop: (e: PointerEvent) => void
  end: () => void
  /** What scrolls at the edge, and where its visible part begins at the top */
  scroll?: (x: number, y: number) => { el: HTMLElement; top: number } | null
}
/** down: something is held, on: it is being dragged */
export const held = reactive({ down: false, on: false, label: '', x: 0, y: 0 })
let g: null | { it: Grab; x: number; y: number } = null
let timer = 0, wait = 0

/** Releasing is followed by a click that must not open anything */
let quiet = false
export const wasDragged = () => quiet
function hush() { quiet = true; window.setTimeout(() => { quiet = false }, 0) }

export function grab(e: PointerEvent, it: Grab): boolean {
  if (e.button !== 0 || !e.isPrimary || (e.pointerType === 'touch' && !it.touch)) return false
  if (g) stop()
  g = { it, x: e.clientX, y: e.clientY }
  held.down = true; held.label = it.label; held.x = e.clientX; held.y = e.clientY
  if (e.pointerType === 'touch') wait = window.setTimeout(() => { wait = 0; begin(); navigator.vibrate?.(10) }, 280)
  window.addEventListener('pointermove', move)
  window.addEventListener('pointerup', up)
  window.addEventListener('pointercancel', stop)
  window.addEventListener('keydown', key, true)
  window.addEventListener('contextmenu', menu, true)
  window.addEventListener('blur', stop)
  timer = window.setInterval(edge, 16)
  return true
}
function begin() { if (!g) return; held.on = true; if (g.it.label) document.body.classList.add('dragging'); g.it.look(held.x, held.y) }
function move(e: PointerEvent) {
  if (!g || !e.isPrimary) return
  // Released outside the window
  if (e.pointerType === 'mouse' && e.buttons === 0) { stop(); return }
  held.x = e.clientX; held.y = e.clientY
  const dx = e.clientX - g.x, dy = e.clientY - g.y
  // Touch: moving before the hold is over means scrolling
  if (wait) { if (Math.hypot(dx, dy) > 8) stop(); return }
  if (!held.on) { if (g.it.far ? g.it.far(dx, dy) : Math.hypot(dx, dy) >= 5) begin(); return }
  g.it.look(held.x, held.y)
}
function up(e: PointerEvent) {
  if (!g || !e.isPrimary) return
  const it = g.it, on = held.on
  if (on) { hush(); it.drop(e) }
  stop()
}
function key(e: KeyboardEvent) { if (e.key === 'Escape') { e.stopPropagation(); hush(); stop() } }
function menu(e: Event) { if (held.on || wait) e.preventDefault() }
function edge() {
  const s = held.on ? g?.it.scroll?.(held.x, held.y) : null
  if (!s) return
  const q = s.el.getBoundingClientRect(), v = held.y > q.bottom - 36 ? 9 : held.y < s.top + 28 ? -9 : 0, was = s.el.scrollTop
  if (v) s.el.scrollTop += v
  if (s.el.scrollTop !== was) g!.it.look(held.x, held.y)
}
function stop() {
  const it = g?.it
  g = null
  held.down = held.on = false
  window.clearTimeout(wait); wait = 0
  window.clearInterval(timer)
  document.body.classList.remove('dragging')
  window.removeEventListener('pointermove', move)
  window.removeEventListener('pointerup', up)
  window.removeEventListener('pointercancel', stop)
  window.removeEventListener('keydown', key, true)
  window.removeEventListener('contextmenu', menu, true)
  window.removeEventListener('blur', stop)
  it?.end()
}
// Must listen from the start, otherwise the browser scrolls before the drag begins
window.addEventListener('touchmove', (e) => { if (held.on && e.cancelable) e.preventDefault() }, { passive: false })
