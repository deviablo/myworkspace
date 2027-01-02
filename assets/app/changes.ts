// What are the others changing? No permanent connection (shared hosting): the browser polls one number per area
// and only reloads when one has changed. In the background it does not poll at all.
import { api } from './api'

export type Area = 'calendar' | 'contacts' | 'mail' | 'notes' | 'people' | 'tasks'
/** false = not now (someone is dragging or typing), try again next time */
type Reload = () => boolean | void
interface Listener { area: Area; reload: Reload; fast: () => boolean }

/** With the response time, at most ten seconds */
const FAST = 8_000, SLOW = 60_000
const listeners = new Set<Listener>()
const due = new Set<Listener>()
let known: Record<Area, number> | null = null
let timer = 0
let running = false

/** fast: poll every 10 seconds for now. Returns the unsubscribe function. */
export function onChange(area: Area, reload: Reload, fast: () => boolean = () => false): () => void {
  const l = { area, reload, fast }
  listeners.add(l)
  plan()
  return () => { listeners.delete(l); due.delete(l) }
}

let helped = 0
/** Without a cron job the open workspace does its work, at most once a minute */
function help(needed: boolean) {
  if (!needed || Date.now() - helped < 55_000) return
  helped = Date.now()
  api('POST', '/api/work', undefined, 1).catch(() => { /* next time */ })
}

async function ask() {
  if (running || document.visibilityState !== 'visible') return
  running = true
  try {
    const now = await api<Record<Area, number> & { help: boolean }>('GET', '/api/changes', undefined, 1)
    if (known) for (const l of listeners) if (now[l.area] !== known[l.area]) due.add(l)
    known = now
    help(now.help)
  } catch { /* next time */ } finally { running = false }
  for (const l of [...due]) if (l.reload() !== false) due.delete(l)
  plan()
}

export function plan() {
  window.clearTimeout(timer)
  if (document.visibilityState !== 'visible') return
  const soon = due.size > 0 || [...listeners].some((l) => l.fast())
  timer = window.setTimeout(ask, soon ? FAST : SLOW)
}

export function startChanges() {
  ask()
  document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'visible') ask(); else window.clearTimeout(timer) })
  window.addEventListener('focus', ask)
}
