import { reactive } from 'vue'
import { api, pref } from './api'
import { platform, pwa } from './pwa'

/** none: not supported by the browser; app: on the iPhone only as an installed app; blocked: blocked in the browser */
export type PushState = 'wait' | 'none' | 'app' | 'blocked' | 'off' | 'on'
export const push = reactive({ state: 'wait' as PushState, later: pref.get('ws.push.later') === '1' })

const able = () => 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window
const bytes = (s: string) => Uint8Array.from(atob(s.replace(/-/g, '+').replace(/_/g, '/')), (c) => c.charCodeAt(0))
const same = (a: ArrayBuffer | null | undefined, b: Uint8Array) => !!a && a.byteLength === b.length && new Uint8Array(a).every((x, i) => x === b[i])
let key: Uint8Array<ArrayBuffer> | null = null
async function serverKey() { return (key ??= bytes((await api<{ key: string }>('GET', '/api/push')).key)) }

async function subscribe() {
  const reg = await navigator.serviceWorker.ready, k = await serverKey()
  let sub = await reg.pushManager.getSubscription()
  // The workspace has a new key (e.g. after restoring a backup): the old subscription is no longer valid
  if (sub && !same(sub.options.applicationServerKey, k)) { await sub.unsubscribe(); sub = null }
  sub ??= await reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: k })
  await api('POST', '/api/push/device', sub.toJSON())
  pref.set('ws.push', '1')
  push.state = 'on'
}

export async function startPush() {
  const asked = localStorage.getItem('ws.push.start')
  localStorage.removeItem('ws.push.start')
  if (asked === 'no') later()
  if (asked === 'yes') pref.set('ws.push', '1')
  if (!able()) { push.state = platform() === 'ios' && !pwa.app ? 'app' : 'none'; return }
  if (Notification.permission !== 'granted') { push.state = Notification.permission === 'denied' ? 'blocked' : 'off'; return }
  checked = Date.now()
  // The state stays open until the result is in, otherwise the question flashes up
  let next: PushState = 'off'
  try {
    const sub = await (await navigator.serviceWorker.ready).pushManager.getSubscription()
    if (sub && pref.get('ws.push') !== '1') {
      // Someone else was signed in here: their notifications end on this device
      if (!(await api<{ on: boolean }>('POST', '/api/push/device', { ...sub.toJSON(), check: true })).on) { await sub.unsubscribe(); push.state = 'off'; return }
      pref.set('ws.push', '1')
    }
    if (pref.get('ws.push') === '1') { if (sub) next = 'on'; await subscribe(); return }
  } catch { /* next time it is opened */ }
  push.state = next
}

let checked = 0
/** A workspace left open for weeks still counts as a device in use */
document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'visible' && push.state === 'on' && Date.now() - checked > 43_200_000) startPush() })

/** Only call after a click, otherwise the browser does not ask */
export async function enablePush(): Promise<boolean> {
  const p = Notification.permission === 'default' ? await Notification.requestPermission() : Notification.permission
  if (p !== 'granted') { push.state = p === 'denied' ? 'blocked' : 'off'; return false }
  await subscribe()
  return true
}
export async function disablePush() {
  const sub = await (await navigator.serviceWorker.ready).pushManager.getSubscription()
  // Unsubscribe here first: nothing arrives any more even if offline, and the server notices on its next attempt
  await sub?.unsubscribe()
  pref.remove('ws.push'); later()
  push.state = 'off'
  if (sub) await api('DELETE', '/api/push/device', { endpoint: sub.endpoint }).catch(() => {})
}
export async function testPush() {
  const sub = await (await navigator.serviceWorker.ready).pushManager.getSubscription()
  await api('POST', '/api/push/test', { endpoint: sub?.endpoint ?? '' })
}
export function later() { push.later = true; pref.set('ws.push.later', '1') }
