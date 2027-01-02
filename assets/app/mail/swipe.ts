import { reactive } from 'vue'

export interface Swipe { id: string; x: number; /** far enough to act on release */ far: boolean; held: boolean }
type Side = 'left' | 'right'

const SLOP = 10
// The edges belong to the phone: going back and switching apps
const EDGE = 20

/** Swiping a row with the finger. The row stays aside until `act` is done. Needs `touch-action: pan-y` on the row. */
export function useSwipe(may: () => boolean, act: (id: string, side: Side) => Promise<unknown> | void) {
  const swipe = reactive<Swipe>({ id: '', x: 0, far: false, held: false })
  let from: null | { id: string; pointer: number; x: number; y: number; width: number } = null
  let ended = 0

  const reset = () => { from = null; Object.assign(swipe, { x: 0, far: false, held: false }) }

  function down(e: PointerEvent, id: string) {
    if (from) { if (e.pointerId !== from.pointer) reset(); return }
    if (e.pointerType === 'mouse' || !e.isPrimary || swipe.x || !may() || e.clientX < EDGE || e.clientX > innerWidth - EDGE) return
    from = { id, pointer: e.pointerId, x: e.clientX, y: e.clientY, width: (e.currentTarget as HTMLElement).offsetWidth }
  }
  function move(e: PointerEvent) {
    if (!from || e.pointerId !== from.pointer) return
    const dx = e.clientX - from.x, dy = e.clientY - from.y
    if (!swipe.held) {
      if (Math.abs(dx) < SLOP && Math.abs(dy) < SLOP) return
      if (Math.abs(dx) <= Math.abs(dy)) { from = null; return }
      Object.assign(swipe, { id: from.id, held: true })
    }
    swipe.x = dx - Math.sign(dx) * Math.min(SLOP, Math.abs(dx))
    swipe.far = Math.abs(swipe.x) > Math.min(140, from.width * .3)
  }
  async function up(e: PointerEvent) {
    if (!from || e.pointerId !== from.pointer) return
    const { id, width } = from, { x, far, held } = swipe
    if (held) ended = Date.now()
    if (!held || !far) { reset(); return }
    from = null
    swipe.held = false
    if (x < 0) swipe.x = -width
    else swipe.x = 0
    try { await act(id, x < 0 ? 'left' : 'right') } finally { reset() }
  }
  /** Letting go after a swipe must not open the row */
  const justSwiped = () => Date.now() - ended < 400
  return { swipe, down, move, up, cancel: reset, justSwiped }
}
