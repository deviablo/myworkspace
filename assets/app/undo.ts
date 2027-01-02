// Deleting with undo: the entry disappears at once but is only deleted when the toast is gone.
// This way a slip does not send guests a cancellation either.
import { api, guard, state, toast, UNDO_MS } from './api'

type Kind = 'event' | 'absence' | 'task' | 'slot' | 'link' | 'sub' | 'feed' | 'file'
interface Gone {
  url: string
  text: string
  hides: Partial<Record<Kind, (x: any) => boolean>>
  reload: () => unknown
}
interface Wait extends Gone { timer: number; /** no way back from here */ going: boolean; sent: Promise<void> | null }
const waits = new Set<Wait>()

export const keep = <T>(kind: Kind, list: T[]): T[] => (waits.size ? list.filter((x) => ![...waits].some((w) => w.hides[kind]?.(x))) : list)

function send(w: Wait): Promise<void> {
  window.clearTimeout(w.timer)
  if (state.toast?.of === w) state.toast = null
  if (w.going) return w.sent ?? Promise.resolve()
  w.going = true
  return (w.sent = api('DELETE', w.url).catch((e: Error) => { toast(e.message) }).then(() => { waits.delete(w); w.reload() }))
}

/** Call after the window has closed. Then set the lists again with `keep`. */
export function remove(g: Gone) {
  const w: Wait = { ...g, timer: 0, going: false, sent: null }
  waits.add(w)
  w.timer = window.setTimeout(() => send(w), UNDO_MS)
  toast(g.text, () => { if (w.going) return; window.clearTimeout(w.timer); waits.delete(w); g.reload() }, w)
}

const base = (url: string) => url.split(/[/?]/).slice(0, 3).join('/')
export const settle = async (url?: string) => { await Promise.all([...waits].filter((w) => !url || base(w.url) === base(url)).map(send)) }

export function startUndo() {
  // Whoever carries on in the same area means it. A deleted booking link, for example, then no longer counts.
  guard.before = (method, url) => (method === 'GET' || ![...waits].some((w) => !w.going && base(w.url) === base(url)) ? null : settle(url))
  // Window closed or in the background: delete now, otherwise the deletion would be lost
  const leave = () => {
    for (const w of [...waits]) if (!w.going) {
      w.going = true
      window.clearTimeout(w.timer)
      if (state.toast?.of === w) state.toast = null
      w.sent = fetch(w.url, { method: 'DELETE', keepalive: true, credentials: 'same-origin', headers: { 'X-Workspace': '1' } }).catch(() => {}).then(() => { waits.delete(w); w.reload() })
    }
  }
  window.addEventListener('pagehide', leave)
  document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'hidden') leave() })
}
