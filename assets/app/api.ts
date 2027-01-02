import { markRaw, reactive } from 'vue'
import { locale, t, type Lang } from './i18n'

export interface Me { id: number; name: string; first: string; login: string; color: string; avatar: string | null; role: 'admin' | 'user'; language: Lang }
const boot = JSON.parse(document.getElementById('boot')?.textContent || '{}')
export const state = reactive({ me: boot.me as Me, workspace: boot.workspace as string, single: !!boot.single as boolean, icons: (boot.icons ?? {}) as Record<string, string>, toast: null as null | { text: string; undo?: () => void; of?: unknown }, offline: false, /** already leaving the page: no redirect to the sign-in any more */ leaving: false, /** an update or restore is running: requests wait */ paused: false, /** going back to an earlier state? null = unknown */ old: null as boolean | null, /** there may be new program chunks since then */ stale: false, dot: !!boot.dot as boolean, /** someone tried to sign in with wrong codes */ tried: !!boot.tried as boolean })

/** "Is it you?" check before anything far-reaching; valid for ten minutes */
export const confirm = reactive({ ask: null as null | { code: boolean; passkey: unknown; answer: (ok: boolean) => void } })
let asking: Promise<boolean> | null = null
export function confirmed(): Promise<boolean> {
  return (asking ??= (async () => {
    const c = await api<{ valid: boolean; code: boolean; passkey: unknown }>('GET', '/api/account/confirm')
    if (c.valid) return true
    return new Promise<boolean>((answer) => { confirm.ask = { code: c.code, passkey: c.passkey, answer: (ok) => { confirm.ask = null; answer(ok) } } })
  })().finally(() => { asking = null }))
}

let toastTimer = 0
export const UNDO_MS = 6000
export function toast(text: string, undo?: () => void, of?: unknown) {
  state.toast = { text, undo, of: of && markRaw(of) }
  window.clearTimeout(toastTimer)
  toastTimer = window.setTimeout(() => { state.toast = null }, undo ? UNDO_MS : 3500)
}

export class ApiError extends Error {
  constructor(message: string, public data: any = null, public status = 0) { super(message) }
}

let pause: Promise<void> | null = null
/** Waits for a running update or restore and drives it forward. All requests share one wait, typed text stays in place. */
export function waitForWork(step?: (s: Work) => void): Promise<void> {
  const quiet = !!step
  if (!quiet) { state.paused = true; state.old = null }
  const run = async () => {
    for (let bad = 0; ;) {
      try {
        const r = await fetch('/_work', { cache: 'no-store', credentials: 'same-origin' })
        const s = await r.json() as Work
        if (r.ok && !s.active) return
        if (!s.busy) { state.old = s.old; step?.(s) }
        bad = 0
      } catch { if (++bad > 300) return }
      await new Promise((x) => { window.setTimeout(x, 1000) })
    }
  }
  if (quiet) return run().then(() => { state.stale = true })
  return (pause ??= run().finally(() => { pause = null; state.paused = false; state.stale = true }))
}
export interface Work { active: boolean; old: boolean; busy?: boolean; step: string; at: number; of: number; part: number; failed: boolean }

export const guard = { before: null as null | ((method: string, url: string) => Promise<void> | null) }
/** Request to our own API; retries briefly if the connection drops */
export async function api<T = any>(method: string, url: string, body?: unknown, tries = 3): Promise<T> {
  const first = tries === 3 ? guard.before?.(method, url) : null
  if (first) await first
  let res: Response
  try {
    res = await fetch(url, {
      method,
      credentials: 'same-origin',
      headers: { 'X-Workspace': '1', ...(body !== undefined && !(body instanceof FormData) ? { 'Content-Type': body instanceof Blob ? 'application/octet-stream' : 'application/json' } : {}) },
      body: body instanceof Blob || body instanceof FormData ? body : body !== undefined ? JSON.stringify(body) : undefined,
    })
  } catch {
    if (tries > 1) {
      state.offline = true
      await new Promise((r) => setTimeout(r, 2000))
      return api<T>(method, url, body, tries - 1)
    }
    throw new ApiError(t('general.noConnection'))
  }
  state.offline = false
  // Nothing has happened on the server yet, so the same request can simply be repeated
  if (res.status === 503 && res.headers.has('X-Workspace-Pause')) { await waitForWork(); return api<T>(method, url, body, tries) }
  if (res.status === 401 || (res.redirected && res.url.includes('/login'))) {
    if (!state.leaving) location.href = '/login'
    throw new ApiError(t('general.loginAgain'))
  }
  const data = res.headers.get('Content-Type')?.includes('json') ? await res.json() : null
  if (res.status === 403 && data?.confirm && await confirmed()) return api<T>(method, url, body, tries)
  if (!res.ok) throw new ApiError(data?.error || t('general.failed'), data, res.status)
  return data as T
}

/** "heute, 11:02", "gestern", "03.11.2026" */
export function when(iso: string | null | undefined): string {
  if (!iso) return t('general.never')
  const d = new Date(iso), now = new Date()
  const time = `${d.getHours()}:${String(d.getMinutes()).padStart(2, '0')}`
  const day = (x: Date) => new Date(x.getFullYear(), x.getMonth(), x.getDate()).getTime()
  const diff = Math.round((day(now) - day(d)) / 86400000)
  if (Date.now() - d.getTime() < 120000) return t('general.justNow')
  if (diff === 0) return t('general.todayAt', { time })
  if (diff === 1) return t('general.yesterdayAt', { time })
  return d.toLocaleDateString(locale(), { day: '2-digit', month: '2-digit', year: 'numeric' })
}

export function bytes(n: number | null): string {
  if (n == null) return t('general.unknown')
  if (n > 1e9) return (n / 1e9).toLocaleString(locale(), { minimumFractionDigits: 1, maximumFractionDigits: 1 }) + ' GB'
  if (n > 1e6) return Math.round(n / 1e6) + ' MB'
  return Math.max(1, Math.round(n / 1e3)) + ' KB'
}

/** Settings kept in the browser, separate per person because several people may share one browser */
export const pref = {
  key: (k: string) => `${k}.${state.me?.id ?? 0}`,
  get: (k: string) => localStorage.getItem(pref.key(k)),
  set: (k: string, v: string) => localStorage.setItem(pref.key(k), v),
  remove: (k: string) => localStorage.removeItem(pref.key(k)),
}

export function avStyle(p?: { id: number; color: string; avatar?: string | null } | null): Record<string, string> {
  if (!p) return {}
  return p.avatar ? { background: `${p.color} center / cover no-repeat url("/api/avatar/${p.id}?v=${p.avatar}")`, color: 'transparent' } : { background: p.color }
}

/** `data` = image just chosen, not saved yet */
export const BOX_COLOR = '#5f6b7a'
export function boxStyle(b?: { id?: number; avatar?: string | null; data?: string | null } | null): Record<string, string> {
  const url = b?.data ?? (b?.avatar && b.id ? `/api/box-avatar/${b.id}?v=${b.avatar}` : null)
  return url ? { background: `${BOX_COLOR} center / cover no-repeat url("${url}")`, color: 'transparent' } : { background: BOX_COLOR }
}

/** Crops to a square and shrinks in the browser, so only a small JPEG is uploaded */
export async function squareJpeg(file: File, size = 256, logo = false): Promise<string> {
  const img = await createImageBitmap(file).catch(() => drawing(file))
  const w = img.width || size, h = img.height || size, s = Math.min(w, h)
  const c = document.createElement('canvas'); c.width = c.height = size
  const g = c.getContext('2d', { willReadFrequently: logo })!
  g.imageSmoothingQuality = 'high'
  const fit = 0.94 * size / Math.hypot(w, h)
  const whole = () => g.drawImage(img, (size - w * fit) / 2, (size - h * fit) / 2, w * fit, h * fit)
  const cut = () => g.drawImage(img, (w - s) / 2, (h - s) / 2, s, s, 0, 0, size, size)
  let back = '#fff', all = false
  if (logo) {
    // A logo should be fully visible: transparent ones on white, white ones on the mailbox colour, others on the colour of their own edge
    g.drawImage(img, 0, 0, size, size)
    const d = g.getImageData(0, 0, size, size).data
    let clear = 0, light = 0, n = 0
    for (let p = 0; p < d.length; p += 4) { if (d[p + 3] < 128) clear++; else { n++; if (Math.min(d[p], d[p + 1], d[p + 2]) > 225) light++ } }
    const at = (x: number, y: number) => [...d.slice((y * size + x) * 4, (y * size + x) * 4 + 3)], e = size - 3
    const corners = [at(2, 2), at(e, 2), at(2, e), at(e, e)]
    if (clear > size * size * 0.02) { all = true; if (n && light / n > 0.9) back = BOX_COLOR }
    else if (Math.max(w, h) > s * 1.1 && corners.every((x) => x.every((v, k) => Math.abs(v - corners[0][k]) < 12))) { all = true; back = `rgb(${corners[0].join()})` }
  }
  // JPEG has no transparency, without a background it would turn black
  g.fillStyle = back; g.fillRect(0, 0, size, size)
  if (all) whole(); else cut()
  if ('close' in img) img.close()
  return c.toDataURL('image/jpeg', 0.88)
}
export async function drawing(file: File): Promise<HTMLImageElement> {
  const url = await new Promise<string>((ok, no) => { const r = new FileReader(); r.onload = () => ok(String(r.result)); r.onerror = no; r.readAsDataURL(file) })
  const i = new Image()
  i.src = url
  await i.decode()
  return i
}
